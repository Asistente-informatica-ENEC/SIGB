<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\SearchExternalApisJob;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

class TestAsyncSearch extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'search:test-async {term=medicine} {--lang=es} {--sources=gutenberg,pubmed}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Test async search with LibreTranslate integration';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $term = $this->argument('term');
        $lang = $this->option('lang');
        $sources = explode(',', $this->option('sources'));
        
        $searchId = 'test_' . Str::random(10);
        
        $this->info("Starting async search test...");
        $this->line("Search ID: {$searchId}");
        $this->line("Term: {$term}");
        $this->line("Language: {$lang}");
        $this->line("Sources: " . implode(', ', $sources));
        $this->newLine();

        // Dispatch job
        SearchExternalApisJob::dispatch($searchId, $term, $sources, $lang);
        
        $this->info("Job dispatched! Processing...");
        
        // Process the job
        $this->call('queue:work', ['--once' => true]);
        
        // Check results
        $this->newLine();
        $this->info("Checking results...");
        
        $results = Cache::get("search_results_{$searchId}");
        
        if (!$results) {
            $this->error("No results found in cache");
            return 1;
        }
        
        foreach ($sources as $source) {
            if (isset($results[$source])) {
                $sourceResult = $results[$source];
                $this->line("--- {$source} ---");
                $this->line("Success: " . ($sourceResult['success'] ? 'Yes' : 'No'));
                
                if ($sourceResult['success']) {
                    $count = count($sourceResult['results'] ?? []);
                    $this->line("Results: {$count}");
                    
                    if ($count > 0) {
                        $first = $sourceResult['results'][0];
                        $this->line("First result:");
                        $this->line("  Original: " . ($first['titulo_original'] ?? $first['titulo'] ?? 'N/A'));
                        $this->line("  Translated: " . ($first['titulo_traducido'] ?? 'N/A'));
                    }
                } else {
                    $this->line("Error: " . ($sourceResult['error'] ?? 'Unknown'));
                }
                $this->newLine();
            }
        }
        
        $this->info("Test completed!");
        return 0;
    }
}
