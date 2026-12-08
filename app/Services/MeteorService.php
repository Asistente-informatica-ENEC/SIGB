<?php

namespace App\Services;

class MeteorService
{
    private float $alpha;
    private float $beta;
    private float $gamma;

    public function __construct(float $alpha = 0.9, float $beta = 3.0, float $gamma = 0.5)
    {
        $this->alpha = $alpha;
        $this->beta = $beta;
        $this->gamma = $gamma;
    }

    public function score(string $reference, string $hypothesis): array
    {
        $refTokens = $this->tokenize($reference);
        $hypTokens = $this->tokenize($hypothesis);

        if (empty($hypTokens) || empty($refTokens)) {
            return $this->emptyResult();
        }

        $matches = $this->alignWords($hypTokens, $refTokens);

        if (empty($matches)) {
            return $this->emptyResult();
        }

        $m = count($matches);
        $wt = count($hypTokens);
        $wr = count($refTokens);

        $precision = $m / $wt;
        $recall = $m / $wr;
        // Media armónica ponderada de METEOR: con alpha = 0.9 el recall pesa 9 veces más que la precisión.
        $fmean = ($precision * $recall) / ($this->alpha * $precision + (1 - $this->alpha) * $recall);

        $chunkCount = $this->countChunks($matches);
        $fragFrac = $chunkCount / $m;
        $penalty = $this->gamma * pow($fragFrac, $this->beta);

        $score = $fmean * (1 - $penalty);

        return [
            'score' => round($score, 4),
            'precision' => round($precision, 4),
            'recall' => round($recall, 4),
            'fmean' => round($fmean, 4),
            'penalty' => round($penalty, 4),
            'matches' => $m,
            'chunks' => $chunkCount,
            'ref_length' => $wr,
            'hyp_length' => $wt,
        ];
    }

    private function tokenize(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        $tokens = explode(' ', trim($text));

        return array_values(array_filter($tokens));
    }

    private function stemWord(string $word): string
    {
        if (mb_strlen($word, 'UTF-8') <= 3) {
            return $word;
        }

        $word = mb_strtolower($word, 'UTF-8');

        $suffixes = ['ing', 'tion', 'sion', 'ment', 'ness', 'able', 'ible', 'ful', 'less', 'ous', 'ive', 'ly', 'er', 'ed', 'es', 's'];

        foreach ($suffixes as $suffix) {
            if (mb_strlen($word, 'UTF-8') - mb_strlen($suffix, 'UTF-8') >= 3 && mb_substr($word, -mb_strlen($suffix, 'UTF-8'), null, 'UTF-8') === $suffix) {
                return mb_substr($word, 0, -mb_strlen($suffix, 'UTF-8'), 'UTF-8');
            }
        }

        return $word;
    }

    private function alignWords(array $hypothesis, array $reference): array
    {
        $hypStems = [];
        foreach ($hypothesis as $i => $word) {
            $hypStems[$i] = $this->stemWord($word);
        }

        $refStems = [];
        foreach ($reference as $j => $word) {
            $refStems[$j] = $this->stemWord($word);
        }

        $allMappings = [];

        for ($i = 0; $i < count($hypothesis); $i++) {
            for ($j = 0; $j < count($reference); $j++) {
                $type = null;

                if ($hypothesis[$i] === $reference[$j]) {
                    $type = 'exact';
                } elseif ($hypStems[$i] === $refStems[$j]) {
                    $type = 'stem';
                }

                if ($type !== null) {
                    $allMappings[] = ['hyp' => $i, 'ref' => $j, 'type' => $type];
                }
            }
        }

        if (empty($allMappings)) {
            return [];
        }

        return $this->selectBestAlignment($allMappings);
    }

    private function selectBestAlignment(array $mappings): array
    {
        $usedHyp = [];
        $usedRef = [];
        $selected = [];

        foreach ($mappings as $mapping) {
            if (!in_array($mapping['hyp'], $usedHyp) && !in_array($mapping['ref'], $usedRef)) {
                $selected[] = $mapping;
                $usedHyp[] = $mapping['hyp'];
                $usedRef[] = $mapping['ref'];
            }
        }

        return $selected;
    }

    private function countChunks(array $matches): int
    {
        if (empty($matches)) {
            return 0;
        }

        $sorted = $matches;
        usort($sorted, function ($a, $b) {
            return $a['hyp'] <=> $b['hyp'];
        });

        $chunks = 1;

        for ($i = 1; $i < count($sorted); $i++) {
            $prevHyp = $sorted[$i - 1]['hyp'];
            $currHyp = $sorted[$i]['hyp'];
            $prevRef = $sorted[$i - 1]['ref'];
            $currRef = $sorted[$i]['ref'];

            if (($currHyp - $prevHyp) !== 1 || ($currRef - $prevRef) !== 1) {
                $chunks++;
            }
        }

        return $chunks;
    }

    private function emptyResult(): array
    {
        return [
            'score' => 0.0,
            'precision' => 0.0,
            'recall' => 0.0,
            'fmean' => 0.0,
            'penalty' => 0.0,
            'matches' => 0,
            'chunks' => 0,
            'ref_length' => 0,
            'hyp_length' => 0,
        ];
    }
}
