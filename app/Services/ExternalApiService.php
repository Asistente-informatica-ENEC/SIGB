<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use App\Exceptions\ExternalApiException;

/**
 * Consumo de las APIs externas de la biblioteca virtual:
 * Gutendex (Project Gutenberg) y las E-utilities de NCBI (PubMed y PMC).
 *
 * Reglas comunes:
 *  - Solo se guardan en caché las respuestas correctas. Un fallo nunca se cachea.
 *  - Un fallo se comunica siempre con ExternalApiException.
 *  - Si Gutendex deja de responder se recuerda durante un minuto: mientras
 *    tanto se le sigue consultando, pero con una espera muy corta y sin
 *    reintentos, para que las búsquedas no esperen cada una al tiempo máximo.
 */
class ExternalApiService
{
    protected const GUTENDEX_URL = 'https://gutendex.com/books/';
    protected const NCBI_URL = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/';

    /** Únicos servidores desde los que se descarga el texto de un libro. */
    protected const GUTENBERG_HOSTS = ['www.gutenberg.org', 'gutenberg.org'];

    /** Tamaño máximo de un libro que se guarda en caché (bytes). */
    protected const MAX_CACHED_CONTENT = 3_000_000;

    protected $defaultTimeout;
    protected $gutenbergTimeout;
    protected $gutenbergProbeTimeout;
    protected $cacheTimeout;
    protected $maxRetries;
    protected $downTimeout;

    public function __construct()
    {
        $this->defaultTimeout = 20;
        $this->gutenbergTimeout = 8;
        $this->gutenbergProbeTimeout = 2; // espera mientras Gutendex está marcado como caído
        $this->cacheTimeout = 86400; // 24 horas
        $this->maxRetries = 2;       // intentos por petición
        $this->downTimeout = 60;     // segundos que se recuerda una caída
    }

    // ---------------------------------------------------------------------
    // Project Gutenberg (Gutendex)
    // ---------------------------------------------------------------------

    /**
     * Buscar libros en Gutenberg con un solo término.
     */
    public function searchGutenberg(string $searchTerm, int $page = 1): array
    {
        return $this->searchGutenbergTerms([$searchTerm], $page);
    }

    /**
     * Buscar libros en Gutenberg con varios términos alternativos.
     *
     * Gutendex no tiene operador OR: exige que aparezcan todas las palabras
     * del parámetro "search". Por eso cada término se consulta por separado
     * (en paralelo) y los resultados se unen sin duplicados, respetando el
     * orden de los términos.
     *
     * @param  array<int, string>  $terms
     */
    public function searchGutenbergTerms(array $terms, int $page = 1): array
    {
        $terms = array_values(array_unique(array_filter(
            array_map(fn ($term) => trim((string) $term), $terms),
            fn ($term) => $term !== ''
        )));

        if (empty($terms)) {
            return ['success' => true, 'results' => [], 'count' => 0, 'next' => null, 'previous' => null];
        }

        $data = [];
        $missing = [];

        foreach ($terms as $index => $term) {
            $cached = Cache::get($this->gutenbergCacheKey($term, $page));
            if (is_array($cached)) {
                $data[$index] = $cached;
            } else {
                $missing[$index] = $term;
            }
        }

        if (!empty($missing)) {
            $context = ['search_terms' => array_values($missing), 'page' => $page];

            // Con Gutendex marcado como caído se hace un único intento corto.
            // Suele seguir sirviendo las consultas que tiene en su propia caché
            // aunque su servidor no responda al resto.
            $wasDown = $this->isDown('gutenberg');
            $timeout = $wasDown ? $this->gutenbergProbeTimeout : $this->gutenbergTimeout;
            $attempts = $wasDown ? 1 : $this->maxRetries;
            $lastFailure = null;

            // Términos a consultar en cada intento. Solo se reintentan los que
            // recibieron un error rápido del servidor: repetir uno que agotó el
            // tiempo de espera solo haría esperar otra vez lo mismo.
            $pending = $missing;

            for ($attempt = 1; $attempt <= $attempts && !empty($pending); $attempt++) {
                if ($attempt > 1) {
                    usleep(500000);
                }

                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn ($index) => $pool->as((string) $index)
                        ->connectTimeout(min(5, $timeout))
                        ->timeout($timeout)
                        ->get(self::GUTENDEX_URL, array_filter([
                            'search' => $pending[$index],
                            'page' => $page > 1 ? $page : null,
                        ])),
                    array_keys($pending)
                ));

                $retry = [];

                foreach ($responses as $index => $response) {
                    $isResponse = $response instanceof Response;

                    if ($isResponse && $response->successful() && is_array($response->json('results'))) {
                        $data[$index] = [
                            'results' => $response->json('results'),
                            'count' => (int) $response->json('count', 0),
                            'next' => $response->json('next'),
                            'previous' => $response->json('previous'),
                        ];
                        Cache::put($this->gutenbergCacheKey($missing[$index], $page), $data[$index], $this->cacheTimeout);
                        unset($missing[$index]);
                    } elseif ($isResponse && $response->status() === 404) {
                        // Página inexistente: no hay más resultados para ese término.
                        $data[$index] = ['results' => [], 'count' => 0, 'next' => null, 'previous' => null];
                        unset($missing[$index]);
                    } else {
                        $lastFailure = $response;
                        if ($isResponse && in_array($response->status(), [429, 500, 502, 503, 504], true)) {
                            $retry[$index] = $missing[$index];
                        }
                    }
                }

                $pending = $retry;
            }

