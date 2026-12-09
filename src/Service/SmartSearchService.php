<?php

declare(strict_types=1);

namespace ValheimWms\Service;

/**
 * Zentrale, systemweite Such- und Ranking-Engine für Valheim WMS (ADR-0002).
 *
 * Sortiert Treffer deterministisch nach Übereinstimmungsgenauigkeit:
 *  0. Exakter Treffer (case-sensitive)
 *  1. Exakter Treffer (case-insensitive)
 *  2. Präfix-Treffer am Namensanfang (z. B. "Augen", "Augencreme" bei "auge")
 *  3. Wortanfang nach Trennzeichen (z. B. "Grauzwergen-Augen" bei "auge")
 *  4. Exakter Kompakt-Treffer ohne Trennzeichen (z. B. "3-2-2" bei "322")
 *  5. Präfix-Kompakt-Treffer ohne Trennzeichen (z. B. "3-2-20" bei "322")
 *  6. Direkter Infix-Treffer mitten im Wort
 *  7. Kompakt-Infix-Treffer ohne Trennzeichen
 *  8. Tippfehler-Toleranz (UTF-8 Damerau-Levenshtein auf Volltext & Wortsegmenten)
 *
 * Innerhalb jedes Tiers entscheiden: geringste Zeichen-Abweichung, geringste
 * Groß-/Kleinschreibungs-Abweichung, frühere Position sowie Natural Sort (3-2-2 vor 3-2-10).
 */
final class SmartSearchService
{
    public const TIER_EXACT_SENSITIVE = 0;
    public const TIER_EXACT_INSENSITIVE = 1;
    public const TIER_PREFIX = 2;
    public const TIER_WORD_START = 3;
    public const TIER_COMPACT_EXACT = 4;
    public const TIER_COMPACT_PREFIX = 5;
    public const TIER_INFIX = 6;
    public const TIER_COMPACT_INFIX = 7;
    public const TIER_FUZZY = 8;

    private const WORD_SEPARATORS = ['-', ' ', '/', '_', '.'];

