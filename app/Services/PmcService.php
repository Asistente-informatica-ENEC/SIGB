<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PmcService
{
    private string $baseUrl = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils';

    public function searchAbstracts(string $query, int $count = 10): array
    {
        $pmcIds = $this->searchPmcIds($query, $count);

        if (empty($pmcIds)) {
            return [];
        }

        usleep(100000);

        return $this->fetchAbstracts($pmcIds);
    }

    private function searchPmcIds(string $query, int $count): array
    {
        $response = Http::timeout(30)->get("{$this->baseUrl}/esearch.fcgi", [
            'db' => 'pmc',
            'term' => $query,
            'retmax' => $count,
            'retmode' => 'json',
            'sort' => 'relevance',
        ]);

        if (!$response->successful()) {
            Log::warning('PMC search failed', ['status' => $response->status()]);
            return [];
        }

        $data = $response->json();
        return $data['esearchresult']['idlist'] ?? [];
    }

    private function fetchAbstracts(array $pmcIds): array
    {
        $ids = implode(',', $pmcIds);

        $response = Http::timeout(60)->get("{$this->baseUrl}/efetch.fcgi", [
            'db' => 'pmc',
            'id' => $ids,
            'retmode' => 'xml',
        ]);

        if (!$response->successful()) {
            Log::warning('PMC fetch failed', ['status' => $response->status()]);
            return [];
        }

        return $this->parseXmlResponse($response->body());
    }

    private function parseXmlResponse(string $xml): array
    {
        $articles = [];
        $reader = new \XMLReader();
        $reader->XML($xml);

        $currentArticle = [];
        $inAbstract = false;
        $inArticleTitle = false;
        $inPmcId = false;

        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                $currentTag = $reader->localName;

                if ($currentTag === 'abstract') {
                    $inAbstract = true;
                }

                if ($currentTag === 'article-title') {
                    $inArticleTitle = true;
                }

                if ($currentTag === 'article-id') {
                    $inPmcId = $reader->getAttribute('pub-id-type') === 'pmcid';
                }

                if ($currentTag === 'article') {
                    $currentArticle = [];
                    $inAbstract = false;
                    $inArticleTitle = false;
                    $inPmcId = false;
                }
            }

            if ($reader->nodeType === \XMLReader::TEXT || $reader->nodeType === \XMLReader::CDATA) {
                $text = trim($reader->value);
                if ($inAbstract && $text) {
                    $currentArticle['abstract'] = ($currentArticle['abstract'] ?? '') . ' ' . $text;
                }
                if ($inArticleTitle && $text) {
                    $currentArticle['title'] = ($currentArticle['title'] ?? '') . $text;
                }
                if ($inPmcId && $text) {
                    $currentArticle['pmcid'] = ($currentArticle['pmcid'] ?? '') . $text;
                }
            }

            if ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 'abstract') {
                    $inAbstract = false;
                }
                if ($reader->localName === 'article-title') {
                    $inArticleTitle = false;
                }
                if ($reader->localName === 'article-id') {
                    $inPmcId = false;
                }
                if ($reader->localName === 'article') {
                    if (!empty($currentArticle['abstract'])) {
                        $currentArticle['abstract'] = trim($currentArticle['abstract']);
                        $currentArticle['title'] = trim($currentArticle['title'] ?? '');
                        $currentArticle['pmcid'] = isset($currentArticle['pmcid']) ? trim($currentArticle['pmcid']) : null;
                        $articles[] = $currentArticle;
                    }
                }
            }
        }

        return $articles;
    }
}
