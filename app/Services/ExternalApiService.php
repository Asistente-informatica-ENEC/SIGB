<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use App\Exceptions\ExternalApiException;

class ExternalApiService
{
    protected $defaultTimeout;
    protected $cacheTimeout;
    protected $maxRetries;

    public function __construct()
    {
        $this->defaultTimeout = 30;
        $this->cacheTimeout = 86400; // 24 horas
        $this->maxRetries = 2;
    }

    /**
     * Buscar libros en Gutenberg
     */
    public function searchGutenberg(string $searchTerm, int $page = 1): array
    {
        $cacheKey = 'gutenberg_' . md5($searchTerm . '_page_' . $page);
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($searchTerm, $page) {
            try {
                $response = Http::timeout($this->defaultTimeout)->get("https://gutendex.com/books", [
                    'search' => $searchTerm,
                    'page' => $page,
                ]);
                
                if (!$response->successful()) {
                    $context = [
                        'status' => $response->status(),
                        'search_term' => $searchTerm,
                        'page' => $page
                    ];
                    
                    if ($response->status() === 429) {
                        throw ExternalApiException::rateLimitExceeded('Gutenberg', $context);
                    } elseif ($response->status() >= 500) {
                        throw ExternalApiException::serviceUnavailable('Gutenberg', $context);
                    } else {
                        throw ExternalApiException::invalidResponse('Gutenberg', $context);
                    }
                }
                
                $data = $response->json();
                return [
                    'success' => true,
                    'results' => $data['results'] ?? [],
                    'count' => $data['count'] ?? 0,
                    'next' => $data['next'] ?? null,
                    'previous' => $data['previous'] ?? null,
                ];
                
            } catch (ConnectionException $e) {
                $context = ['search_term' => $searchTerm, 'page' => $page];
                Log::warning('Gutenberg connection timeout', $context);
                throw ExternalApiException::connectionTimeout('Gutenberg', $context);
                
            } catch (RequestException $e) {
                $context = [
                    'search_term' => $searchTerm,
                    'page' => $page,
                    'error' => $e->getMessage()
                ];
                Log::error('Gutenberg request failed', $context);
                throw ExternalApiException::invalidResponse('Gutenberg', $context);
                
            } catch (ExternalApiException $e) {
                // Re-throw our custom exceptions
                throw $e;
                
            } catch (\Exception $e) {
                $context = [
                    'search_term' => $searchTerm,
                    'page' => $page,
                    'error' => $e->getMessage()
                ];
                Log::error('Gutenberg unexpected error', $context);
                throw new ExternalApiException('Unexpected error in Gutenberg service', 'Gutenberg', $context, 500, $e);
            }
        });
    }

    /**
     * Obtener detalles de un libro específico de Gutenberg
     */
    public function getGutenbergBook(int $bookId): array
    {
        $cacheKey = 'gutenberg_book_' . $bookId;
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($bookId) {
            try {
                $response = Http::timeout($this->defaultTimeout)->get("https://gutendex.com/books/{$bookId}");
                
                if (!$response->successful()) {
                    $context = ['book_id' => $bookId, 'status' => $response->status()];
                    
                    if ($response->status() === 404) {
                        throw new ExternalApiException('Book not found', 'Gutenberg', $context, 404);
                    } elseif ($response->status() >= 500) {
                        throw ExternalApiException::serviceUnavailable('Gutenberg', $context);
                    } else {
                        throw ExternalApiException::invalidResponse('Gutenberg', $context);
                    }
                }
                
                return [
                    'success' => true,
                    'book' => $response->json()
                ];
                
            } catch (ConnectionException $e) {
                $context = ['book_id' => $bookId];
                Log::warning('Gutenberg book connection timeout', $context);
                throw ExternalApiException::connectionTimeout('Gutenberg', $context);
                
            } catch (ExternalApiException $e) {
                throw $e;
                
            } catch (\Exception $e) {
                $context = ['book_id' => $bookId, 'error' => $e->getMessage()];
                Log::error('Gutenberg book unexpected error', $context);
                throw new ExternalApiException('Unexpected error fetching book', 'Gutenberg', $context, 500, $e);
            }
        });
    }

    /**
     * Obtener contenido de texto de un libro
     */
    public function getBookContent(string $textUrl): array
    {
        try {
            $response = Http::timeout($this->defaultTimeout)->get($textUrl);
            
            if (!$response->successful()) {
                $context = ['url' => $textUrl, 'status' => $response->status()];
                
                if ($response->status() === 404) {
                    throw new ExternalApiException('Content not found', 'Gutenberg', $context, 404);
                } elseif ($response->status() >= 500) {
                    throw ExternalApiException::serviceUnavailable('Gutenberg', $context);
                } else {
                    throw ExternalApiException::invalidResponse('Gutenberg', $context);
                }
            }
            
            return [
                'success' => true,
                'content' => $response->body()
            ];
            
        } catch (ConnectionException $e) {
            $context = ['url' => $textUrl];
            Log::warning('Book content connection timeout', $context);
            throw ExternalApiException::connectionTimeout('Gutenberg', $context);
            
        } catch (ExternalApiException $e) {
            throw $e;
            
        } catch (\Exception $e) {
            $context = ['url' => $textUrl, 'error' => $e->getMessage()];
            Log::error('Book content unexpected error', $context);
            throw new ExternalApiException('Unexpected error fetching content', 'Gutenberg', $context, 500, $e);
        }
    }    /**

     * Buscar artículos en PMC
     */
    public function searchPMC(string $searchTerm, int $maxResults = 20): array
    {
        $cacheKey = 'pmc_' . md5($searchTerm . '_max_' . $maxResults);
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($searchTerm, $maxResults) {
            try {
                // Búsqueda inicial
                $searchResponse = Http::timeout($this->defaultTimeout)
                    ->get('https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi', [
                        'db' => 'pmc',
                        'term' => $searchTerm,
                        'retmax' => $maxResults,
                        'retmode' => 'json'
                    ]);
                
                if (!$searchResponse->successful()) {
                    return ['success' => false, 'results' => [], 'error' => 'Search failed'];
                }
                
                $searchData = $searchResponse->json();
                $pmcIds = $searchData['esearchresult']['idlist'] ?? [];
                
                if (empty($pmcIds)) {
                    return ['success' => true, 'results' => []];
                }
                
                // Pequeña pausa para respetar límites de NCBI
                usleep(100000); // 0.1 segundos
                
                // Obtener detalles
                $idsString = implode(',', $pmcIds);
                $summaryResponse = Http::timeout($this->defaultTimeout)
                    ->get('https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi', [
                        'db' => 'pmc',
                        'id' => $idsString,
                        'retmode' => 'json'
                    ]);
                
                if (!$summaryResponse->successful()) {
                    return ['success' => false, 'results' => [], 'error' => 'Summary fetch failed'];
                }
                
                $summaries = $summaryResponse->json()['result'] ?? [];
                $results = [];
                
                foreach ($pmcIds as $id) {
                    $results[] = [
                        'id' => $id,
                        'title' => $summaries[$id]['title'] ?? 'Sin título',
                        'authors' => $summaries[$id]['authors'] ?? [],
                        'source' => $summaries[$id]['source'] ?? '',
                        'pubdate' => $summaries[$id]['pubdate'] ?? '',
                    ];
                }
                
                return ['success' => true, 'results' => $results];
                
            } catch (ConnectionException $e) {
                $context = ['search_term' => $searchTerm, 'max_results' => $maxResults];
                Log::warning('PMC connection timeout', $context);
                throw ExternalApiException::connectionTimeout('PMC', $context);
                
            } catch (\Exception $e) {
                $context = [
                    'search_term' => $searchTerm,
                    'max_results' => $maxResults,
                    'error' => $e->getMessage()
                ];
                Log::error('PMC unexpected error', $context);
                throw new ExternalApiException('Unexpected error in PMC service', 'PMC', $context, 500, $e);
            }
        });
    }

    /**
     * Buscar artículos en PubMed
     */
    public function searchPubMed(string $searchTerm, int $maxResults = 20): array
    {
        $cacheKey = 'pubmed_' . md5($searchTerm . '_max_' . $maxResults);
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($searchTerm, $maxResults) {
            try {
                // Búsqueda inicial
                $searchResponse = Http::timeout($this->defaultTimeout)
                    ->get("https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi", [
                        'db' => 'pubmed',
                        'term' => '"' . $searchTerm . '"',
                        'retmax' => $maxResults,
                        'retmode' => 'json'
                    ]);
                
                if (!$searchResponse->successful()) {
                    return ['success' => false, 'results' => [], 'error' => 'Search failed'];
                }
                
                $searchData = $searchResponse->json();
                $pubmedIds = $searchData['esearchresult']['idlist'] ?? [];
                
                if (empty($pubmedIds)) {
                    return ['success' => true, 'results' => []];
                }
                
                // Pequeña pausa para respetar límites de NCBI
                usleep(100000); // 0.1 segundos
                
                // Obtener detalles
                $idsString = implode(',', $pubmedIds);
                $summaryResponse = Http::timeout($this->defaultTimeout)
                    ->get("https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi", [
                        'db' => 'pubmed',
                        'id' => $idsString,
                        'retmode' => 'json'
                    ]);
                
                if (!$summaryResponse->successful()) {
                    return ['success' => false, 'results' => [], 'error' => 'Summary fetch failed'];
                }
                
                $summaries = $summaryResponse->json()['result'] ?? [];
                $results = [];
                
                foreach ($pubmedIds as $id) {
                    $results[] = [
                        'id' => $id,
                        'title' => $summaries[$id]['title'] ?? 'Sin título',
                        'authors' => $summaries[$id]['authors'] ?? [],
                        'source' => $summaries[$id]['source'] ?? '',
                        'pubdate' => $summaries[$id]['pubdate'] ?? '',
                    ];
                }
                
                return ['success' => true, 'results' => $results];
                
            } catch (ConnectionException $e) {
                $context = ['search_term' => $searchTerm, 'max_results' => $maxResults];
                Log::warning('PubMed connection timeout', $context);
                throw ExternalApiException::connectionTimeout('PubMed', $context);
                
            } catch (\Exception $e) {
                $context = [
                    'search_term' => $searchTerm,
                    'max_results' => $maxResults,
                    'error' => $e->getMessage()
                ];
                Log::error('PubMed unexpected error', $context);
                throw new ExternalApiException('Unexpected error in PubMed service', 'PubMed', $context, 500, $e);
            }
        });
    }

    /**
     * Obtener contenido completo de un artículo PubMed
     */
    public function getPubMedArticle(string $articleId): array
    {
        $cacheKey = 'pubmed_article_' . $articleId;
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($articleId) {
            try {
                $response = Http::timeout($this->defaultTimeout)
                    ->get("https://eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi", [
                        'db' => 'pubmed',
                        'id' => $articleId,
                        'retmode' => 'xml'
                    ]);

                if (!$response->successful()) {
                    return ['success' => false, 'error' => 'Article fetch failed'];
                }

                $xml = simplexml_load_string($response->body());
                if (!$xml) {
                    return ['success' => false, 'error' => 'Invalid XML response'];
                }

                $article = $xml->xpath('//PubmedArticle')[0] ?? null;
                if (!$article) {
                    return ['success' => false, 'error' => 'Article not found'];
                }

                // Extraer datos del artículo
                $title = (string)($article->MedlineCitation->Article->ArticleTitle ?? '');
                $abstract = '';
                $authors = [];
                $year = '';
                $doi = '';
                $institution = '';

                // Abstract
                $abstractNodes = $article->MedlineCitation->Article->Abstract->AbstractText ?? [];
                foreach ($abstractNodes as $node) {
                    $abstract .= (string)$node . "\n\n";
                }

                // Autores
                if (isset($article->MedlineCitation->Article->AuthorList->Author)) {
                    foreach ($article->MedlineCitation->Article->AuthorList->Author as $author) {
                        $firstName = (string)($author->ForeName ?? '');
                        $lastName = (string)($author->LastName ?? '');
                        $authors[] = trim("$firstName $lastName");
                        
                        // Institución (solo la primera encontrada)
                        if (empty($institution) && isset($author->AffiliationInfo->Affiliation)) {
                            $institution = (string)$author->AffiliationInfo->Affiliation;
                        }
                    }
                }

                // Año
                $year = (string)($article->MedlineCitation->Article->Journal->JournalIssue->PubDate->Year ?? '');

                // DOI
                if (isset($article->PubmedData->ArticleIdList->ArticleId)) {
                    foreach ($article->PubmedData->ArticleIdList->ArticleId as $idNode) {
                        if ((string)$idNode['IdType'] === 'doi') {
                            $doi = (string)$idNode;
                            break;
                        }
                    }
                }

                return [
                    'success' => true,
                    'article' => [
                        'title' => $title,
                        'abstract' => trim($abstract),
                        'authors' => $authors,
                        'year' => $year,
                        'doi' => $doi,
                        'institution' => $institution,
                    ]
                ];

            } catch (\Exception $e) {
                Log::error('PubMed article fetch error', [
                    'error' => $e->getMessage(),
                    'article_id' => $articleId
                ]);
                
                return ['success' => false, 'error' => $e->getMessage()];
            }
        });
    } 
   /**
     * Obtener contenido completo de un artículo PMC
     */
    public function getPMCArticle(string $articleId): array
    {
        $cacheKey = 'pmc_article_' . $articleId;
        
        return Cache::remember($cacheKey, $this->cacheTimeout, function() use ($articleId) {
            try {
                $response = Http::timeout($this->defaultTimeout)
                    ->get("https://eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi", [
                        'db' => 'pmc',
                        'id' => $articleId,
                        'retmode' => 'xml'
                    ]);

                if (!$response->successful()) {
                    return ['success' => false, 'error' => 'Article fetch failed'];
                }

                $xml = simplexml_load_string($response->body());
                if (!$xml) {
                    return ['success' => false, 'error' => 'Invalid XML response'];
                }

                // Extraer datos del artículo
                $title = (string)($xml->article->front->{'article-meta'}->{'title-group'}->{'article-title'} ?? '');
                $authors = [];
                $year = '';
                $doi = '';
                $abstract = '';
                $fullContent = '';

                // Extraer autores
                $contribGroup = $xml->article->front->{'article-meta'}->{'contrib-group'} ?? null;
                if ($contribGroup && isset($contribGroup->contrib)) {
                    foreach ($contribGroup->contrib as $contrib) {
                        if ((string)$contrib['contrib-type'] === 'author') {
                            $firstName = (string)($contrib->name->{'given-names'} ?? '');
                            $lastName = (string)($contrib->name->surname ?? '');
                            $authors[] = trim("$firstName $lastName");
                        }
                    }
                }

                // Extraer año
                $year = (string)($xml->article->front->{'article-meta'}->{'pub-date'}->year ?? '');

                // Extraer DOI
                if (isset($xml->article->front->{'article-meta'}->{'article-id'})) {
                    foreach ($xml->article->front->{'article-meta'}->{'article-id'} as $articleId) {
                        $idType = (string)($articleId['pub-id-type'] ?? '');
                        if ($idType === 'doi') {
                            $doi = (string)$articleId;
                            break;
                        }
                    }
                }

                // Extraer abstract
                $abstractNode = $xml->article->front->{'article-meta'}->abstract ?? null;
                if ($abstractNode && isset($abstractNode->p)) {
                    foreach ($abstractNode->p as $p) {
                        $abstract .= (string)$p . "\n\n";
                    }
                }

                // Extraer contenido completo del artículo
                $bodyNode = $xml->article->body ?? null;
                if ($bodyNode && isset($bodyNode->sec)) {
                    foreach ($bodyNode->sec as $sec) {
                        // Título de la sección
                        if (isset($sec->title)) {
                            $fullContent .= "\n\n" . (string)$sec->title . "\n\n";
                        }
                        
                        // Párrafos de la sección
                        if (isset($sec->p)) {
                            foreach ($sec->p as $p) {
                                $fullContent .= (string)$p . "\n\n";
                            }
                        }
                    }
                }

                return [
                    'success' => true,
                    'article' => [
                        'title' => $title,
                        'authors' => $authors,
                        'year' => $year,
                        'doi' => $doi,
                        'abstract' => trim($abstract),
                        'content' => trim($fullContent),
                    ]
                ];

            } catch (\Exception $e) {
                Log::error('PMC article fetch error', [
                    'error' => $e->getMessage(),
                    'article_id' => $articleId
                ]);
                
                return ['success' => false, 'error' => $e->getMessage()];
            }
        });
    }

    /**
     * Verificar disponibilidad de APIs externas
     */
    public function checkApiAvailability(): array
    {
        $results = [];
        
        // Verificar Gutenberg
        try {
            $response = Http::timeout(5)->get('https://gutendex.com/books?page=1');
            $results['gutenberg'] = $response->successful();
        } catch (\Exception $e) {
            $results['gutenberg'] = false;
        }
        
        // Verificar NCBI (PubMed/PMC)
        try {
            $response = Http::timeout(5)->get('https://eutils.ncbi.nlm.nih.gov/entrez/eutils/einfo.fcgi');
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
}