    /**
     * Filtert und sortiert eine beliebige Objekt- oder Array-Liste nach Relevanz.
     *
     * Bei leerem Suchbegriff wird die Liste vollständig im Natural Sort zurückgegeben.
     * Treffer im Primärfeld (z. B. Name) werden stets vor Treffern in Sekundärfeldern
     * (z. B. optionaler Code oder Standort) gerankt.
     *
     * @template T
     * @param list<T>                                 $items
     * @param string                                  $query
     * @param callable(T): string                     $primaryTextExtractor
     * @param (callable(T): list<?string>)|null       $secondaryTextExtractor
     * @param int|null                                $limit
     * @return list<T>
     */
    public function rank(
        array $items,
        string $query,
        callable $primaryTextExtractor,
        ?callable $secondaryTextExtractor = null,
        ?int $limit = null
    ): array {
        $trimmedQuery = trim($query);

        // Leere Suche: alle Einträge sauber nach Natural Sort zurückgeben
        if ($trimmedQuery === '') {
            $sortable = [];
            foreach ($items as $item) {
                $sortable[] = [
                    'item' => $item,
                    'text' => $primaryTextExtractor($item),
                ];
            }

            usort(
                $sortable,
                fn (array $a, array $b): int => $this->compareNatural($a['text'], $b['text'])
            );

            $result = array_column($sortable, 'item');

            return ($limit !== null && $limit > 0) ? array_slice($result, 0, $limit) : $result;
        }

        $queryContext = $this->prepareQuery($trimmedQuery);

        /** @var list<array{
         *     item: T,
         *     primaryText: string,
         *     fieldPriority: int,
         *     tier: int,
         *     distance: int,
         *     caseDiff: int,
         *     position: int
         * }> $scored
         */
        $scored = [];

        /** @var list<array{item: T, primaryText: string}> $unmatched */
        $unmatched = [];

        // Phase 1 (C-Speed): Nur direkte & kompakte Treffer (Tier 0–7), 0× Damerau-Levenshtein
        foreach ($items as $item) {
            $primaryText = $primaryTextExtractor($item);
            $bestMatch = $this->evaluateMatchPrepared($primaryText, $queryContext, false);
            $fieldPriority = 0;

            if ($bestMatch === null && $secondaryTextExtractor !== null) {
                $fieldPriority = 1;
                foreach ($secondaryTextExtractor($item) as $secondaryText) {
                    if ($secondaryText === null || trim($secondaryText) === '') {
                        continue;
                    }

                    $candidateMatch = $this->evaluateMatchPrepared($secondaryText, $queryContext, false);
                    if ($candidateMatch === null) {
                        continue;
                    }

                    if ($bestMatch === null || $this->compareScores($candidateMatch, $bestMatch) < 0) {
                        $bestMatch = $candidateMatch;
                    }
                }
            }

            if ($bestMatch === null) {
                $unmatched[] = [
                    'item'        => $item,
                    'primaryText' => $primaryText,
                ];
                continue;
            }

            $scored[] = [
                'item'          => $item,
                'primaryText'   => $primaryText,
                'fieldPriority' => $fieldPriority,
                'tier'          => $bestMatch['tier'],
                'distance'      => $bestMatch['distance'],
                'caseDiff'      => $bestMatch['caseDiff'],
                'position'      => $bestMatch['position'],
            ];
        }

        // Phase 2 (Fuzzy Fallback): Nur ausführen, wenn Phase 1 leer blieb (Tippfehler-Toleranz)
        if ($scored === [] && $queryContext['len'] >= 3) {
            foreach ($unmatched as $entry) {
                $fuzzyMatch = $this->evaluateFuzzyOnly($entry['primaryText'], $queryContext);
                if ($fuzzyMatch !== null) {
                    $scored[] = [
                        'item'          => $entry['item'],
                        'primaryText'   => $entry['primaryText'],
                        'fieldPriority' => 0,
                        'tier'          => $fuzzyMatch['tier'],
                        'distance'      => $fuzzyMatch['distance'],
                        'caseDiff'      => $fuzzyMatch['caseDiff'],
                        'position'      => $fuzzyMatch['position'],
                    ];
                }
            }

            // Sekundärfelder (z. B. englischer Name) nur fuzzy prüfen, falls auch Primärnamen 0 Treffer hatten
            if ($scored === [] && $secondaryTextExtractor !== null) {
                foreach ($unmatched as $entry) {
                    $bestFuzzy = null;
                    foreach ($secondaryTextExtractor($entry['item']) as $secondaryText) {
                        if ($secondaryText === null || trim($secondaryText) === '') {
                            continue;
                        }

                        $candidateFuzzy = $this->evaluateFuzzyOnly($secondaryText, $queryContext);
                        if ($candidateFuzzy === null) {
                            continue;
                        }

                        if ($bestFuzzy === null || $this->compareScores($candidateFuzzy, $bestFuzzy) < 0) {
                            $bestFuzzy = $candidateFuzzy;
                        }
                    }

                    if ($bestFuzzy !== null) {
                        $scored[] = [
                            'item'          => $entry['item'],
                            'primaryText'   => $entry['primaryText'],
                            'fieldPriority' => 1,
                            'tier'          => $bestFuzzy['tier'],
                            'distance'      => $bestFuzzy['distance'],
                            'caseDiff'      => $bestFuzzy['caseDiff'],
                            'position'      => $bestFuzzy['position'],
                        ];
                    }
                }
            }
        }

        usort(
            $scored,
            function (array $a, array $b): int {
                return ($a['fieldPriority'] <=> $b['fieldPriority'])
                    ?: ($a['tier'] <=> $b['tier'])
                    ?: ($a['distance'] <=> $b['distance'])
                    ?: ($a['caseDiff'] <=> $b['caseDiff'])
                    ?: ($a['position'] <=> $b['position'])
                    ?: $this->compareNatural($a['primaryText'], $b['primaryText']);
            }
        );

        $result = array_column($scored, 'item');

        return ($limit !== null && $limit > 0) ? array_slice($result, 0, $limit) : $result;
    }

    /**
     * Bewertet einen einzelnen Kandidaten-Text gegen den Suchbegriff.
     *
     * @return array{tier: int, distance: int, caseDiff: int, position: int}|null
     */
    public function evaluateMatch(string $candidate, string $query, bool $allowFuzzy = true): ?array
    {
        $queryTrimmed = trim($query);
        if ($queryTrimmed === '') {
            return null;
        }

        return $this->evaluateMatchPrepared($candidate, $this->prepareQuery($queryTrimmed), $allowFuzzy);
    }

    /**
     * Bereitet alle Suchbegriff-Derivate einmalig pro Suchvorgang vor.
     *
     * @return array{
     *     trimmed: string,
     *     lower: string,
     *     len: int,
     *     compact: string,
     *     compactLen: int
     * }
     */
    private function prepareQuery(string $trimmedQuery): array
    {
        $lower = mb_strtolower($trimmedQuery, 'UTF-8');
        $compact = $this->stripSeparators($lower);

        return [
            'trimmed'    => $trimmedQuery,
            'lower'      => $lower,
            'len'        => mb_strlen($lower, 'UTF-8'),
            'compact'    => $compact,
            'compactLen' => mb_strlen($compact, 'UTF-8'),
        ];
    }

