<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use App\Exceptions\TranslationServiceException;

class TranslationService
{
    protected $translationApiUrl;
    protected $defaultTimeout;
    protected $cacheTimeout;

    public function __construct()
    {
        $this->translationApiUrl = env('LIBRETRANSLATE_URL', 'http://localhost:5001');
        $this->defaultTimeout = env('LIBRETRANSLATE_TIMEOUT', 30);
        $this->cacheTimeout = 86400; // 24 horas
    }

    /**
     * Verifica si el servicio de traducción está disponible
     */
    public function isAvailable(): bool
    {
        try {
            $response = Http::timeout(5)->get($this->translationApiUrl . '/languages');
            return $response->successful();
        } catch (ConnectionException $e) {
            Log::warning('Translation service connection timeout: ' . $e->getMessage());
            return false;
        } catch (\Exception $e) {
            Log::warning('Translation service not available: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Detecta el idioma de un texto
     */
    public function detectLanguage(string $text): string
    {
        $cacheKey = 'detect_' . md5($text);
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($text) {
            if (!$this->isAvailable()) {
                Log::info('Translation service not available, using default language');
                return 'es'; // Fallback por defecto
            }

            try {
                $response = Http::timeout($this->defaultTimeout)
                    ->post($this->translationApiUrl . '/detect', ['q' => $text]);
                
                if (!$response->successful()) {
                    Log::warning('Language detection failed', [
                        'status' => $response->status(),
                        'text_length' => strlen($text)
                    ]);
                    return 'es';
                }
                
                $result = $response->json();
                return $result[0]['language'] ?? 'es';
                
            } catch (ConnectionException $e) {
                Log::warning('Language detection timeout', ['text_length' => strlen($text)]);
                return 'es';
            } catch (\Exception $e) {
                Log::error('Language detection unexpected error', [
                    'error' => $e->getMessage(),
                    'text_length' => strlen($text)
                ]);
                return 'es';
            }
        });
    }

    /**
     * Traduce un texto a un idioma específico
     */
    public function translate(string $text, string $targetLanguage = 'es', ?string $sourceLanguage = null): string
    {
        // Validaciones básicas
        if (empty(trim($text))) {
            return $text;
        }

        // Validar longitud del texto
        if (strlen($text) > 10000) {
            throw TranslationServiceException::textTooLong(strlen($text));
        }

        // Detectar idioma origen si no se proporciona
        if (!$sourceLanguage) {
            $sourceLanguage = $this->detectLanguage(substr($text, 0, 1000));
        }

        // Si ya está en el idioma destino, no traducir
        if ($sourceLanguage === $targetLanguage) {
            return $text;
        }

        $cacheKey = $this->getTranslationCacheKey($text, $sourceLanguage, $targetLanguage);
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($text, $sourceLanguage, $targetLanguage) {
            if (!$this->isAvailable()) {
                Log::warning('LibreTranslate service not available', [
                    'url' => $this->translationApiUrl,
                    'source' => $sourceLanguage,
                    'target' => $targetLanguage
                ]);
                throw TranslationServiceException::serviceUnavailable();
            }

            Log::info('Starting translation', [
                'url' => $this->translationApiUrl,
                'source' => $sourceLanguage,
                'target' => $targetLanguage,
                'text_length' => strlen($text)
            ]);

            try {
                $requestData = [
                    'q' => $text,
                    'source' => $sourceLanguage,
                    'target' => $targetLanguage,
                    'format' => 'text',
                ];

                // Agregar API key si está configurada
                $apiKey = env('LIBRETRANSLATE_API_KEY');
                if (!empty($apiKey)) {
                    $requestData['api_key'] = $apiKey;
                }

                $response = Http::timeout($this->defaultTimeout)
                    ->post($this->translationApiUrl . '/translate', $requestData);

                if (!$response->successful()) {
                    $context = [
                        'status' => $response->status(),
                        'source' => $sourceLanguage,
                        'target' => $targetLanguage,
                        'text_length' => strlen($text)
                    ];
                    
                    Log::warning('Translation request failed', $context);
                    
                    if ($response->status() === 400) {
                        throw TranslationServiceException::unsupportedLanguage($sourceLanguage);
                    }
                    
                    throw TranslationServiceException::serviceUnavailable();
                }
                
                $result = $response->json();
                return $result['translatedText'] ?? $text;
                
            } catch (ConnectionException $e) {
                Log::warning('Translation connection timeout', [
                    'source' => $sourceLanguage,
                    'target' => $targetLanguage,
                    'text_length' => strlen($text)
                ]);
                throw TranslationServiceException::translationTimeout($sourceLanguage, $targetLanguage, strlen($text));
                
            } catch (TranslationServiceException $e) {
                throw $e;
                
            } catch (\Exception $e) {
                Log::error('Translation unexpected error', [
                    'error' => $e->getMessage(),
                    'source' => $sourceLanguage,
                    'target' => $targetLanguage,
                    'text_length' => strlen($text)
                ]);
                throw new TranslationServiceException(
                    'Unexpected translation error', 
                    $sourceLanguage, 
                    $targetLanguage, 
                    strlen($text), 
                    500, 
                    $e
                );
            }
        });
    } 
   /**
     * Traduce múltiples textos a diferentes idiomas de forma asíncrona
     */
    public function translateToMultipleLanguages(string $text, array $targetLanguages): array
    {
        $translations = [];
        $sourceLanguage = $this->detectLanguage(substr($text, 0, 1000));

        foreach ($targetLanguages as $language) {
            $translations[$language] = $this->translate($text, $language, $sourceLanguage);
        }

        return $translations;
    }

    /**
     * Traduce texto largo dividiéndolo en chunks para evitar límites de API
     */
    public function translateLongText(string $text, string $targetLanguage = 'es', int $chunkSize = 2000): string
    {
        $text = trim($text);
        
        // Si el texto es corto, usar traducción normal
        if (strlen($text) <= $chunkSize) {
            return $this->translate($text, $targetLanguage);
        }

        $chunks = $this->splitTextIntoChunks($text, $chunkSize);
        $translatedChunks = [];
        $sourceLanguage = $this->detectLanguage(substr($text, 0, 1000));

        foreach ($chunks as $chunk) {
            $translatedChunks[] = $this->translate($chunk, $targetLanguage, $sourceLanguage);
            
            // Pequeña pausa para no sobrecargar la API
            usleep(100000); // 0.1 segundos
        }

        return implode(' ', $translatedChunks);
    }

    /**
     * Traduce texto por fragmentos para AJAX (con progreso)
     */
    public function translateFragment(string $text, int $start, int $length, string $targetLanguage = 'es'): array
    {
        $fragment = mb_substr($text, $start, $length);
        
        if (empty($fragment)) {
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
            $progress = min(100, (($start + $length) / strlen($text)) * 100);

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
     * Divide texto en chunks sin cortar palabras
     */
    protected function splitTextIntoChunks(string $text, int $chunkSize): array
    {
        $chunks = [];
        $start = 0;
        $length = strlen($text);

        while ($start < $length) {
            $chunk = mb_substr($text, $start, $chunkSize);

            // Buscar último espacio para no cortar palabras
            $lastSpace = mb_strrpos($chunk, ' ');
            if ($lastSpace !== false && ($start + $chunkSize) < $length) {
                $chunk = mb_substr($text, $start, $lastSpace);
                $start += $lastSpace + 1; // +1 para saltar el espacio
            } else {
                $start += $chunkSize;
            }

            $chunks[] = trim($chunk);
        }

        return array_filter($chunks); // Remover chunks vacíos
    }

    /**
     * Genera clave de caché para traducciones
     */
    protected function getTranslationCacheKey(string $text, string $source, string $target): string
    {
        return 'translation_' . md5($text . '_' . $source . '_' . $target);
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