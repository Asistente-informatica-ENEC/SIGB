<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GutenbergService
{
    private string $baseUrl = 'https://gutendex.com/books';

    public function searchSummaries(string $query, int $count = 10, int $page = 1): array
    {
        $results = [];
        $currentPage = $page;
        $maxPages = 10;

        while (count($results) < $count && $currentPage < $page + $maxPages) {
            $response = Http::timeout(30)->retry(2, 1000)->get($this->baseUrl, [
                'search' => $query,
                'page' => $currentPage,
            ]);

            if (!$response->successful()) {
                Log::warning('Gutenberg search failed', ['status' => $response->status()]);
                break;
            }

            $data = $response->json();
            $books = $data['results'] ?? [];

            if (empty($books)) {
                break;
            }

            $results = array_merge($results, $this->extractSummaries($books, PHP_INT_MAX));

            $next = $data['next'] ?? null;
            if (!$next) {
                break;
            }

            $currentPage++;
        }

        return array_slice($results, 0, $count);
    }

    private function extractSummaries(array $books, int $count): array
    {
        $results = [];

        foreach ($books as $book) {
            $summary = '';

            foreach ($book['summaries'] ?? [] as $candidate) {
                $candidate = trim(preg_replace('/\s+/', ' ', strip_tags($candidate)));
                if (mb_strlen($candidate, 'UTF-8') > mb_strlen($summary, 'UTF-8')) {
                    $summary = $candidate;
                }
            }

            if ($summary === '') {
                continue;
            }

            $authorNames = [];
            foreach ($book['authors'] ?? [] as $author) {
                $authorNames[] = $author['name'] ?? '';
            }

            $results[] = [
                'gutenberg_id' => $book['id'] ?? null,
                'title' => trim($book['title'] ?? ''),
                'authors' => implode(', ', array_filter($authorNames)),
                'summary' => $summary,
            ];

            if (count($results) >= $count) {
                break;
            }
        }

        return $results;
    }
}