    /**
     * @param array{trimmed: string, lower: string, len: int, compact: string, compactLen: int} $q
     * @return array{tier: int, distance: int, caseDiff: int, position: int}|null
     */
    private function evaluateMatchPrepared(string $candidate, array $q, bool $allowFuzzy): ?array
    {
        $candidateTrimmed = trim($candidate);
        if ($candidateTrimmed === '' || $q['trimmed'] === '') {
            return null;
        }

        // Tier 0: Exakter Treffer (case-sensitive)
        if ($candidateTrimmed === $q['trimmed']) {
            return [
                'tier'     => self::TIER_EXACT_SENSITIVE,
                'distance' => 0,
                'caseDiff' => 0,
                'position' => 0,
            ];
        }

        $candidateLower = mb_strtolower($candidateTrimmed, 'UTF-8');

        // Tier 1: Exakter Treffer (case-insensitive)
        if ($candidateLower === $q['lower']) {
            return [
                'tier'     => self::TIER_EXACT_INSENSITIVE,
                'distance' => 0,
                'caseDiff' => $this->countCaseDifferences($candidateTrimmed, $q['trimmed']),
                'position' => 0,
            ];
        }

        // Tier 2: Präfix-Treffer direkt am Namensanfang
        if (str_starts_with($candidateLower, $q['lower'])) {
            $candidateLen = mb_strlen($candidateLower, 'UTF-8');
            $matchedSlice = mb_substr($candidateTrimmed, 0, $q['len'], 'UTF-8');

            return [
                'tier'     => self::TIER_PREFIX,
                'distance' => max(0, $candidateLen - $q['len']),
                'caseDiff' => $this->countCaseDifferences($matchedSlice, $q['trimmed']),
                'position' => 0,
            ];
        }

        // Direkten Teilstring prüfen (Wortanfang nach Trennzeichen vs. Infix)
        $substringMatch = $this->findBestSubstringPosition($candidateLower, $q['lower']);

        // Tier 3: Wortanfang nach Trennzeichen (z. B. "Grauzwergen-Augen" bei "auge")
        if ($substringMatch !== null && $substringMatch['isWordStart']) {
            $candidateLen = mb_strlen($candidateLower, 'UTF-8');
            $pos = $substringMatch['position'];
            $matchedSlice = mb_substr($candidateTrimmed, $pos, $q['len'], 'UTF-8');

            return [
                'tier'     => self::TIER_WORD_START,
                'distance' => max(0, $candidateLen - $q['len']),
                'caseDiff' => $this->countCaseDifferences($matchedSlice, $q['trimmed']),
                'position' => $pos,
            ];
        }

        // Kompakt-Normalisierung ohne Trennzeichen (z. B. "3-2-2" -> "322", "KUE-01" -> "kue01")
        $compactCandidate = $this->stripSeparators($candidateLower);

        if ($compactCandidate !== '' && $q['compact'] !== '') {
            // Tier 4: Exakter Kompakt-Treffer (z. B. "322" -> "3-2-2")
            if ($compactCandidate === $q['compact']) {
                return [
                    'tier'     => self::TIER_COMPACT_EXACT,
                    'distance' => 0,
                    'caseDiff' => 0,
                    'position' => 0,
                ];
            }

            // Tier 5: Präfix-Kompakt-Treffer (z. B. "32" -> "3-2-2", "322" -> "3-2-20")
            if (str_starts_with($compactCandidate, $q['compact'])) {
                $compactCandidateLen = mb_strlen($compactCandidate, 'UTF-8');

                return [
                    'tier'     => self::TIER_COMPACT_PREFIX,
                    'distance' => max(0, $compactCandidateLen - $q['compactLen']),
                    'caseDiff' => 0,
                    'position' => 0,
                ];
            }
        }

        // Tier 6: Direkter Infix-Treffer mitten im Wort
        if ($substringMatch !== null) {
            $candidateLen = mb_strlen($candidateLower, 'UTF-8');
            $pos = $substringMatch['position'];
            $matchedSlice = mb_substr($candidateTrimmed, $pos, $q['len'], 'UTF-8');

            return [
                'tier'     => self::TIER_INFIX,
                'distance' => max(0, $candidateLen - $q['len']),
                'caseDiff' => $this->countCaseDifferences($matchedSlice, $q['trimmed']),
                'position' => $pos,
            ];
        }

        // Tier 7: Kompakt-Infix-Treffer (z. B. "22" -> "1-3-2-2")
        if ($compactCandidate !== '' && $q['compact'] !== '') {
            $compactPos = mb_strpos($compactCandidate, $q['compact'], 0, 'UTF-8');
            if ($compactPos !== false) {
                $compactCandidateLen = mb_strlen($compactCandidate, 'UTF-8');

                return [
                    'tier'     => self::TIER_COMPACT_INFIX,
                    'distance' => max(0, $compactCandidateLen - $q['compactLen']),
                    'caseDiff' => 0,
                    'position' => $compactPos,
                ];
            }
        }

        if (!$allowFuzzy) {
            return null;
        }

        return $this->evaluateFuzzyMatch($candidateLower, $compactCandidate, $q['lower'], $q['compact']);
    }

