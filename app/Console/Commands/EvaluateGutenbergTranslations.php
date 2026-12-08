<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\MeteorService;
use App\Services\TranslationService;
use App\Services\GutenbergService;

class EvaluateGutenbergTranslations extends Command
{
    protected $signature = 'translations:evaluate-gutenberg {--count=10} {--query=} {--page=1} {--output=}';

    protected $description = 'Evaluate EN->ES translations of Project Gutenberg summaries using METEOR';

    public function handle(
        GutenbergService $gutenbergService,
        TranslationService $translationService,
        MeteorService $meteorService
    ): int {
        $count = (int) $this->option('count');
        $page = (int) $this->option('page');
        $query = $this->option('query') ?: 'adventure novel';
        $outputFile = $this->option('output') ?: 'meteor_gutenberg_' . date('Y-m-d_His') . '.csv';

        $this->info('=== METEOR Project Gutenberg Evaluation (EN -> ES) ===');
        $this->newLine();

        if (!$translationService->isAvailable()) {
            $this->error('LibreTranslate service is not available.');
            $this->line('Start it with: docker run -ti --rm -p 5001:5000 libretranslate/libretranslate');
            return 1;
        }

        $this->info("Fetching {$count} book summaries from Project Gutenberg...");
        $this->info("Query: {$query}");
        $this->info("Page: {$page}");
        $this->newLine();

        $books = $gutenbergService->searchSummaries($query, $count, $page);

        if (empty($books)) {
            $this->error('No books with summaries found from Project Gutenberg.');
            return 1;
        }

        $this->info("Found " . count($books) . " books with summaries.");
        $this->newLine();

        $results = [];
        $totalTimeTranslate = 0;
        $totalTimeBack = 0;
        $meteorScores = [];

        $progressBar = $this->output->createProgressBar(count($books));
        $progressBar->start();

        foreach ($books as $index => $book) {
            $title = $book['title'] ?? '';
            $summary = $book['summary'] ?? '';
            $text = trim($title . ' ' . $summary);

            if (empty($text) || mb_strlen($text, 'UTF-8') < 20) {
                $this->newLine();
                $this->warn("  Skipping book {$index}: text too short");
                $progressBar->advance();
                continue;
            }

            $timeStart = microtime(true);
            try {
                $translated = $translationService->translate($text, 'es', 'en');
            } catch (\Exception $e) {
                $this->newLine();
                $this->warn("  Translation failed for book {$index}: " . $e->getMessage());
                $progressBar->advance();
                continue;
            }
            $timeTranslate = (microtime(true) - $timeStart) * 1000;

            $timeStart = microtime(true);
            try {
                $backTranslated = $translationService->translate($translated, 'en', 'es');
            } catch (\Exception $e) {
                $this->newLine();
                $this->warn("  Back-translation failed for book {$index}: " . $e->getMessage());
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
                'gutenberg_id' => $book['gutenberg_id'] ?? 'N/A',
                'authors' => $book['authors'] ?? '',
                'title' => $title,
                'original_summary' => $text,
                'translated_text' => $translated,
                'back_translated_text' => $backTranslated,
                'meteor_score' => $meteor['score'],
                'precision' => $meteor['precision'],
                'recall' => $meteor['recall'],
                'fmean' => $meteor['fmean'],
                'penalty' => $meteor['penalty'],
                'matches' => $meteor['matches'],
                'chunks' => $meteor['chunks'],
                'time_translate_ms' => round($timeTranslate, 2),
                'time_backtranslate_ms' => round($timeBack, 2),
                'text_length' => mb_strlen($text, 'UTF-8'),
                'word_count' => str_word_count($text),
            ];

            $progressBar->advance();
        }

        $progressBar->finish();
        $this->newLine(2);

        if (empty($results)) {
            $this->error('No successful evaluations.');
            return 1;
        }

        $this->exportToCsv($results, $outputFile);
        $this->printSummary($results, $meteorScores, $totalTimeTranslate, $totalTimeBack);

        return 0;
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
            'gutenberg_id',
            'authors',
            'title',
            'original_summary',
            'translated_text',
            'back_translated_text',
            'meteor_score',
            'precision',
            'recall',
            'fmean',
            'penalty',
            'matches',
            'chunks',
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
        $this->info('=== EVALUATION SUMMARY (Project Gutenberg) ===');
        $this->newLine();

        $evaluated = count($results);
        $this->line("Books evaluated:        {$evaluated}");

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
        $this->info('==================================');
    }
}
