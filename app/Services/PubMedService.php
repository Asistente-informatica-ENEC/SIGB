<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PubMedService
{
    private string $baseUrl = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils';

    public function searchAbstracts(string $query, int $count = 10): array
    {
        $pmids = $this->searchPmids($query, $count);

        if (empty($pmids)) {
            return [];
        }

        return $this->fetchAbstracts($pmids);
    }

    private function searchPmids(string $query, int $count): array
    {
        $response = Http::timeout(30)->get("{$this->baseUrl}/esearch.fcgi", [
            'db' => 'pubmed',
            'term' => $query,
            'retmax' => $count,
            'retmode' => 'json',
            'sort' => 'relevance',
        ]);

        if (!$response->successful()) {
            Log::warning('PubMed search failed', ['status' => $response->status()]);
            return [];
        }

        $data = $response->json();
        return $data['esearchresult']['idlist'] ?? [];
    }

    private function fetchAbstracts(array $pmids): array
    {
        $ids = implode(',', $pmids);

        $response = Http::timeout(30)->get("{$this->baseUrl}/efetch.fcgi", [
            'db' => 'pubmed',
            'id' => $ids,
            'retmode' => 'xml',
        ]);

        if (!$response->successful()) {
            Log::warning('PubMed fetch failed', ['status' => $response->status()]);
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
        $currentTag = '';

        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                $currentTag = $reader->localName;

                if ($currentTag === 'AbstractText') {
                    $inAbstract = true;
                    $label = $reader->getAttribute('Label');
                    if ($label) {
                        $currentArticle['section'] = $label;
                    }
                }

                if ($currentTag === 'ArticleTitle') {
                    $inArticleTitle = true;
                }

                if ($currentTag === 'PubmedArticle') {
                    $currentArticle = [];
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
            }

            if ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 'AbstractText') {
                    $inAbstract = false;
                }
                if ($reader->localName === 'ArticleTitle') {
                    $inArticleTitle = false;
                }
                if ($reader->localName === 'PubmedArticle') {
                    if (!empty($currentArticle['abstract'])) {
                        $currentArticle['abstract'] = trim($currentArticle['abstract']);
                        $articles[] = $currentArticle;
                    }
                }
            }
        }

        return $articles;
    }
}
