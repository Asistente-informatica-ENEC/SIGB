<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Services\ExternalApiService;
use App\Services\TranslationService;
use App\Exceptions\ExternalApiException;
use App\Exceptions\TranslationServiceException;
use App\Events\SearchResultsUpdated;

class SearchExternalApisJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120; // 2 minutos timeout
    public $tries = 2; // Reintentar 2 veces si falla

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $searchId,
        public string $searchTerm,
        public array $sources = ['gutenberg', 'pubmed', 'pmc'],
        public string $targetLanguage = 'es'
    ) {
        // Usar cola default para simplificar el procesamiento
        $this->onQueue('default');
    }

    /**
     * Execute the job.
     */
    public function handle(ExternalApiService $apiService, TranslationService $translationService): void
    {
        Log::info('Starting async search', [
            'search_id' => $this->searchId,
            'search_term' => $this->searchTerm,
            'sources' => $this->sources
        ]);

        // Inicializar progreso
        $this->updateProgress(0, 'Iniciando búsqueda...');

        $totalSources = count($this->sources);
        $completedSources = 0;
        $results = [];

        foreach ($this->sources as $source) {
            try {
                Log::info("Searching in {$source}", ['search_id' => $this->searchId]);
                
                $sourceResults = $this->searchInSource($source, $apiService, $translationService);
                
                Log::info("Search completed in {$source}", [
                    'search_id' => $this->searchId,
                    'success' => $sourceResults['success'] ?? false,
                    'results_count' => count($sourceResults['results'] ?? [])
                ]);
                
                $results[$source] = $sourceResults;
                
                $completedSources++;
                $progress = ($completedSources / $totalSources) * 100;
                $this->updateProgress($progress, "Completado: {$source}");
                
                // Broadcast resultados parciales en tiempo real
                broadcast(new SearchResultsUpdated($this->searchId, $source, $sourceResults));
                
            } catch (ExternalApiException $e) {
                Log::warning("Search failed in {$source}", [
                    'search_id' => $this->searchId,
                    'service' => $e->getService(),
                    'error' => $e->getMessage()
                ]);
                
                $results[$source] = ['success' => false, 'error' => $e->getMessage(), 'results' => []];
                $completedSources++;
                
                // Broadcast error para esta fuente
                broadcast(new SearchResultsUpdated($this->searchId, $source, $results[$source]));
                
            } catch (\Exception $e) {
                Log::error("Unexpected error searching in {$source}", [
                    'search_id' => $this->searchId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                
                $results[$source] = ['success' => false, 'error' => 'Error inesperado', 'results' => []];
                $completedSources++;
                
                broadcast(new SearchResultsUpdated($this->searchId, $source, $results[$source]));
            }
        }

        // Guardar resultados finales en caché
        Cache::put("search_results_{$this->searchId}", $results, 3600); // 1 hora
        
        Log::info('Final results saved to cache', [
            'search_id' => $this->searchId,
            'results_summary' => array_map(function($result) {
                return [
                    'success' => $result['success'] ?? false,
                    'count' => count($result['results'] ?? [])
                ];
            }, $results)
        ]);
        
        $this->updateProgress(100, 'Búsqueda completada');
        
        // Broadcast finalización
        broadcast(new SearchResultsUpdated($this->searchId, 'completed', $results));
        
        Log::info('Async search completed', [
            'search_id' => $this->searchId,
            'total_sources' => $totalSources,
            'completed_sources' => $completedSources
        ]);
    }

    /**
     * Buscar en una fuente específica
     */
    private function searchInSource(string $source, ExternalApiService $apiService, TranslationService $translationService): array
    {
        switch ($source) {
            case 'gutenberg':
                return $this->searchGutenberg($apiService, $translationService);
                
            case 'pubmed':
                return $this->searchPubMed($apiService, $translationService);
                
            case 'pmc':
                return $this->searchPMC($apiService, $translationService);
                
            default:
                throw new \InvalidArgumentException("Unknown source: {$source}");
        }
    }

    /**
     * Buscar en Gutenberg
     */
    private function searchGutenberg(ExternalApiService $apiService, TranslationService $translationService): array
    {
        Log::info('Starting Gutenberg search', [
            'search_id' => $this->searchId,
            'search_term' => $this->searchTerm
        ]);

        // Traducir a múltiples idiomas para mejor cobertura
        $translations = [];
        try {
            $languages = ['en', 'de', 'fr'];
            foreach ($languages as $lang) {
                $translation = $translationService->translate($this->searchTerm, $lang);
                if ($translation !== $this->searchTerm) {
                    $translations[] = $translation;
                }
            }
        } catch (TranslationServiceException $e) {
            Log::info('Translation failed for Gutenberg search, using original term', [
                'search_id' => $this->searchId,
                'error' => $e->getMessage()
            ]);
        }

        // Construir término de búsqueda
        $searchTerms = array_unique(array_merge([$this->searchTerm], $translations));
        $combinedTerm = implode(' OR ', $searchTerms);

        Log::info('Gutenberg search terms', [
            'search_id' => $this->searchId,
            'original' => $this->searchTerm,
            'translations' => $translations,
            'combined' => $combinedTerm
        ]);

        try {
            $response = $apiService->searchGutenberg($combinedTerm, 1);
            
            Log::info('Gutenberg API response', [
                'search_id' => $this->searchId,
                'success' => $response['success'] ?? false,
                'results_count' => count($response['results'] ?? []),
                'total_count' => $response['count'] ?? 0
            ]);
            
            // Procesar resultados
            $processedResults = collect($response['results'] ?? [])
                ->unique('id')
                ->take(20)
                ->map(function($book) use ($translationService) {
                    $formats = $book['formats'] ?? [];
                    $textUrl = $formats['text/plain; charset=utf-8'] 
                        ?? $formats['text/plain; charset=us-ascii'] 
                        ?? null;

                    $titleTranslated = $book['title'] ?? 'Sin título';
                    try {
                        if ($this->targetLanguage !== 'en') {
                            $titleTranslated = $translationService->translate($book['title'] ?? '', $this->targetLanguage);
                        }
                    } catch (TranslationServiceException $e) {
                        Log::debug('Title translation failed', [
                            'search_id' => $this->searchId,
                            'title' => $book['title'] ?? ''
                        ]);
                    }

                    return [
                        'id' => $book['id'],
                        'titulo_original' => $book['title'] ?? 'Sin título',
                        'titulo_traducido' => $titleTranslated,
                        'autores' => array_column($book['authors'] ?? [], 'name'),
                        'idioma' => $book['languages'][0] ?? '',
                        'url_texto' => $textUrl,
                        'temas' => $book['subjects'] ?? [],
                        'descargas' => $book['download_count'] ?? 0
                    ];
                })
                ->values()
                ->toArray();

            Log::info('Gutenberg results processed', [
                'search_id' => $this->searchId,
                'processed_count' => count($processedResults)
            ]);

            return [
                'success' => true,
                'results' => $processedResults,
                'count' => $response['count'] ?? 0,
                'source' => 'gutenberg'
            ];
            
        } catch (ExternalApiException $e) {
            Log::warning('Gutenberg search failed with ExternalApiException', [
                'search_id' => $this->searchId,
                'error' => $e->getMessage(),
                'service' => $e->getService()
            ]);
            
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'results' => [],
                'source' => 'gutenberg'
            ];
        }
    }

    /**
     * Buscar en PubMed
     */
    private function searchPubMed(ExternalApiService $apiService, TranslationService $translationService): array
    {
        // Traducir término a inglés para mejor búsqueda en PubMed
        $englishTerm = $this->searchTerm;
        try {
            $englishTerm = $translationService->translate($this->searchTerm, 'en');
        } catch (TranslationServiceException $e) {
            Log::info('Translation to English failed for PubMed, using original term');
        }

        $response = $apiService->searchPubMed($englishTerm, 20);
        
        if (!$response['success']) {
            return $response;
        }

        // Procesar y traducir títulos
        $processedResults = [];
        foreach ($response['results'] as $article) {
            $titleTranslated = $article['title'];
            try {
                $titleTranslated = $translationService->translate($article['title'], $this->targetLanguage);
            } catch (TranslationServiceException $e) {
                Log::debug('PubMed title translation failed', ['title' => $article['title']]);
            }

            $processedResults[] = [
                'id' => $article['id'],
                'titulo' => $article['title'],
                'titulo_traducido' => $titleTranslated,
                'autores' => $article['authors'] ?? [],
                'fuente' => $article['source'] ?? '',
                'fecha_pub' => $article['pubdate'] ?? '',
                'source' => 'pubmed'
            ];
        }

        return [
            'success' => true,
            'results' => $processedResults,
            'source' => 'pubmed'
        ];
    }

    /**
     * Buscar en PMC
     */
    private function searchPMC(ExternalApiService $apiService, TranslationService $translationService): array
    {
        $response = $apiService->searchPMC($this->searchTerm, 20);
        
        if (!$response['success']) {
            return $response;
        }

        // Procesar y traducir títulos
        $processedResults = [];
        foreach ($response['results'] as $article) {
            $titleTranslated = $article['title'];
            try {
                $titleTranslated = $translationService->translate($article['title'], $this->targetLanguage);
            } catch (TranslationServiceException $e) {
                Log::debug('PMC title translation failed', ['title' => $article['title']]);
            }

            $processedResults[] = [
                'id' => $article['id'],
                'titulo' => $article['title'],
                'titulo_traducido' => $titleTranslated,
                'autores' => $article['authors'] ?? [],
                'fuente' => $article['source'] ?? '',
                'fecha_pub' => $article['pubdate'] ?? '',
                'source' => 'pmc'
            ];
        }

        return [
            'success' => true,
            'results' => $processedResults,
            'source' => 'pmc'
        ];
    }

    /**
     * Actualizar progreso de la búsqueda
     */
    private function updateProgress(float $percentage, string $message): void
    {
        $progress = [
            'percentage' => round($percentage, 2),
            'message' => $message,
            'timestamp' => now()->toISOString()
        ];

        Cache::put("search_progress_{$this->searchId}", $progress, 3600);
        
        // Broadcast progreso
        broadcast(new SearchResultsUpdated($this->searchId, 'progress', $progress));
    }

    /**
     * Handle job failure
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('Async search job failed', [
            'search_id' => $this->searchId,
            'search_term' => $this->searchTerm,
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString()
        ]);

        // Notificar fallo
        $errorData = [
            'success' => false,
            'error' => 'La búsqueda falló inesperadamente',
            'timestamp' => now()->toISOString()
        ];

        Cache::put("search_results_{$this->searchId}", $errorData, 3600);
        broadcast(new SearchResultsUpdated($this->searchId, 'failed', $errorData));
    }
}