    /**
     * Führt ausschließlich die Fuzzy-Prüfung (Tier 8) für Phase 2 aus.
     *
     * @param array{trimmed: string, lower: string, len: int, compact: string, compactLen: int} $q
     * @return array{tier: int, distance: int, caseDiff: int, position: int}|null
     */
    private function evaluateFuzzyOnly(string $candidate, array $q): ?array
    {
        $candidateTrimmed = trim($candidate);
        if ($candidateTrimmed === '' || $q['len'] < 3) {
            return null;
        }

        $candidateLower = mb_strtolower($candidateTrimmed, 'UTF-8');
        $compactCandidate = $this->stripSeparators($candidateLower);

        return $this->evaluateFuzzyMatch($candidateLower, $compactCandidate, $q['lower'], $q['compact']);
    }

    /**
     * Natürlicher Textvergleich (sortiert z. B. "3-2-2" korrekt vor "3-2-10").
     */
    public function compareNatural(string $a, string $b): int
    {
        return strnatcasecmp($a, $b) ?: strcmp($a, $b);
    }

    /**
     * Findet die beste Fundstelle eines Teilstrings und bevorzugt Wortanfänge nach Trennzeichen.
     *
     * @return array{position: int, isWordStart: bool}|null
     */
    private function findBestSubstringPosition(string $candidateLower, string $queryLower): ?array
    {
        $offset = 0;
        $firstInfixPos = null;

        while (($pos = mb_strpos($candidateLower, $queryLower, $offset, 'UTF-8')) !== false) {
            if ($pos === 0) {
                return ['position' => 0, 'isWordStart' => true];
            }

            $prevChar = mb_substr($candidateLower, $pos - 1, 1, 'UTF-8');
            if (in_array($prevChar, self::WORD_SEPARATORS, true)) {
                return ['position' => $pos, 'isWordStart' => true];
            }

            if ($firstInfixPos === null) {
                $firstInfixPos = $pos;
            }

            $offset = $pos + 1;
        }

        if ($firstInfixPos === null) {
            return null;
        }

        return ['position' => $firstInfixPos, 'isWordStart' => false];
    }

    /**
     * Prüft nachgelagerte Tippfehler-Treffer auf dem Gesamtnamen, Kompakt-Text und Einzelwörtern.
     *
     * @return array{tier: int, distance: int, caseDiff: int, position: int}|null
     */
    private function evaluateFuzzyMatch(
        string $candidateLower,
        string $compactCandidate,
        string $queryLower,
        string $compactQuery
    ): ?array {
        $queryLen = mb_strlen($queryLower, 'UTF-8');
        if ($queryLen < 3) {
            return null;
        }

        $maxDistance = $queryLen >= 6 ? 2 : 1;
        $bestDistance = null;

        // 1. Gegen den vollständigen Namen prüfen
        $fullDist = $this->osaDistance($queryLower, $candidateLower, $maxDistance);
        if ($fullDist <= $maxDistance) {
            $bestDistance = $fullDist;
        }

        // 2. Gegen den trennzeichen-bereinigten Text prüfen
        if ($compactCandidate !== '' && $compactQuery !== '' && mb_strlen($compactQuery, 'UTF-8') >= 3) {
            $compactMax = mb_strlen($compactQuery, 'UTF-8') >= 6 ? 2 : 1;
            $compactDist = $this->osaDistance($compactQuery, $compactCandidate, $compactMax);
            if ($compactDist <= $compactMax && ($bestDistance === null || $compactDist < $bestDistance)) {
                $bestDistance = $compactDist;
            }
        }

        // 3. Gegen einzelne Wortsegmente prüfen (z. B. "grauzwergn" -> "Grauzwergen-Augen")
        $tokens = preg_split('/[\s\-_\/.]+/u', $candidateLower, -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($tokens)) {
            foreach ($tokens as $token) {
                $tokenDist = $this->osaDistance($queryLower, $token, $maxDistance);
                if ($tokenDist <= $maxDistance && ($bestDistance === null || $tokenDist < $bestDistance)) {
                    $bestDistance = $tokenDist;
                }

                // Auch Präfix-Vergleich auf langen Wörtern (z. B. "aguen" -> "Augencreme")
                $tokenLen = mb_strlen($token, 'UTF-8');
                if ($tokenLen > $queryLen) {
                    $tokenPrefix = mb_substr($token, 0, $queryLen, 'UTF-8');
                    $prefixDist = $this->osaDistance($queryLower, $tokenPrefix, $maxDistance);
                    if ($prefixDist <= $maxDistance && ($bestDistance === null || $prefixDist < $bestDistance)) {
                        $bestDistance = $prefixDist;
                    }
                }
            }
        }

        if ($bestDistance === null) {
            return null;
        }

        return [
            'tier'     => self::TIER_FUZZY,
            'distance' => $bestDistance,
            'caseDiff' => 0,
            'position' => 0,
        ];
    }