            if (!empty($missing)) {
                $this->markDown('gutenberg');

                Log::warning('Gutenberg search failed', $context + [
                    'failure' => $lastFailure instanceof Response ? 'HTTP ' . $lastFailure->status() : 'connection',
                ]);

                // Con resultados de al menos un término se sigue adelante.
                if (empty($data)) {
                    throw $this->exceptionFor('Gutenberg', $lastFailure, $context);
                }
            } elseif ($wasDown) {
                $this->markUp('gutenberg');
            }
        }

        ksort($data);

        // Se intercalan los resultados de cada término (uno de cada uno por
        // turno) para que ninguno acapare los primeros puestos.
        $results = [];
        $lists = array_map(fn ($termData) => array_values($termData['results']), array_values($data));
        $longest = empty($lists) ? 0 : max(array_map('count', $lists));

        for ($position = 0; $position < $longest; $position++) {
            foreach ($lists as $list) {
                $book = $list[$position] ?? null;
                if (is_array($book) && isset($book['id']) && !isset($results[$book['id']])) {
                    $results[$book['id']] = $book;
                }
            }
        }

        $first = reset($data);

        return [
            'success' => true,
            'results' => array_values($results),
            'count' => count($terms) === 1 ? $first['count'] : count($results),
            'next' => count($terms) === 1 ? $first['next'] : null,
            'previous' => count($terms) === 1 ? $first['previous'] : null,
        ];
    }

    /**
     * Obtener detalles de un libro específico de Gutenberg
     */
    public function getGutenbergBook(int $bookId): array
    {
        $cacheKey = 'gutenberg_book_' . $bookId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $context = ['book_id' => $bookId];
        $wasDown = $this->isDown('gutenberg');
        $timeout = $wasDown ? $this->gutenbergProbeTimeout : $this->gutenbergTimeout;

        try {
            $response = Http::connectTimeout(min(5, $timeout))
                ->timeout($timeout)
                ->retry($wasDown ? 1 : $this->maxRetries, 500, $this->retryWhen(), throw: false)
                ->get(self::GUTENDEX_URL . $bookId . '/');
        } catch (ConnectionException $e) {
            Log::warning('Gutenberg book connection timeout', $context);
            $this->markDown('gutenberg');
            throw ExternalApiException::connectionTimeout('Gutenberg', $context);
        }

        if ($response->status() === 404) {
            throw new ExternalApiException('Book not found', 'Gutenberg', $context, 404);
        }

        if (!$response->successful() || !is_array($response->json())) {
            if ($response->serverError()) {
                $this->markDown('gutenberg');
            }
            throw $this->exceptionFor('Gutenberg', $response, $context);
        }

        $result = ['success' => true, 'book' => $response->json()];
        Cache::put($cacheKey, $result, $this->cacheTimeout);

        return $result;
    }

    /**
     * Devuelve la URL del texto plano de un libro a partir de los formatos
     * que informa Gutendex, o null si el libro no tiene versión en texto.
     */
    public function gutenbergTextUrl(array $book): ?string
    {
        $formats = $book['formats'] ?? [];
        if (!is_array($formats)) {
            return null;
        }

        foreach (['text/plain; charset=utf-8', 'text/plain; charset=us-ascii', 'text/plain'] as $type) {
            if (!empty($formats[$type]) && is_string($formats[$type])) {
                return $formats[$type];
            }
        }

        foreach ($formats as $type => $url) {
            if (is_string($type) && str_starts_with($type, 'text/plain') && is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * Obtener contenido de texto de un libro.
     *
     * Solo se descargan URLs https de gutenberg.org: la URL no debe venir
     * nunca de un parámetro que controle el visitante.
     */
    public function getBookContent(string $textUrl): array
    {
        $context = ['url' => $textUrl];

        if (!$this->isAllowedGutenbergUrl($textUrl)) {
            Log::warning('Blocked book content URL', $context);
            throw new ExternalApiException('URL not allowed', 'Gutenberg', $context, 400);
        }

        $cacheKey = 'gutenberg_content_' . md5($textUrl);
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return ['success' => true, 'content' => $cached];
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(30)
                ->withOptions(['allow_redirects' => [
                    'max' => 3,
                    'protocols' => ['https'],
                    'on_redirect' => function ($request, $response, $uri) {
                        if (!in_array(strtolower($uri->getHost()), self::GUTENBERG_HOSTS, true)) {
                            throw new \RuntimeException('Redirect to a host that is not allowed');
                        }
                    },
                ]])
                ->retry($this->maxRetries, 500, $this->retryWhen(), throw: false)
                ->get($textUrl);
        } catch (ConnectionException $e) {
            Log::warning('Book content connection timeout', $context);
            throw ExternalApiException::connectionTimeout('Gutenberg', $context);
        } catch (\Exception $e) {
            Log::error('Book content unexpected error', $context + ['error' => $e->getMessage()]);
            throw new ExternalApiException('Unexpected error fetching content', 'Gutenberg', $context, 500, $e);
        }

        if ($response->status() === 404) {
            throw new ExternalApiException('Content not found', 'Gutenberg', $context, 404);
        }

        if (!$response->successful()) {
            throw $this->exceptionFor('Gutenberg', $response, $context);
        }

        $content = $this->toUtf8($response->body());

        if (strlen($content) <= self::MAX_CACHED_CONTENT) {
            Cache::put($cacheKey, $content, $this->cacheTimeout);
        }

        return ['success' => true, 'content' => $content];
    }

    // ---------------------------------------------------------------------
    // NCBI: PubMed y PMC
    // ---------------------------------------------------------------------

    /**
     * Buscar artículos en PMC
     */
    public function searchPMC(string $searchTerm, int $maxResults = 20): array
    {
        return $this->searchNcbi('pmc', 'PMC', $searchTerm, $maxResults);
    }

    /**
     * Buscar artículos en PubMed
     */
    public function searchPubMed(string $searchTerm, int $maxResults = 20): array
    {
        return $this->searchNcbi('pubmed', 'PubMed', $searchTerm, $maxResults);
    }

    /**
     * Búsqueda en una base de datos de NCBI, ordenada por relevancia.
     *
     * $searchTerm se envía tal cual, así que admite la sintaxis de NCBI
     * (por ejemplo "(insuficiencia cardiaca) OR (heart failure)").
     */
    protected function searchNcbi(string $db, string $service, string $searchTerm, int $maxResults): array
    {
        $searchTerm = trim($searchTerm);
        if ($searchTerm === '') {
            return ['success' => true, 'results' => [], 'count' => 0];
        }

        $cacheKey = $db . '_search_' . md5($searchTerm . '|' . $maxResults);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $context = ['search_term' => $searchTerm, 'max_results' => $maxResults];

        $search = $this->ncbiGet($service, 'esearch.fcgi', [
            'db' => $db,
            'term' => $searchTerm,
            'retmax' => $maxResults,
            'retmode' => 'json',
            'sort' => 'relevance',
        ], $context);

        $searchResult = $search->json('esearchresult');
        if (!is_array($searchResult) || isset($searchResult['ERROR'])) {
            Log::warning("{$service} search returned an error", $context + ['error' => $searchResult['ERROR'] ?? 'invalid body']);
            throw ExternalApiException::invalidResponse($service, $context);
        }

        $ids = array_values(array_filter($searchResult['idlist'] ?? [], fn ($id) => ctype_digit((string) $id)));
        $total = (int) ($searchResult['count'] ?? count($ids));

        if (empty($ids)) {
            $result = ['success' => true, 'results' => [], 'count' => 0];
            Cache::put($cacheKey, $result, $this->cacheTimeout);
            return $result;
        }

        // Pequeña pausa para respetar el límite de NCBI (3 peticiones/segundo sin clave)
        usleep(120000);

        $summary = $this->ncbiGet($service, 'esummary.fcgi', [
            'db' => $db,
            'id' => implode(',', $ids),
            'retmode' => 'json',
        ], $context);

        $summaries = $summary->json('result');
        if (!is_array($summaries)) {
            throw ExternalApiException::invalidResponse($service, $context);
        }

        $results = [];
        foreach ($ids as $id) {
            $item = $summaries[$id] ?? [];
            $results[] = [
                'id' => (string) $id,
                'title' => $this->cleanInline((string) ($item['title'] ?? '')) ?: 'Sin título',
                'authors' => is_array($item['authors'] ?? null) ? $item['authors'] : [],
                'source' => (string) ($item['source'] ?? ''),
                'pubdate' => (string) ($item['pubdate'] ?? ''),
            ];
        }

        $result = ['success' => true, 'results' => $results, 'count' => $total];
        Cache::put($cacheKey, $result, $this->cacheTimeout);

        return $result;
    }

    /**
     * Obtener contenido completo de un artículo PubMed
     */
    public function getPubMedArticle(string $articleId): array
    {
        $articleId = trim($articleId);
        if (!ctype_digit($articleId)) {
            return ['success' => false, 'error' => 'Article not found'];
        }

        $cacheKey = 'pubmed_article_v2_' . $articleId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $context = ['article_id' => $articleId];

        $response = $this->ncbiGet('PubMed', 'efetch.fcgi', [
            'db' => 'pubmed',
            'id' => $articleId,
            'retmode' => 'xml',
        ], $context);

        $xpath = $this->loadXml($response->body());
        if (!$xpath) {
            throw ExternalApiException::invalidResponse('PubMed', $context);
        }

        $article = $xpath->query('//PubmedArticle')->item(0);
        if (!$article) {
            return ['success' => false, 'error' => 'Article not found'];
        }

        // Abstract: se conservan las etiquetas de sección (BACKGROUND, METHODS...).
        $paragraphs = [];
        foreach ($xpath->query('.//Abstract/AbstractText', $article) as $node) {
            $text = $this->nodeText($node);
            if ($text === '') {
                continue;
            }
            $label = trim((string) $node->getAttribute('Label'));
            $paragraphs[] = $label !== '' ? "{$label}: {$text}" : $text;
        }

        $authors = [];
        foreach ($xpath->query('.//AuthorList/Author', $article) as $author) {
            $name = trim($this->firstText($xpath, 'ForeName', $author) . ' ' . $this->firstText($xpath, 'LastName', $author));
            if ($name === '') {
                $name = $this->firstText($xpath, 'CollectiveName', $author);
            }
            if ($name !== '') {
                $authors[] = $name;
            }
        }

        $year = $this->firstText($xpath, './/JournalIssue/PubDate/Year', $article);
        if ($year === '' && preg_match('/\d{4}/', $this->firstText($xpath, './/JournalIssue/PubDate/MedlineDate', $article), $match)) {
            $year = $match[0];
        }
        if ($year === '') {
            $year = $this->firstText($xpath, './/ArticleDate/Year', $article);
        }

        $result = [
            'success' => true,
            'article' => [
                'title' => $this->firstText($xpath, './/ArticleTitle', $article),
                'abstract' => implode("\n\n", $paragraphs),
                'authors' => $authors,
                'year' => $year,
                'doi' => $this->firstText($xpath, './PubmedData/ArticleIdList/ArticleId[@IdType="doi"]', $article),
                'institution' => $this->firstText($xpath, './/AuthorList/Author/AffiliationInfo/Affiliation', $article),
                'journal' => $this->firstText($xpath, './/Journal/Title', $article),
            ],
        ];

        Cache::put($cacheKey, $result, $this->cacheTimeout);

        return $result;
    }

    /**
     * Obtener contenido completo de un artículo PMC
     */
    public function getPMCArticle(string $articleId): array
    {
        $articleId = preg_replace('/^PMC/i', '', trim($articleId));
        if (!ctype_digit((string) $articleId)) {
            return ['success' => false, 'error' => 'Article not found'];
        }

        $cacheKey = 'pmc_article_v2_' . $articleId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $context = ['article_id' => $articleId];

        $response = $this->ncbiGet('PMC', 'efetch.fcgi', [
            'db' => 'pmc',
            'id' => $articleId,
            'retmode' => 'xml',
        ], $context);

        $xpath = $this->loadXml($response->body());
        if (!$xpath) {
            throw ExternalApiException::invalidResponse('PMC', $context);
        }

        $article = $xpath->query('//article')->item(0);
        $meta = $article ? $xpath->query('./front/article-meta', $article)->item(0) : null;
        if (!$article || !$meta) {
            return ['success' => false, 'error' => 'Article not found'];
        }

        $authors = [];
        foreach ($xpath->query('./contrib-group/contrib[@contrib-type="author"]', $meta) as $contrib) {
            $name = trim($this->firstText($xpath, './/name/given-names', $contrib) . ' ' . $this->firstText($xpath, './/name/surname', $contrib));
            if ($name === '') {
                $name = $this->firstText($xpath, './/collab', $contrib);
            }
            if ($name !== '') {
                $authors[] = $name;
            }
        }

        // Resumen principal: se descartan los resúmenes gráficos o de portada.
        $abstractNode = $xpath->query('./abstract[not(@abstract-type)]', $meta)->item(0)
            ?? $xpath->query('./abstract[not(@abstract-type="graphical") and not(@abstract-type="toc") and not(@abstract-type="teaser")]', $meta)->item(0);

        $bodyNode = $xpath->query('./body', $article)->item(0);

        $result = [
            'success' => true,
            'article' => [
                'title' => $this->blockText($xpath->query('./title-group/article-title', $meta)->item(0)),
                'authors' => $authors,
                'year' => $this->firstText($xpath, './pub-date/year', $meta),
                'doi' => $this->firstText($xpath, './article-id[@pub-id-type="doi"]', $meta),
                'abstract' => $abstractNode ? implode("\n\n", $this->blocksToText($abstractNode)) : '',
                'content' => $bodyNode ? implode("\n\n", $this->blocksToText($bodyNode)) : '',
                // PMC no entrega el cuerpo de los artículos cuyo editor no lo permite.
                'full_text' => $bodyNode !== null,
            ],
        ];

        Cache::put($cacheKey, $result, $this->cacheTimeout);

        return $result;
    }

    // ---------------------------------------------------------------------
    // Estado del servicio
    // ---------------------------------------------------------------------

    /**
     * Verificar disponibilidad de APIs externas
     */
    public function checkApiAvailability(): array
    {
        $results = [];

        // Verificar Gutenberg
        try {
            $response = Http::timeout(5)->get(self::GUTENDEX_URL, ['page' => 1]);
            $results['gutenberg'] = $response->successful();
        } catch (\Exception $e) {
            $results['gutenberg'] = false;
        }

        // Verificar NCBI (PubMed/PMC)
        try {
            $response = Http::timeout(5)->get(self::NCBI_URL . 'einfo.fcgi');
            $results['ncbi'] = $response->successful();
        } catch (\Exception $e) {
            $results['ncbi'] = false;
        }

        return $results;
    }

    /**
     * Obtener estadísticas del servicio
     */
    public function getStats(): array
    {
        $availability = $this->checkApiAvailability();

        return [
            'default_timeout' => $this->defaultTimeout,
            'cache_timeout' => $this->cacheTimeout,
            'max_retries' => $this->maxRetries,
            'api_availability' => $availability,
        ];
    }

    /**
     * Limpiar caché de APIs externas
     */
    public function clearApiCache(): void
    {
        Log::info('External API cache clear requested');
        // Implementar limpieza específica si es necesario
    }

    // ---------------------------------------------------------------------
    // Utilidades internas
    // ---------------------------------------------------------------------

    /**
     * Petición GET a las E-utilities con reintentos ante errores temporales.
     */
    protected function ncbiGet(string $service, string $endpoint, array $params, array $context = []): Response
    {
        if ($apiKey = config('services.ncbi.api_key')) {
            $params['api_key'] = $apiKey;
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout($this->defaultTimeout)
                ->retry($this->maxRetries + 1, 700, $this->retryWhen(), throw: false)
                ->get(self::NCBI_URL . $endpoint, $params);
        } catch (ConnectionException $e) {
            Log::warning("{$service} connection timeout", $context);
            throw ExternalApiException::connectionTimeout($service, $context);
        }

        if (!$response->successful()) {
            Log::warning("{$service} request failed", $context + ['status' => $response->status()]);
            throw $this->exceptionFor($service, $response, $context);
        }

        return $response;
    }

    /**
     * Solo se reintenta ante fallos de conexión, límites de frecuencia y errores del servidor.
     */
    protected function retryWhen(): \Closure
    {
        return function ($exception) {
            if ($exception instanceof ConnectionException) {
                return true;
            }

            return $exception instanceof RequestException
                && in_array($exception->response->status(), [429, 500, 502, 503, 504], true);
        };
    }

    /**
     * Traduce una respuesta fallida (o un error de conexión) a la excepción del módulo.
     */
    protected function exceptionFor(string $service, mixed $failure, array $context): ExternalApiException
    {
        if (!$failure instanceof Response) {
            return ExternalApiException::connectionTimeout($service, $context);
        }

        $context['status'] = $failure->status();

        return match (true) {
            $failure->status() === 429 => ExternalApiException::rateLimitExceeded($service, $context),
            $failure->status() >= 500 => ExternalApiException::serviceUnavailable($service, $context),
            default => ExternalApiException::invalidResponse($service, $context),
        };
    }

    protected function gutenbergCacheKey(string $term, int $page): string
    {
        return 'gutenberg_search_' . md5(mb_strtolower($term) . '|' . $page);
    }

    protected function isDown(string $service): bool
    {
        return (bool) Cache::get('external_api_down_' . $service);
    }

    protected function markDown(string $service): void
    {
        Cache::put('external_api_down_' . $service, 1, $this->downTimeout);
    }

    protected function markUp(string $service): void
    {
        Cache::forget('external_api_down_' . $service);
    }

    protected function isAllowedGutenbergUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower($parts['host'] ?? ''), self::GUTENBERG_HOSTS, true)
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['port']);
    }

    /**
     * Los textos antiguos de Gutenberg vienen en ISO-8859-1; sin convertirlos
     * la vista los mostraría vacíos.
     */
    protected function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
        }

        return $content;
    }

    protected function loadXml(string $xml): ?\DOMXPath
    {
        if (trim($xml) === '') {
            return null;
        }

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: nunca se descargan DTD ni entidades externas.
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? new \DOMXPath($dom) : null;
    }

    /**
     * Texto completo de un nodo, incluido el de sus etiquetas en línea
     * (cursivas, superíndices, enlaces...), con los espacios normalizados.
     */
    protected function nodeText(?\DOMNode $node): string
    {
        if (!$node) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
    }

    protected function firstText(\DOMXPath $xpath, string $query, \DOMNode $context): string
    {
        return $this->nodeText($xpath->query($query, $context)->item(0));
    }

    /**
     * Quita entidades y etiquetas de formato de un título. No se usa
     * strip_tags: se comería el texto de títulos como "p<0.05".
     */
    protected function cleanInline(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('#</?(?:i|b|u|em|strong|sub|sup|italic|bold)\b[^>]*>#i', '', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * Convierte un bloque JATS (resumen o cuerpo de un artículo PMC) en una
     * lista de párrafos, recorriendo también las subsecciones anidadas.
     *
     * @return array<int, string>
     */
    protected function blocksToText(\DOMNode $node): array
    {
        $blocks = [];

        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }

            switch ($child->nodeName) {
                case 'title':
                case 'p':
                    $text = $this->blockText($child);
                    if ($text !== '') {
                        $blocks[] = $text;
                    }
                    break;

                case 'list':
                    foreach ($child->getElementsByTagName('list-item') as $item) {
                        // Solo los elementos directos de esta lista.
                        if ($item->parentNode === $child && ($text = $this->blockText($item)) !== '') {
                            $blocks[] = '• ' . $text;
                        }
                    }
                    break;

                case 'sec':
                case 'boxed-text':
                case 'disp-quote':
                case 'statement':
                    array_push($blocks, ...$this->blocksToText($child));
                    break;

                // Tablas, figuras, fórmulas y bibliografía no se muestran.
                default:
                    break;
            }
        }

        return $blocks;
    }

    /**
     * Texto de un párrafo JATS sin tablas, figuras, fórmulas ni llamadas a
     * la bibliografía (que dejarían números sueltos pegados a las palabras).
     */
    protected function blockText(?\DOMNode $node): string
    {
        if (!$node) {
            return '';
        }

        $clone = $node->cloneNode(true);

        if ($clone instanceof \DOMElement) {
            $remove = [];
            foreach (['table-wrap', 'fig', 'graphic', 'media', 'supplementary-material', 'disp-formula', 'tex-math'] as $tag) {
                foreach ($clone->getElementsByTagName($tag) as $element) {
                    $remove[] = $element;
                }
            }
            foreach ($clone->getElementsByTagName('xref') as $element) {
                if ($element->getAttribute('ref-type') === 'bibr') {
                    $remove[] = $element;
                }
            }
            foreach ($remove as $element) {
                $element->parentNode?->removeChild($element);
            }
        }

        $text = $this->nodeText($clone);

        // Restos de las citas eliminadas: "[, ]", "( – )", espacio antes de un signo.
        $text = preg_replace('/\s*[\[(][\s,;\x{2013}\x{2014}-]*[\])]/u', '', $text) ?? $text;
        $text = preg_replace('/\s+([,.;:])/u', '$1', $text) ?? $text;

        return trim($text);
    }
}
