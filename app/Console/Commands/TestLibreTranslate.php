<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\TranslationService;

class TestLibreTranslate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'libretranslate:test {--text=hello} {--target=es}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Test LibreTranslate service connection and functionality';

    /**
     * Execute the console command.
     */
    public function handle(TranslationService $translationService)
    {
        $this->info('Testing LibreTranslate service...');
        $this->newLine();

        // Mostrar configuración
        $this->info('Configuration:');
        $this->line('URL: ' . config('services.libretranslate.url'));
        $this->line('Timeout: ' . config('services.libretranslate.timeout') . 's');
        $this->line('API Key: ' . (config('services.libretranslate.api_key') ? 'Configured' : 'Not configured'));
        $this->newLine();

        // Probar conexión
        $this->info('Testing connection...');
        $result = $translationService->testConnection();

        if ($result['success']) {
            $this->info('✅ Connection successful!');
            $this->line('Available languages: ' . implode(', ', $result['available_languages']));
            $this->line('Test translation: ' . $result['test_translation']);
        } else {
            $this->error('❌ Connection failed: ' . $result['error']);
            $this->line('URL tested: ' . $result['url']);
            
            $this->newLine();
            $this->warn('Troubleshooting tips:');
            $this->line('1. Make sure LibreTranslate is running on the configured URL');
            $this->line('2. Check if the port is correct (default: 5000)');
            $this->line('3. Verify Docker container is running: docker ps');
            $this->line('4. Test manually: curl http://localhost:5000/languages');
            
            return 1;
        }

        // Probar traducción personalizada
        $text = $this->option('text');
        $target = $this->option('target');

        $this->newLine();
        $this->info("Testing custom translation: '{$text}' -> {$target}");

        try {
            $translation = $translationService->translate($text, $target);
            $this->info("✅ Translation: {$translation}");
        } catch (\Exception $e) {
            $this->error("❌ Translation failed: " . $e->getMessage());
            return 1;
        }

        $this->newLine();
        $this->info('🎉 All tests passed! LibreTranslate is working correctly.');
        
        return 0;
    }
}