    /**
     * Berechnet die UTF-8-fähige Optimal-String-Alignment-Distanz (Damerau-Levenshtein).
     *
     * Zählt Einfügungen, Löschungen, Ersetzungen sowie benachbarte Buchstabendreher
     * (z. B. "aguen" <-> "augen") als jeweils genau 1 Operation.
     */
    private function osaDistance(string $a, string $b, int $maxDistance): int
    {
        $aChars = mb_str_split($a, 1, 'UTF-8');
        $bChars = mb_str_split($b, 1, 'UTF-8');

        $lenA = count($aChars);
        $lenB = count($bChars);

        if (abs($lenA - $lenB) > $maxDistance) {
            return $maxDistance + 1;
        }

        if ($lenA === 0) {
            return $lenB;
        }

        if ($lenB === 0) {
            return $lenA;
        }

        /** @var array<int, array<int, int>> $matrix */
        $matrix = [];
        for ($i = 0; $i <= $lenA; $i++) {
            $matrix[$i][0] = $i;
        }
        for ($j = 0; $j <= $lenB; $j++) {
            $matrix[0][$j] = $j;
        }

        for ($i = 1; $i <= $lenA; $i++) {
            for ($j = 1; $j <= $lenB; $j++) {
                $cost = ($aChars[$i - 1] === $bChars[$j - 1]) ? 0 : 1;

                $minCost = min(
                    $matrix[$i - 1][$j] + 1,          // Löschung
                    $matrix[$i][$j - 1] + 1,          // Einfügung
                    $matrix[$i - 1][$j - 1] + $cost   // Ersetzung
                );

                // Benachbarter Buchstabendreher (Transposition)
                if (
                    $i > 1
                    && $j > 1
                    && $aChars[$i - 1] === $bChars[$j - 2]
                    && $aChars[$i - 2] === $bChars[$j - 1]
                ) {
                    $minCost = min($minCost, $matrix[$i - 2][$j - 2] + 1);
                }

                $matrix[$i][$j] = $minCost;
            }
        }

        return $matrix[$lenA][$lenB];
    }

    /**
     * Entfernt typische Trennzeichen für die Kompakt-Suche ("3-2-2" -> "322").
     */
    private function stripSeparators(string $value): string
    {
        return preg_replace('/[\s\-_\/.]+/u', '', $value) ?? '';
    }

    /**
     * Zählt Groß-/Kleinschreibungs-Unterschiede zwischen zwei gleich langen Textabschnitten.
     */
    private function countCaseDifferences(string $slice, string $query): int
    {
        $sliceChars = mb_str_split($slice, 1, 'UTF-8');
        $queryChars = mb_str_split($query, 1, 'UTF-8');
        $len = min(count($sliceChars), count($queryChars));
        $diffs = 0;

        for ($i = 0; $i < $len; $i++) {
            if ($sliceChars[$i] !== $queryChars[$i]) {
                $diffs++;
            }
        }

        return $diffs;
    }

    /**
     * Vergleicht zwei Bewertungs-Arrays (kleiner = besserer Treffer).
     *
     * @param array{tier: int, distance: int, caseDiff: int, position: int} $a
     * @param array{tier: int, distance: int, caseDiff: int, position: int} $b
     */
    private function compareScores(array $a, array $b): int
    {
        return ($a['tier'] <=> $b['tier'])
            ?: ($a['distance'] <=> $b['distance'])
            ?: ($a['caseDiff'] <=> $b['caseDiff'])
            ?: ($a['position'] <=> $b['position']);
    }
}