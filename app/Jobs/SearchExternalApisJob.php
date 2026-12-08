<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Services\LibrarySearchService;
use App\Events\SearchResultsUpdated;

class SearchExternalApisJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Debe ser menor que retry_after en config/queue.php: si no, la cola
    // vuelve a entregar el job mientras todavía se está ejecutando.
    public $timeout = 120; // 2 minutos timeout
    public $tries = 2; // Reintentar 2 veces si falla

    /**
     * crear una nueva instancia de jobs.
     */
    public function __construct(
        public string $searchId,
        public string $searchTerm,
        public array $sources = ['gutenberg', 'pubmed', 'pmc'],
        public string $targetLanguage = 'es'
    ) {
        // Cola "default": es la que procesan todos los scripts de arranque.
        $this->onQueue('default');
    }

    /**
     * Ejecutar el servicio.
     */
    public function handle(LibrarySearchService $searchService): void
    {
        Log::info('Starting async search', [
            'search_id' => $this->searchId,
            'search_term' => $this->searchTerm,
            'sources' => $this->sources
        ]);

        $totalSources = max(1, count($this->sources));
        $completedSources = 0;
        $results = [];

        // Estado de cada fuente para la pantalla de progreso:
        // pending, searching, done o error.
        $states = array_fill_keys($this->sources, 'pending');
        $previous = '';

        foreach ($this->sources as $source) {
            $states[$source] = 'searching';
            $this->updateProgress(
                ($completedSources / $totalSources) * 100,
                $completedSources === 0 ? 'Iniciando búsqueda...' : "Completado: {$previous}",
                'running',
                $states
            );

            try {
                $sourceResults = $searchService->search($source, $this->searchTerm);

                if ($sourceResults['success']) {
                    $sourceResults['results'] = $searchService->translateTitles(
                        $sourceResults['results'],
                        $source,
                        $this->targetLanguage
                    );
                }
            } catch (\Throwable $e) {
                // El servicio ya convierte los fallos externos en success = false;
                // aquí solo llegan errores inesperados.
                Log::error("Unexpected error searching in {$source}", [
                    'search_id' => $this->searchId,
                    'error' => $e->getMessage(),
                ]);

                $sourceResults = [
                    'success' => false,
                    'error' => 'Error inesperado',
                    'results' => [],
                    'source' => $source,
                ];
            }

            Log::info("Search completed in {$source}", [
                'search_id' => $this->searchId,
                'success' => $sourceResults['success'],
                'results_count' => count($sourceResults['results'])
            ]);

            $results[$source] = $sourceResults;
            $states[$source] = $sourceResults['success'] ? 'done' : 'error';
            $previous = $source;
            $completedSources++;

            // Los resultados parciales quedan disponibles en cuanto termina cada fuente.
            Cache::put("search_results_{$this->searchId}", $results, 3600); // 1 hora

            $this->broadcastUpdate($source, $sourceResults);
        }

        if ($searchService->translationFailed()) {
            $results['aviso'] = 'El servicio de traducción no está disponible: algunos títulos aparecen sin traducir.';
            Cache::put("search_results_{$this->searchId}", $results, 3600);
        }

        // El 100 % se reserva para el final, cuando ya están todos los resultados.
        $this->updateProgress(100, 'Búsqueda completada', 'completed', $states);
        $this->broadcastUpdate('completed', $results);

        Log::info('Async search completed', [
            'search_id' => $this->searchId,
            'total_sources' => $totalSources,
            'completed_sources' => $completedSources
        ]);
    }

    /**
     * Actualizar progreso de la búsqueda
     */
    private function updateProgress(float $percentage, string $message, string $status = 'running', array $sources = []): void
    {
        $progress = [
            'percentage' => round($percentage, 2),
            'message' => $message,
            'status' => $status,
            'sources' => $sources,
            'timestamp' => now()->toISOString()
        ];

        Cache::put("search_progress_{$this->searchId}", $progress, 3600);

        $this->broadcastUpdate('progress', $progress);
    }

    /**
     * Emite el evento solo si hay un servidor de WebSockets configurado.
     * Con el driver "log" o "null" cada evento solo añadiría un job a la
     * cola y volcaría todos los resultados en el log.
     */
    private function broadcastUpdate(string $source, array $data): void
    {
        if (in_array(config('broadcasting.default'), ['log', 'null', null], true)) {
            return;
        }

        try {
            broadcast(new SearchResultsUpdated($this->searchId, $source, $data));
        } catch (\Throwable $e) {
            Log::warning('Search broadcast failed', [
                'search_id' => $this->searchId,
                'error' => $e->getMessage(),
            ]);
        }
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
        ]);

        // El progreso pasa a "failed" para que la página deje de consultar.
        $this->updateProgress(100, 'La búsqueda falló inesperadamente. Intenta nuevamente.', 'failed');
        $this->broadcastUpdate('failed', ['success' => false, 'error' => 'La búsqueda falló inesperadamente']);
    }
}
