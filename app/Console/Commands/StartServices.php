<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\TranslationService;

class StartServices extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'biblioteca:start {--check-only : Solo verificar servicios sin iniciar worker}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Start all required services for the virtual library';

    /**
     * Execute the console command.
     */
    public function handle(TranslationService $translationService)
    {
        $this->info('🚀 Iniciando servicios de la Biblioteca Virtual...');
        $this->newLine();

        // Verificar LibreTranslate
        $this->info('📡 Verificando LibreTranslate...');
        $translationTest = $translationService->testConnection();
        
        if ($translationTest['success']) {
            $this->info('✅ LibreTranslate funcionando correctamente');
            $this->line('   URL: ' . $translationTest['url']);
            $this->line('   Idiomas disponibles: ' . count($translationTest['available_languages'] ?? []));
        } else {
            $this->error('❌ LibreTranslate no disponible: ' . $translationTest['error']);
            $this->warn('   Ejecuta: docker run -ti --rm -p 5001:5000 libretranslate/libretranslate');
        }

        // Verificar base de datos
        $this->newLine();
        $this->info('🗄️  Verificando base de datos...');
        try {
            \DB::connection()->getPdo();
            $this->info('✅ Base de datos conectada');
        } catch (\Exception $e) {
            $this->error('❌ Error de base de datos: ' . $e->getMessage());
        }

        // Verificar jobs pendientes
        $this->newLine();
        $this->info('⚙️  Verificando cola de jobs...');
        $jobsCount = \DB::table('jobs')->count();
        if ($jobsCount > 0) {
            $this->warn("⚠️  Hay {$jobsCount} jobs pendientes en la cola");
            if ($this->confirm('¿Limpiar jobs pendientes?')) {
                $this->call('queue:clear');
                $this->info('✅ Jobs pendientes limpiados');
            }
        } else {
            $this->info('✅ No hay jobs pendientes');
        }

        if ($this->option('check-only')) {
            $this->newLine();
            $this->info('🔍 Verificación completada (solo verificación)');
            return 0;
        }

        // Limpiar caché
        $this->newLine();
        $this->info('🧹 Limpiando caché...');
        $this->call('cache:clear', [], $this->getOutput());
        $this->call('config:clear', [], $this->getOutput());

        // Iniciar worker
        $this->newLine();
        $this->info('⚙️  El worker de colas debe ejecutarse por separado:');
        $this->line('   php artisan queue:work --timeout=120');
        $this->newLine();
        
        if ($this->confirm('¿Iniciar worker de colas ahora?')) {
            $this->info('🔄 Iniciando worker de colas...');
            $this->line('   Presiona Ctrl+C para detener');
            $this->newLine();
            
            // Ejecutar worker
            $this->call('queue:work', [
                '--timeout' => 120,
                '--sleep' => 3,
                '--tries' => 3
            ]);
        }

        $this->newLine();
        $this->info('🎉 Configuración completada!');
        
        return 0;
    }
}
