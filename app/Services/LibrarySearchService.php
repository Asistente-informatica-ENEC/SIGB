<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use App\Exceptions\ExternalApiException;
use App\Exceptions\TranslationServiceException;

/**
 * Lógica de búsqueda de la biblioteca virtual, compartida por la búsqueda
 * normal (PublicSearchController) y la asíncrona (SearchExternalApisJob).
 *
 * Ningún método lanza excepciones por un fallo externo: una fuente caída
 * devuelve success = false con un mensaje para el usuario, y si el traductor
 * no responde se busca con el término original y se muestran los títulos
 * sin traducir.
 */
class LibrarySearchService
{
    public const SOURCES = ['gutenberg', 'pubmed', 'pmc'];

    /** Resultados que se piden y se muestran por fuente. */
    public const MAX_RESULTS = 20;

    protected const SOURCE_NAMES = [
        'gutenberg' => 'Project Gutenberg',
        'pubmed' => 'PubMed',
        'pmc' => 'PubMed Central',
    ];

    /** @var array<string, array<string, string>> */
    protected array $expandedQueries = [];

    protected bool $translationFailed = false;

    public function __construct(
        protected ExternalApiService $api,
        protected TranslationService $translator
    ) {
    }

    /**
     * Indica si alguna traducción falló desde que se creó el servicio
     * (el término de búsqueda o los títulos quedaron sin traducir).
     */
    public function translationFailed(): bool
    {
        return $this->translationFailed;
    }

    /**
     * Buscar en una fuente por su nombre.
     */
    public function search(string $source, string $query): array
    {
        return match ($source) {
            'gutenberg' => $this->searchGutenberg($query),
            'pubmed' => $this->searchPubMed($query),
            'pmc' => $this->searchPMC($query),
            default => throw new \InvalidArgumentException("Unknown source: {$source}"),
        };
    }

    /**
     * Project Gutenberg: se busca el término original y sus traducciones al
     * inglés, alemán y francés, cada una por separado.
     */
    public function searchGutenberg(string $query): array
    {
        $terms = array_values($this->expandQuery($query, ['en', 'de', 'fr']));

        try {
            $response = $this->api->searchGutenbergTerms($terms);
        } catch (ExternalApiException $e) {
            return $this->failure('gutenberg', $e);
        }

        $results = [];
        foreach (array_slice($response['results'], 0, self::MAX_RESULTS) as $book) {
            $title = trim((string) ($book['title'] ?? '')) ?: 'Sin título';

            $results[] = [
                'id' => $book['id'],
                'titulo_original' => $title,
                'titulo_traducido' => $title,
                'autores' => array_values(array_filter(array_column($book['authors'] ?? [], 'name'))),
                'idioma' => (string) ($book['languages'][0] ?? ''),
                'temas' => $book['subjects'] ?? [],
                'descargas' => (int) ($book['download_count'] ?? 0),
                'tiene_texto' => $this->api->gutenbergTextUrl($book) !== null,
            ];
        }

        return [
            'success' => true,
            'results' => $results,
            'count' => count($results),
            'source' => 'gutenberg',
            'terms' => $terms,
        ];
    }

    public function searchPubMed(string $query): array
    {
        return $this->searchNcbi('pubmed', $query);
    }

    public function searchPMC(string $query): array
    {
        return $this->searchNcbi('pmc', $query);
    }

    /**
     * PubMed y PMC: casi todo su contenido está en inglés, así que se busca
     * "(término original) OR (término en inglés)". NCBI sí admite OR.
     */
    protected function searchNcbi(string $source, string $query): array
    {
        $terms = array_values($this->expandQuery($query, ['en']));
        $term = count($terms) > 1
            ? implode(' OR ', array_map(fn ($t) => '(' . $this->balanceParentheses($t) . ')', $terms))
            : $terms[0];

        try {
            $response = $source === 'pubmed'
                ? $this->api->searchPubMed($term, self::MAX_RESULTS)
                : $this->api->searchPMC($term, self::MAX_RESULTS);
        } catch (ExternalApiException $e) {
            return $this->failure($source, $e);
        }

        $results = [];
        foreach ($response['results'] as $article) {
            $results[] = [
                'id' => $article['id'],
                'titulo' => $article['title'],
                'titulo_traducido' => $article['title'],
                'autores' => array_values(array_filter(array_map(
                    fn ($author) => is_array($author) ? (string) ($author['name'] ?? '') : (string) $author,
                    $article['authors'] ?? []
                ))),
                'fuente' => $article['source'] ?? '',
                'fecha_pub' => $article['pubdate'] ?? '',
                'source' => $source,
            ];
        }

        return [
            'success' => true,
            'results' => $results,
            'count' => (int) ($response['count'] ?? count($results)),
            'source' => $source,
            'terms' => $terms,
        ];
    }

