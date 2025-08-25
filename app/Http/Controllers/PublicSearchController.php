<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\TranslationService;
use App\Services\ExternalApiService;
use App\Exceptions\ExternalApiException;
use App\Exceptions\TranslationServiceException;
use App\Jobs\SearchExternalApisJob;

class PublicSearchController extends Controller
{
    protected $translationService;
    protected $apiService;

    public function __construct(TranslationService $translationService, ExternalApiService $apiService)
    {
        $this->translationService = $translationService;
        $this->apiService = $apiService;
    }

    public function buscar()
    {
        return view('search.search');
    }

    /**
     * Iniciar búsqueda asíncrona
     */
    public function buscarAsync(Request $request)
    {
        $request->validate([
            'q' => 'required|string|min:2|max:500',
            'sources' => 'sometimes|array',
            'sources.*' => 'in:gutenberg,pubmed,pmc',
            'lang' => 'sometimes|string|in:es,en,fr,de'
        ]);

        $searchId = Str::uuid()->toString();
        $searchTerm = $request->input('q');
        $sources = $request->input('sources', ['gutenberg', 'pubmed', 'pmc']);
        $targetLanguage = $request->input('lang', 'es');

        // Dispatch job asíncrono
        SearchExternalApisJob::dispatch($searchId, $searchTerm, $sources, $targetLanguage);

        return response()->json([
            'search_id' => $searchId,
            'message' => 'Búsqueda iniciada',
            'sources' => $sources
        ]);
    }

    /**
     * Obtener progreso de búsqueda asíncrona
     */
    public function getSearchProgress(string $searchId)
    {
        $progress = Cache::get("search_progress_{$searchId}");
        
        if (!$progress) {
            return response()->json([
                'error' => 'Búsqueda no encontrada o expirada'
            ], 404);
        }

        return response()->json($progress);
    }

    /**
     * Obtener resultados de búsqueda asíncrona
     */
    public function getSearchResults(string $searchId)
    {
        $results = Cache::get("search_results_{$searchId}");
        
        Log::info('Getting search results', [
            'search_id' => $searchId,
            'results_found' => $results !== null,
            'results_summary' => $results ? array_map(function($result) {
                return [
                    'success' => $result['success'] ?? false,
                    'count' => count($result['results'] ?? [])
                ];
            }, $results) : null
        ]);
        
        if (!$results) {
            return response()->json([
                'error' => 'Resultados no encontrados o expirados'
            ], 404);
        }

        return response()->json($results);
    }

    /**
     * Vista para búsquedas asíncronas
     */
    public function buscarAsyncView()
    {
        return view('search.async-search');
    }

    /**
     * Método de prueba para verificar APIs
     */
    public function testApis()
    {
        $results = [];
        
        try {
            // Test Gutenberg
            $gutenbergResult = $this->apiService->searchGutenberg('shakespeare', 1);
            $results['gutenberg'] = [
                'success' => $gutenbergResult['success'] ?? false,
                'count' => count($gutenbergResult['results'] ?? []),
                'sample' => array_slice($gutenbergResult['results'] ?? [], 0, 2)
            ];
        } catch (\Exception $e) {
            $results['gutenberg'] = ['error' => $e->getMessage()];
        }

        try {
            // Test PubMed
            $pubmedResult = $this->apiService->searchPubMed('cancer', 5);
            $results['pubmed'] = [
                'success' => $pubmedResult['success'] ?? false,
                'count' => count($pubmedResult['results'] ?? []),
                'sample' => array_slice($pubmedResult['results'] ?? [], 0, 2)
            ];
        } catch (\Exception $e) {
            $results['pubmed'] = ['error' => $e->getMessage()];
        }

        try {
            // Test PMC
            $pmcResult = $this->apiService->searchPMC('medicine', 5);
            $results['pmc'] = [
                'success' => $pmcResult['success'] ?? false,
                'count' => count($pmcResult['results'] ?? []),
                'sample' => array_slice($pmcResult['results'] ?? [], 0, 2)
            ];
        } catch (\Exception $e) {
            $results['pmc'] = ['error' => $e->getMessage()];
        }

        return response()->json($results);
    }

    /**
     * Método de prueba para búsqueda asíncrona (sin CSRF para testing)
     */
    public function testAsyncSearch(Request $request)
    {
        $searchId = Str::uuid()->toString();
        $searchTerm = $request->get('q', 'shakespeare');
        $sources = $request->get('sources', ['gutenberg']);
        
        Log::info('Test async search initiated', [
            'search_id' => $searchId,
            'search_term' => $searchTerm,
            'sources' => $sources
        ]);

        // Dispatch job asíncrono
        SearchExternalApisJob::dispatch($searchId, $searchTerm, $sources, 'es');

        return response()->json([
            'search_id' => $searchId,
            'message' => 'Búsqueda de prueba iniciada',
            'sources' => $sources,
            'check_progress' => "/search/progress/{$searchId}",
            'check_results' => "/search/results/{$searchId}"
        ]);
    }

