<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use App\Exceptions\TranslationServiceException;

class TranslationService
{
    /** Longitud máxima (en caracteres) de un texto en una sola petición. */
    public const MAX_TEXT_LENGTH = 10000;

    /** Máximo de textos por petición en traducciones por lote. */
    protected const BATCH_SIZE = 25;

    protected string $translationApiUrl;
    protected int $defaultTimeout;
    protected int $cacheTimeout;
    protected ?string $apiKey;

    public function __construct()
    {
        // Se lee de config/ y no de env(): con la configuración cacheada
        // (php artisan config:cache) env() devuelve null fuera de config/.
        $this->translationApiUrl = rtrim((string) config('services.libretranslate.url', 'http://localhost:5001'), '/');
        $this->defaultTimeout = (int) config('services.libretranslate.timeout', 30);
        $this->apiKey = config('services.libretranslate.api_key') ?: null;
        $this->cacheTimeout = 86400; // 24 horas
    }

    /**
     * Verifica si el servicio de traducción está disponible.
     *
     * El resultado se recuerda unos segundos para no preguntar al traductor
     * antes de cada texto: una búsqueda traduce decenas de títulos.
     */
    public function isAvailable(): bool
    {
        $cached = Cache::get($this->availabilityCacheKey());
        if ($cached !== null) {
            return (bool) $cached;
        }

        try {
            $available = Http::connectTimeout(3)->timeout(5)
                ->get($this->translationApiUrl . '/languages')
                ->successful();
        } catch (\Exception $e) {
            Log::warning('Translation service not available: ' . $e->getMessage());
            $available = false;
        }

        $this->rememberAvailability($available);

        return $available;
    }

    /**
     * Detecta el idioma de un texto. Si no se puede detectar devuelve 'es'.
     */
    public function detectLanguage(string $text): string
    {
        return $this->detect($text) ?? 'es';
    }

    /**
     * Detecta el idioma de un texto, o null si el traductor no pudo responder.
     *
     * Solo se guardan en caché las detecciones reales. Antes también se
     * guardaba el valor por defecto, y un fallo puntual del traductor dejaba
     * el texto marcado como "español" (y por tanto sin traducir) durante 24 horas.
     */
    protected function detect(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $cacheKey = 'detect_' . md5($text);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (!$this->isAvailable()) {
            return null;
        }

        try {
            $response = Http::timeout($this->defaultTimeout)
                ->post($this->translationApiUrl . '/detect', $this->withApiKey(['q' => $text]));

            if (!$response->successful()) {
                Log::warning('Language detection failed', [
                    'status' => $response->status(),
                    'text_length' => mb_strlen($text),
                ]);
                return null;
            }

            $language = $response->json('0.language');
            if (!is_string($language) || $language === '') {
                return null;
            }

            Cache::put($cacheKey, $language, $this->cacheTimeout);

            return $language;

        } catch (ConnectionException $e) {
            $this->rememberAvailability(false);
            Log::warning('Language detection timeout', ['text_length' => mb_strlen($text)]);
            return null;
        } catch (\Exception $e) {
            Log::error('Language detection unexpected error', [
                'error' => $e->getMessage(),
                'text_length' => mb_strlen($text),
            ]);
            return null;
        }
    }

    /**
     * Traduce un texto a un idioma específico
     */
    public function translate(string $text, string $targetLanguage = 'es', ?string $sourceLanguage = null): string
    {
        if (trim($text) === '') {
            return $text;
        }

        $length = mb_strlen($text);
        if ($length > self::MAX_TEXT_LENGTH) {
            throw TranslationServiceException::textTooLong($length, self::MAX_TEXT_LENGTH);
        }

        // Detectar idioma origen si no se proporciona. Si la detección falla
        // se deja que LibreTranslate lo detecte por su cuenta ('auto').
        if (!$sourceLanguage) {
            $sourceLanguage = $this->detect(mb_substr($text, 0, 1000)) ?? 'auto';
        }

        // Si ya está en el idioma destino, no traducir
        if ($sourceLanguage === $targetLanguage) {
            return $text;
        }

        $cacheKey = $this->getTranslationCacheKey($text, $sourceLanguage, $targetLanguage);
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }

        if (!$this->isAvailable()) {
            Log::warning('LibreTranslate service not available', [
                'url' => $this->translationApiUrl,
                'source' => $sourceLanguage,
                'target' => $targetLanguage,
            ]);
            throw TranslationServiceException::serviceUnavailable();
        }

        $translated = $this->requestTranslation($text, $sourceLanguage, $targetLanguage);
        if (!is_string($translated)) {
            throw new TranslationServiceException('Unexpected translation response', $sourceLanguage, $targetLanguage, $length, 502);
        }

        Cache::put($cacheKey, $translated, $this->cacheTimeout);