    /**
     * Traduce los títulos de una lista de resultados en una sola petición
     * por idioma. Si el traductor falla, los títulos quedan en su idioma.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function translateTitles(array $items, string $source, string $targetLanguage = 'es'): array
    {
        $titleKey = $source === 'gutenberg' ? 'titulo_original' : 'titulo';
        $groups = [];

        foreach ($items as $index => $item) {
            $title = (string) ($item[$titleKey] ?? '');
            $items[$index]['titulo_traducido'] = $title;

            // Gutendex informa el idioma de cada libro; los títulos de NCBI están en inglés.
            $language = $source === 'gutenberg' ? ((string) ($item['idioma'] ?? '') ?: 'en') : 'en';
            if ($title !== '' && $language !== $targetLanguage) {
                $groups[$language][$index] = $title;
            }
        }

        foreach ($groups as $language => $titles) {
            try {
                foreach ($this->translator->translateBatch($titles, $targetLanguage, $language) as $index => $translated) {
                    $items[$index]['titulo_traducido'] = $translated;
                }
            } catch (TranslationServiceException $e) {
                // 400 = idioma que LibreTranslate no soporta (latín, tagalo...): no es una caída.
                if ($e->getCode() !== 400) {
                    $this->translationFailed = true;
                }
                Log::info('Title translation failed', [
                    'source' => $source,
                    'language' => $language,
                    'titles' => count($titles),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $items;
    }

    /**
     * Devuelve el término original y sus traducciones a los idiomas pedidos,
     * sin repetidos: ['original' => ..., 'en' => ..., 'de' => ...].
     *
     * @param  array<int, string>  $languages
     * @return array<string, string>
     */
    public function expandQuery(string $query, array $languages = ['en']): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
        $cacheKey = $query . '|' . implode(',', $languages);

        if (isset($this->expandedQueries[$cacheKey])) {
            return $this->expandedQueries[$cacheKey];
        }

        $terms = ['original' => $query];
        $add = function (string $language, string $translation) use (&$terms) {
            $translation = trim($translation);
            $known = array_map('mb_strtolower', $terms);
            if ($translation !== '' && !in_array(mb_strtolower($translation), $known, true)) {
                $terms[$language] = $translation;
            }
        };

        try {
            // La detección de idioma no es fiable con una o dos palabras:
            // "cancer de mama" sale como rumano y "enfermeria" como danés.
            // Como los usuarios escriben en español, la consulta se trata
            // como español salvo que se detecte inglés.
            $source = $this->translator->detectLanguage($query) === 'en' ? 'en' : 'es';

            foreach ($languages as $language) {
                if ($language !== $source) {
                    $add($language, $this->translator->translate($query, $language, $source));
                }
            }

            // "Don Quijote" o "cancer" también salen como inglés: si no hay un
            // término en inglés distinto, se prueba traduciendo desde español.
            if (in_array('en', $languages, true) && $source === 'en') {
                $add('en', $this->translator->translate($query, 'en', 'es'));
            }
        } catch (TranslationServiceException $e) {
            $this->translationFailed = true;
            Log::info('Query translation failed, searching with the original term', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->expandedQueries[$cacheKey] = $terms;
    }

    /**
     * Quita los paréntesis de un término si no están balanceados, para no
     * romper la expresión "(a) OR (b)" que se envía a NCBI.
     */
    protected function balanceParentheses(string $term): string
    {
        if (substr_count($term, '(') === substr_count($term, ')')) {
            return $term;
        }

        return trim(str_replace(['(', ')'], ' ', $term));
    }

    protected function failure(string $source, ExternalApiException $e): array
    {
        $name = self::SOURCE_NAMES[$source] ?? $source;

        $message = match ($e->getCode()) {
            408 => "{$name} no respondió a tiempo. Intenta nuevamente en unos minutos.",
            503 => "{$name} no está disponible temporalmente. Intenta nuevamente en unos minutos.",
            429 => "{$name} recibió demasiadas consultas. Espera un momento antes de buscar otra vez.",
            default => "No se pudo consultar {$name}. Intenta nuevamente.",
        };

        Log::warning('Library search failed', [
            'source' => $source,
            'error' => $e->getMessage(),
            'context' => $e->getContext(),
        ]);

        return [
            'success' => false,
            'results' => [],
            'count' => 0,
            'error' => $message,
            'source' => $source,
        ];
    }
}