    public function resultados(Request $request)
    {
        $query = $request->input('q');
        $lang = $request->input('lang', 'es');

        // Traducir a múltiples idiomas usando el servicio
        $idiomas = ['en', 'de', 'fr'];
        $traducciones = $this->translationService->translateToMultipleLanguages($query, $idiomas);

        // Log de depuración: mostrar términos originales y traducidos
        \Log::info('Términos de búsqueda para Gutendex', [
            'original' => $query,
            'traducciones' => $traducciones
        ]);

        // Construir array de términos para buscar en Gutendex (original + traducciones)
        $terminos = array_filter(array_merge([$query], $traducciones));
        $terminoBusqueda = implode(' OR ', $terminos);

        // Log de depuración: mostrar consulta final enviada a Gutendex
        \Log::info('Consulta enviada a Gutendex', [
            'url' => 'https://gutendex.com/books',
            'params' => ['search' => $terminoBusqueda]
        ]);





        // Inicializar $gutenberg con colección vacía
        $gutenberg = collect([]);
        
        // Búsqueda en Gutenberg usando el servicio
        try {
            $gutenbergResponse = $this->apiService->searchGutenberg($terminoBusqueda, 1);
            $gutenbergResults = $gutenbergResponse['results'] ?? [];
        } catch (ExternalApiException $e) {
            Log::warning('Gutenberg search failed', [
                'service' => $e->getService(),
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
            $gutenbergResults = [];
        }
        
        // Búsqueda en PMC usando el servicio
        $pmcResults = [];
        try {
            $pmcResponse = $this->apiService->searchPMC($query, 20);
            if ($pmcResponse['success']) {
                foreach ($pmcResponse['results'] as $article) {
                    try {
                        $titulo_traducido = $this->translationService->translate($article['title'], 'es');
                    } catch (TranslationServiceException $e) {
                        Log::info('PMC title translation failed', ['title' => $article['title']]);
                        $titulo_traducido = $article['title'] . ' (sin traducir)';
                    }
                    
                    $pmcResults[] = [
                        'id' => $article['id'],
                        'titulo' => $article['title'],
                        'titulo_traducido' => $titulo_traducido,
                    ];
                }
            }
        } catch (ExternalApiException $e) {
            Log::warning('PMC search failed', [
                'service' => $e->getService(),
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
        }
        
        // Búsqueda en PubMed usando el servicio
        $pubmedResults = [];
        try {
            $traducidoIngles = $this->translationService->translate($query, 'en');
            $pubmedResponse = $this->apiService->searchPubMed($traducidoIngles, 20);
            
            if ($pubmedResponse['success']) {
                foreach ($pubmedResponse['results'] as $article) {
                    try {
                        $titulo_traducido = $this->translationService->translate($article['title'], 'es');
                    } catch (TranslationServiceException $e) {
                        Log::info('PubMed title translation failed', ['title' => $article['title']]);
                        $titulo_traducido = $article['title'] . ' (sin traducir)';
                    }
                    
                    $pubmedResults[] = [
                        'id' => $article['id'],
                        'titulo' => $article['title'],
                        'titulo_traducido' => $titulo_traducido
                    ];
                }
            }
        } catch (TranslationServiceException $e) {
            Log::warning('Query translation to English failed', ['query' => $query]);
            // Usar query original si falla la traducción
            try {
                $pubmedResponse = $this->apiService->searchPubMed($query, 20);
                if ($pubmedResponse['success']) {
                    foreach ($pubmedResponse['results'] as $article) {
                        $pubmedResults[] = [
                            'id' => $article['id'],
                            'titulo' => $article['title'],
                            'titulo_traducido' => $article['title'] . ' (sin traducir)'
                        ];
                    }
                }
            } catch (ExternalApiException $e) {
                Log::warning('PubMed search failed', [
                    'service' => $e->getService(),
                    'error' => $e->getMessage(),
                    'context' => $e->getContext()
                ]);
            }
        } catch (ExternalApiException $e) {
            Log::warning('PubMed search failed', [
                'service' => $e->getService(),
                'error' => $e->getMessage(),
                'context' => $e->getContext()
            ]);
        }
        
        // Procesar y formatear resultados de Gutenberg
        $gutenberg = collect($gutenbergResults)
            ->unique('id')
            ->take(20)
            ->values()
            ->map(function($libro) {
                $formats = $libro['formats'] ?? [];
                $url_texto = $formats['text/plain; charset=utf-8']
                    ?? $formats['text/plain; charset=us-ascii']
                    ?? null;
                return [
                    'id' => $libro['id'],
                    'titulo_original' => $libro['title'] ?? 'Sin título',
                    'titulo_traducido' => null,
                    'autores' => array_column($libro['authors'], 'name'),
                    'idioma' => $libro['languages'][0] ?? '',
                    'url_texto' => $url_texto,
                ];
            });
        
        // PAGINACIÓN manual para Gutenberg
        $page = $request->input('page', 1);
        $perPage = 10;
        
        // Crear query parameters específicos para Gutenberg
        $gutenbergQueryParams = $request->query();
        unset($gutenbergQueryParams['pmc_page']); // Remover la página de PMC
        unset($gutenbergQueryParams['pubmed_page']); // Remover la página de PubMed
        
        $paginated = new LengthAwarePaginator(
            $gutenberg->forPage($page, $perPage),
            $gutenberg->count(),
            $perPage,
            $page,
            [
                'path' => url()->current(), 
                'query' => $gutenbergQueryParams,
                'pageName' => 'page'
            ]
        );

        // Traducir SOLO los títulos de la página actual
        $items = $paginated->items();
        foreach ($items as &$libro) {
            if (!$libro['titulo_traducido']) {
                try {
                    $libro['titulo_traducido'] = $this->translationService->translate($libro['titulo_original'], 'es');
                } catch (TranslationServiceException $e) {
                    Log::info('Gutenberg title translation failed', ['title' => $libro['titulo_original']]);
                    $libro['titulo_traducido'] = $libro['titulo_original'] . ' (sin traducir)';
                }
            }
        }
        unset($libro);
        $paginated->setCollection(collect($items));

        // Paginación para PMC
        $pmcCollection = collect($pmcResults);
        $pmcPage = $request->input('pmc_page', 1);
        $pmcPerPage = 10;
        
        // Crear query parameters específicos para PMC
        $pmcQueryParams = $request->query();
        unset($pmcQueryParams['page']); // Remover la página principal
        unset($pmcQueryParams['pubmed_page']); // Remover la página de PubMed
        
        $pmcPaginated = new LengthAwarePaginator(
            $pmcCollection->forPage($pmcPage, $pmcPerPage),
            $pmcCollection->count(),
            $pmcPerPage,
            $pmcPage,
            [
                'path' => url()->current(), 
                'query' => $pmcQueryParams,
                'pageName' => 'pmc_page'
            ]
        );



        // Paginación para PubMed
        $pubmedCollection = collect($pubmedResults);
        $pubmedPage = $request->input('pubmed_page', 1);
        $pubmedPerPage = 10;
        
        // Crear query parameters específicos para PubMed
        $pubmedQueryParams = $request->query();
        unset($pubmedQueryParams['page']); // Remover la página principal
        unset($pubmedQueryParams['pmc_page']); // Remover la página de PMC
        
        $pubmedPaginated = new LengthAwarePaginator(
            $pubmedCollection->forPage($pubmedPage, $pubmedPerPage),
            $pubmedCollection->count(),
            $pubmedPerPage,
            $pubmedPage,
            [
                'path' => url()->current(), 
                'query' => $pubmedQueryParams,
                'pageName' => 'pubmed_page'
            ]
        );

        return view('search.results', [
            'query' => $query,
            'gutenberg' => $paginated,
            'pubmedResults' => $pubmedPaginated,
            'pmcResults' => $pmcPaginated,
        ]);
    }





    public function ver(Request $request, $fuente, $id)
    {
        $contenido = '';

        if ($fuente === 'gutenberg') {
            // Obtener metadatos del libro usando el servicio
            $bookResponse = $this->apiService->getGutenbergBook($id);
            
            if (!$bookResponse['success']) {
                abort(404, 'Libro no encontrado');
            }
            
            $bookData = $bookResponse['book'];
            $titulo = $bookData['title'] ?? '';
            $titulo_traducido = $this->translationService->translate($titulo, 'es');
            $autores = array_column($bookData['authors'] ?? [], 'name');
            $year = $bookData['authors'][0]['birth_year'] ?? '';
            $temas = $bookData['subjects'] ?? [];
            $idioma = $bookData['languages'][0] ?? '';
            $descargas = $bookData['download_count'] ?? 0;
            
            // Obtener el contenido del texto
            $contenido = '';
            $url_texto = $request->query('url_texto');
            if ($url_texto) {
                $url_texto = urldecode($url_texto);
                $contentResponse = $this->apiService->getBookContent($url_texto);
                if ($contentResponse['success']) {
                    $contenido = $contentResponse['content'];
                }
            }
            
            return view('search.view', compact('contenido', 'titulo', 'titulo_traducido', 'autores', 'year', 'temas', 'idioma', 'descargas'));
        }

        if ($fuente === 'pubmed') {
            // Obtener el artículo usando el servicio
            $articleResponse = $this->apiService->getPubMedArticle($id);
            
            if (!$articleResponse['success']) {
                abort(404, 'Artículo no encontrado');
            }
            
            $articleData = $articleResponse['article'];
            $titulo = $articleData['title'];
            $titulo_traducido = $this->translationService->translate($titulo, 'es');
            $autores = $articleData['authors'];
            $year = $articleData['year'];
            $doi = $articleData['doi'];
            $institucion = $articleData['institution'];
            $contenido = $articleData['abstract'] ?: 'No hay resumen disponible para este artículo.';
            
            return view('search.view', compact('contenido', 'titulo', 'titulo_traducido', 'autores', 'year', 'doi', 'institucion'));
        }

        if ($fuente === 'pmc') {
            // Obtener el artículo usando el servicio
            $articleResponse = $this->apiService->getPMCArticle($id);
            
            if (!$articleResponse['success']) {
                abort(404, 'Artículo no encontrado');
            }
            
            $articleData = $articleResponse['article'];
            $titulo = $articleData['title'];
            $titulo_traducido = $this->translationService->translate($titulo, 'es');
            $autores = $articleData['authors'];
            $year = $articleData['year'];
            $doi = $articleData['doi'];
            
            // Combinar abstract y contenido completo
            $contenido = $articleData['abstract'] . "\n\n" . $articleData['content'];
            if (empty(trim($contenido))) {
                $contenido = 'No se pudo obtener el contenido completo del artículo.';
            }
            
            return view('search.view', compact('contenido', 'titulo', 'titulo_traducido', 'autores', 'year', 'doi'));
        }

        return view('search.view', compact('contenido'));
    }

    protected function traducirTextoLargoConProgreso($texto, $target = 'es')
    {
        return $this->translationService->translateLongText($texto, $target);
    }


    public function traducirAjax(Request $request)
    {
        $texto = $request->input('texto');
        $inicio = $request->input('inicio', 0);
        $longitud = $request->input('fin', 2000) - $inicio;
        
        // Validaciones básicas
        if (empty($texto)) {
            return response()->json(['error' => 'No se proporcionó texto para traducir'], 400);
        }

        if ($inicio < 0 || $longitud <= 0) {
            return response()->json(['error' => 'Parámetros de rango inválidos'], 400);
        }

        if (strlen($texto) > 50000) {
            return response()->json(['error' => 'Texto demasiado largo para traducir'], 413);
        }

        try {
            $result = $this->translationService->translateFragment($texto, $inicio, $longitud, 'es');
            
            if (isset($result['error'])) {
                return response()->json(['error' => $result['error']], 500);
            }
            
            return response()->json([
                'traducido' => $result['translated'],
                'inicio' => $result['start'],
                'fin' => $result['start'] + $result['length'],
                'progreso' => $result['progress']
            ]);
            
        } catch (TranslationServiceException $e) {
            Log::warning('AJAX translation failed', [
                'error' => $e->getMessage(),
                'source_language' => $e->getSourceLanguage(),
                'target_language' => $e->getTargetLanguage(),
                'text_length' => $e->getTextLength()
            ]);
            
            $errorMessage = match($e->getCode()) {
                503 => 'Servicio de traducción no disponible temporalmente',
                408 => 'Tiempo de espera agotado para la traducción',
                413 => 'Texto demasiado largo para traducir',
                400 => 'Idioma no soportado',
                default => 'Error en el servicio de traducción'
            };
            
            return response()->json(['error' => $errorMessage], $e->getCode() ?: 500);
            
        } catch (\Exception $e) {
            Log::error('AJAX translation unexpected error', [
                'error' => $e->getMessage(),
                'text_length' => strlen($texto),
                'inicio' => $inicio,
                'longitud' => $longitud
            ]);
            
            return response()->json(['error' => 'Error inesperado en la traducción'], 500);
        }
    }

    // Helper centralizado para llamadas seguras a APIs externas
    protected function safeApiCall(callable $callback, $default = [])
    {
        try {
            return $callback();
        } catch (\Exception $e) {
            \Log::error('Error en consulta externa: ' . $e->getMessage());
            return $default;
        }
    }
}