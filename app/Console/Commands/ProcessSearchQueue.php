<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ProcessSearchQueue extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'search:process-queue {--timeout=60}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process the search queue for async searches';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $timeout = $this->option('timeout');
        
        $this->info('Starting search queue worker...');
        $this->info("Timeout: {$timeout} seconds");
        
        // Ejecutar el worker de colas específicamente para búsquedas
        $this->call('queue:work', [
            '--queue' => 'searches',
            '--timeout' => $timeout,
            '--tries' => 2,
            '--delay' => 3,
            '--verbose' => true
        ]);
    }
}
