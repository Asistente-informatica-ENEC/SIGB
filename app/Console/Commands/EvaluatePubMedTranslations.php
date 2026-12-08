<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\MeteorService;
use App\Services\TranslationService;
use App\Services\PubMedService;

class EvaluatePubMedTranslations extends Command
{
    protected $signature = 'translations:evaluate-pubmed {--count=10} {--query=} {--output=}';

    protected $description = 'Evaluate EN->ES translations of PubMed abstracts using METEOR';

    public function handle(
        PubMedService $pubmedService,
        TranslationService $translationService,
        MeteorService $meteorService
    ): int {
        $count = (int) $this->option('count');
        $query = $this->option('query') ?: 'bibliographic database information retrieval';
        $outputFile = $this->option('output') ?: 'meteor_pubmed_' . date('Y-m-d_His') . '.csv';

        $this->info('=== METEOR PubMed Abstract Evaluation (EN -> ES) ===');
        $this->newLine();

        if (!$translationService->isAvailable()) {
            $this->error('LibreTranslate service is not available.');
            $this->line('Start it with: docker run -ti --rm -p 5001:5000 libretranslate/libretranslate');
            return 1;
        }

        $this->info("Fetching {$count} abstracts from PubMed...");
        $this->info("Query: {$query}");
        $this->newLine();

        $articles = $pubmedService->searchAbstracts($query, $count);

        if (empty($articles)) {
            $this->error('No articles found from PubMed.');
            return 1;
        }

        $this->info("Found " . count($articles) . " articles with abstracts.");
        $this->newLine();

        $results = [];
        $totalTimeTranslate = 0;
        $totalTimeBack = 0;
        $meteorScores = [];

        $progressBar = $this->output->createProgressBar(count($articles));
        $progressBar->start();

        foreach ($articles as $index => $article) {
            $title = $article['title'] ?? '';
            $abstract = $article['abstract'] ?? '';
            $text = trim($title . ' ' . $abstract);

            if (empty($text) || mb_strlen($text, 'UTF-8') < 20) {
                $this->newLine();
                $this->warn("  Skipping article {$index}: text too short");
                $progressBar->advance();
                continue;
            }

            $timeStart = microtime(true);
            try {
                $translated = $translationService->translate($text, 'es', 'en');
            } catch (\Exception $e) {
                $this->newLine();
                $this->warn("  Translation failed for article {$index}: " . $e->getMessage());
                $progressBar->advance();
                continue;
            }
            $timeTranslate = (microtime(true) - $timeStart) * 1000;

            $timeStart = microtime(true);
            try {
                $backTranslated = $translationService->translate($translated, 'en', 'es');
            } catch (\Exception $e) {
                $this->newLine();
                $this->warn("  Back-translation failed for article {$index}: " . $e->getMessage());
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
                'pmid' => $article['pmid'] ?? 'N/A',
                'title' => $title,
                'original_abstract' => $text,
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
            'pmid',
            'title',
            'original_abstract',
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
        $this->info('=== EVALUATION SUMMARY (PubMed) ===');
        $this->newLine();

        $evaluated = count($results);
        $this->line("Articles evaluated:     {$evaluated}");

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