        return $translated;
    }

    /**
     * Traduce varios textos del mismo idioma en una sola petición.
     *
     * Devuelve un arreglo con las mismas claves que $texts. El idioma de
     * origen debe indicarse: con 'auto' LibreTranslate detecta un único
     * idioma para todo el lote y devuelve sin traducir los que no coinciden.
     *
     * @param  array<int|string, string>  $texts
     * @return array<int|string, string>
     */
    public function translateBatch(array $texts, string $targetLanguage = 'es', string $sourceLanguage = 'en'): array
    {
        $result = [];
        $pending = []; // texto => claves de caché

        foreach ($texts as $key => $text) {
            $text = (string) $text;
            $result[$key] = $text;

            if (trim($text) === '' || $sourceLanguage === $targetLanguage || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
                continue;
            }

            $cached = Cache::get($this->getTranslationCacheKey($text, $sourceLanguage, $targetLanguage));
            if (is_string($cached)) {
                $result[$key] = $cached;
                continue;
            }

            $pending[$text][] = $key;
        }

        if (empty($pending)) {
            return $result;
        }

        if (!$this->isAvailable()) {
            throw TranslationServiceException::serviceUnavailable();
        }

        foreach (array_chunk(array_keys($pending), self::BATCH_SIZE) as $chunk) {
            // array_keys convierte en enteros los textos puramente numéricos.
            $chunk = array_map('strval', $chunk);
            $translated = $this->requestTranslation($chunk, $sourceLanguage, $targetLanguage);

            if (!is_array($translated) || count($translated) !== count($chunk)) {
                throw new TranslationServiceException('Unexpected batch translation response', $sourceLanguage, $targetLanguage, 0, 502);
            }

            foreach ($chunk as $i => $original) {
                $translation = is_string($translated[$i] ?? null) ? $translated[$i] : $original;
                Cache::put($this->getTranslationCacheKey($original, $sourceLanguage, $targetLanguage), $translation, $this->cacheTimeout);

                foreach ($pending[$original] as $key) {
                    $result[$key] = $translation;
                }
            }
        }

        return $result;
    }

    /**
     * Envía una petición de traducción a LibreTranslate.
     *
     * @param  string|array<int, string>  $text
     * @return string|array<int, string>|null
     */
    protected function requestTranslation(string|array $text, string $sourceLanguage, string $targetLanguage): string|array|null
    {
        $textLength = is_array($text) ? array_sum(array_map('mb_strlen', $text)) : mb_strlen($text);

        try {
            $response = Http::timeout($this->defaultTimeout)
                ->post($this->translationApiUrl . '/translate', $this->withApiKey([
                    'q' => $text,
                    'source' => $sourceLanguage,
                    'target' => $targetLanguage,
                    'format' => 'text',
                ]));
        } catch (ConnectionException $e) {
            $this->rememberAvailability(false);
            Log::warning('Translation connection timeout', [
                'source' => $sourceLanguage,
                'target' => $targetLanguage,
                'text_length' => $textLength,
            ]);
            throw TranslationServiceException::translationTimeout($sourceLanguage, $targetLanguage, $textLength);
        } catch (\Exception $e) {
            Log::error('Translation unexpected error', [
                'error' => $e->getMessage(),
                'source' => $sourceLanguage,
                'target' => $targetLanguage,
                'text_length' => $textLength,
            ]);
            throw new TranslationServiceException('Unexpected translation error', $sourceLanguage, $targetLanguage, $textLength, 500, $e);
        }

        if (!$response->successful()) {
            $error = (string) ($response->json('error') ?? '');

            Log::warning('Translation request failed', [
                'status' => $response->status(),
                'error' => $error,
                'source' => $sourceLanguage,
                'target' => $targetLanguage,
                'text_length' => $textLength,
            ]);

            // LibreTranslate responde 400 tanto para idiomas no soportados
            // como para otros errores de la petición (p. ej. límite de texto).
            if ($response->status() === 400 && str_contains($error, 'not supported')) {
                throw TranslationServiceException::unsupportedLanguage($sourceLanguage);
            }

            if ($response->status() === 400) {
                throw new TranslationServiceException($error ?: 'Invalid translation request', $sourceLanguage, $targetLanguage, $textLength, 422);
            }

            throw TranslationServiceException::serviceUnavailable();
        }

        return $response->json('translatedText');
    }

    /**
     * Traduce un texto a varios idiomas
     */
    public function translateToMultipleLanguages(string $text, array $targetLanguages): array
    {
        $translations = [];
        $sourceLanguage = $this->detect(mb_substr($text, 0, 1000)) ?? 'auto';

        foreach ($targetLanguages as $language) {
            $translations[$language] = $this->translate($text, $language, $sourceLanguage);
        }

        return $translations;
    }

    /**
     * Traduce texto largo por partes, conservando los párrafos.
     */
    public function translateLongText(string $text, string $targetLanguage = 'es', int $chunkSize = 2000): string
    {
        $text = trim($text);

        if (mb_strlen($text) <= $chunkSize) {
            return $this->translate($text, $targetLanguage);
        }

        $sourceLanguage = $this->detect(mb_substr($text, 0, 1000)) ?? 'auto';
        if ($sourceLanguage === $targetLanguage) {
            return $text;
        }

        // Los índices pares son párrafos; los impares, los saltos que los separan.
        $parts = preg_split('/(\R\s*\R)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $translated = '';

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $translated .= $part;
                continue;
            }

            $chunks = [];
            foreach ($this->splitTextIntoChunks($part, $chunkSize) as $chunk) {
                $chunks[] = $this->translate($chunk, $targetLanguage, $sourceLanguage);
            }
            $translated .= implode(' ', $chunks);
        }

        return $translated;
    }

    /**
     * Traduce texto por fragmentos para AJAX (con progreso)
     */
    public function translateFragment(string $text, int $start, int $length, string $targetLanguage = 'es'): array
    {
        $fragment = mb_substr($text, $start, $length);

        if (trim($fragment) === '') {
            return [
                'translated' => '',
                'start' => $start,
                'length' => $length,
                'progress' => 100,
                'error' => 'Fragmento vacío'
            ];
        }

        try {
            $translated = $this->translate($fragment, $targetLanguage);
            $progress = min(100, (($start + $length) / max(1, mb_strlen($text))) * 100);

            return [
                'translated' => $translated,
                'start' => $start,
                'length' => $length,
                'progress' => round($progress, 2)
            ];
        } catch (\Exception $e) {
            return [
                'translated' => $fragment,
                'start' => $start,
                'length' => $length,
                'progress' => 0,
                'error' => 'Error al traducir: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Divide un texto en partes de hasta $chunkSize caracteres, cortando
     * entre oraciones (o entre palabras si una oración es demasiado larga).
     */
    protected function splitTextIntoChunks(string $text, int $chunkSize): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) <= $chunkSize) {
            return [$text];
        }

        $sentences = preg_split('/(?<=[.!?;:])\s+/u', $text) ?: [$text];
        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            // Una oración más larga que el límite se parte por palabras.
            $pieces = mb_strlen($sentence) > $chunkSize
                ? $this->splitByWords($sentence, $chunkSize)
                : [$sentence];

            foreach ($pieces as $piece) {
                $candidate = $current === '' ? $piece : $current . ' ' . $piece;

                if (mb_strlen($candidate) > $chunkSize && $current !== '') {
                    $chunks[] = $current;
                    $current = $piece;
                } else {
                    $current = $candidate;
                }
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Parte un texto por palabras en trozos de hasta $chunkSize caracteres.
     */
    protected function splitByWords(string $text, int $chunkSize): array
    {
        $pieces = [];
        $current = '';

        foreach (preg_split('/\s+/u', $text) ?: [$text] as $word) {
            // Una "palabra" más larga que el límite se corta sin más.
            if (mb_strlen($word) > $chunkSize) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }
                foreach (mb_str_split($word, $chunkSize) as $part) {
                    $pieces[] = $part;
                }
                continue;
            }

            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if (mb_strlen($candidate) > $chunkSize) {
                $pieces[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * Genera clave de caché para traducciones
     */
    protected function getTranslationCacheKey(string $text, string $source, string $target): string
    {
        return 'translation_' . md5($text . '_' . $source . '_' . $target);
    }

    protected function availabilityCacheKey(): string
    {
        return 'libretranslate_available_' . md5($this->translationApiUrl);
    }

    /**
     * Recuerda si el traductor responde: 30 s si está arriba, 15 s si está caído.
     */
    protected function rememberAvailability(bool $available): void
    {
        Cache::put($this->availabilityCacheKey(), $available ? 1 : 0, $available ? 30 : 15);
    }

    protected function withApiKey(array $payload): array
    {
        if ($this->apiKey) {
            $payload['api_key'] = $this->apiKey;
        }

        return $payload;
    }

    /**
     * Limpia caché de traducciones (útil para mantenimiento)
     */
    public function clearTranslationCache(): void
    {
        // Esto requeriría implementar un sistema de tags en caché
        // Por ahora, log de la acción
        Log::info('Translation cache clear requested');
    }

    /**
     * Obtiene estadísticas del servicio de traducción
     */
    public function getStats(): array
    {
        return [
            'service_available' => $this->isAvailable(),
            'api_url' => $this->translationApiUrl,
            'default_timeout' => $this->defaultTimeout,
            'cache_timeout' => $this->cacheTimeout,
        ];
    }

    /**
     * Prueba la conexión con LibreTranslate
     */
    public function testConnection(): array
    {
        try {
            Log::info('Testing LibreTranslate connection', ['url' => $this->translationApiUrl]);

            // Probar endpoint de idiomas
            $response = Http::timeout(10)->get($this->translationApiUrl . '/languages');

            if (!$response->successful()) {
                return [
                    'success' => false,
                    'error' => 'HTTP ' . $response->status(),
                    'url' => $this->translationApiUrl
                ];
            }

            $languages = $response->json();
            $this->rememberAvailability(true);

            // Probar traducción simple
            $testTranslation = $this->translate('hello', 'es', 'en');

            return [
                'success' => true,
                'url' => $this->translationApiUrl,
                'languages_count' => count($languages),
                'test_translation' => $testTranslation,
                'available_languages' => array_slice(array_column($languages, 'code'), 0, 10)
            ];

        } catch (\Exception $e) {
            Log::error('LibreTranslate connection test failed', [
                'url' => $this->translationApiUrl,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'url' => $this->translationApiUrl
            ];
        }
    }
}
