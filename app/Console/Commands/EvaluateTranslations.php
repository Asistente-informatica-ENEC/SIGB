<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\MeteorService;
use App\Services\TranslationService;
use Illuminate\Support\Facades\Log;

class EvaluateTranslations extends Command
{
    protected $signature = 'translations:evaluate {--pairs=20} {--output=}';

    protected $description = 'Evaluate EN->ES translations using METEOR metric with timing measurements';

    public function handle(TranslationService $translationService, MeteorService $meteorService): int
    {
        $pairCount = (int) $this->option('pairs');
        $outputFile = $this->option('output') ?: 'meteor_results_' . date('Y-m-d_His') . '.csv';

        $this->info('=== METEOR Translation Evaluation (EN -> ES) ===');
        $this->newLine();

        $dataset = $this->loadDataset();
        $testData = $this->selectTestData($dataset, $pairCount);

        $this->info("Pairs to evaluate: " . count($testData));
        $this->info("Output file: {$outputFile}");
        $this->newLine();

        if (!$translationService->isAvailable()) {
            $this->error('LibreTranslate service is not available.');
            $this->line('Start it with: docker run -ti --rm -p 5001:5000 libretranslate/libretranslate');
            return 1;
        }

        $results = [];
        $totalTimeTranslate = 0;
        $totalTimeBack = 0;
        $meteorScores = [];
        $progressBar = $this->output->createProgressBar(count($testData));
        $progressBar->start();

        foreach ($testData as $index => $text) {
            $timeStart = microtime(true);
            try {
                $translated = $translationService->translate($text, 'es', 'en');
            } catch (\Exception $e) {
                $this->newLine();
                $this->warn("  Translation failed for: '{$text}' - " . $e->getMessage());
                $progressBar->advance();
                continue;
            }
            $timeTranslate = (microtime(true) - $timeStart) * 1000;

            $timeStart = microtime(true);
            try {
                $backTranslated = $translationService->translate($translated, 'en', 'es');
            } catch (\Exception $e) {
                $this->newLine();
                $this->warn("  Back-translation failed for: '{$translated}' - " . $e->getMessage());
                $progressBar->advance();
                continue;
            }
            $timeBack = (microtime(true) - $timeStart) * 1000;

            $meteor = $meteorService->score($text, $backTranslated);

            $totalTimeTranslate += $timeTranslate;
            $totalTimeBack += $timeBack;
            $meteorScores[] = $meteor['score'];

            $results[] = [
                'id' => $index + 1,
                'original_text' => $text,
                'translated_text' => $translated,
                'back_translated_text' => $backTranslated,
                'meteor_score' => $meteor['score'],
                'precision' => $meteor['precision'],
                'recall' => $meteor['recall'],
                'fmean' => $meteor['fmean'],
                'penalty' => $meteor['penalty'],
                'time_translate_ms' => round($timeTranslate, 2),
                'time_backtranslate_ms' => round($timeBack, 2),
                'text_length' => mb_strlen($text, 'UTF-8'),
                'word_count' => str_word_count($text),
            ];

            $progressBar->advance();
        }

        $progressBar->finish();
        $this->newLine(2);

        $this->exportToCsv($results, $outputFile);

        $this->printSummary($results, $meteorScores, $totalTimeTranslate, $totalTimeBack);

        return 0;
    }

    private function loadDataset(): array
    {
        return require base_path('database/evaluation_dataset.php');
    }

    private function selectTestData(array $dataset, int $count): array
    {
        $allTexts = array_merge(
            $dataset['search_terms'] ?? [],
            $dataset['book_titles'] ?? [],
            $dataset['authors'] ?? [],
            $dataset['long_texts'] ?? []
        );

        shuffle($allTexts);

        return array_slice($allTexts, 0, $count);
    }

    private function exportToCsv(array $results, string $filename): void
    {
        $path = storage_path('app/' . $filename);
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $handle = fopen($path, 'w');

        fputcsv($handle, [
            'id',
            'original_text',
            'translated_text',
            'back_translated_text',
            'meteor_score',
            'precision',
            'recall',
            'fmean',
            'penalty',
            'time_translate_ms',
            'time_backtranslate_ms',
            'text_length',
            'word_count',
        ]);

        foreach ($results as $row) {
            fputcsv($handle, $row);
        }

        fclose($handle);

        $this->info("CSV exported to: {$path}");
    }

    private function printSummary(array $results, array $meteorScores, float $totalTimeTranslate, float $totalTimeBack): void
    {
        $this->info('=== EVALUATION SUMMARY ===');
        $this->newLine();

        $evaluated = count($results);
        $this->line("Pairs evaluated:        {$evaluated}");

        if ($evaluated > 0) {
            $avgMeteor = array_sum($meteorScores) / count($meteorScores);
            $minMeteor = min($meteorScores);
            $maxMeteor = max($meteorScores);
            $avgTimeTranslate = $totalTimeTranslate / $evaluated;
            $avgTimeBack = $totalTimeBack / $evaluated;
            $totalTime = ($totalTimeTranslate + $totalTimeBack) / 1000;

            $this->line("METEOR score avg:       " . round($avgMeteor, 4));
            $this->line("METEOR score min:       " . round($minMeteor, 4));
            $this->line("METEOR score max:       " . round($maxMeteor, 4));
            $this->newLine();
            $this->line("Avg time EN->ES:        " . round($avgTimeTranslate, 2) . ' ms');
            $this->line("Avg time ES->EN:        " . round($avgTimeBack, 2) . ' ms');
            $this->line("Total time:             " . round($totalTime, 2) . ' s');
        }

        $this->newLine();
        $this->info('==========================');
    }
}
