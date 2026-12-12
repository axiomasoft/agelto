<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Services\Procurement\Analyzers\Estimate\Core\DecimalNormalizer;
use BcMath\Number;

final readonly class EvalRowMatcher
{
    private const string TOLERANCE = '0.01';

    /**
     * Явный парный проход «gold ↔ предсказание» — единственный носитель правила
     * сопоставления смет:
     * 1) точное совпадение нормализованного непустого `estimate_number`;
     * 2) точное совпадение нормализованного непустого `passport.address`;
     * 3) позиция среди оставшихся несопоставленными (относительный порядок сохраняется).
     *
     * @param  list<array<string, mixed>>  $goldEstimates
     * @param  list<array<string, mixed>>  $predictedEstimates
     * @return list<array{slot: int, gold_index: ?int, predicted_index: ?int, rule: ?string}>
     */
    public function matchEstimates(array $goldEstimates, array $predictedEstimates): array
    {
        $unpairedGold = array_keys($goldEstimates);
        $unpairedPredicted = array_keys($predictedEstimates);

        $numberMatch = $this->matchByExactKey(
            $unpairedGold,
            $unpairedPredicted,
            $this->normalizedKeyMap($goldEstimates, static fn (array $estimate): mixed => $estimate['estimate_number'] ?? null),
            $this->normalizedKeyMap($predictedEstimates, static fn (array $estimate): mixed => $estimate['estimate_number'] ?? null),
            'estimate_number',
        );

        $addressMatch = $this->matchByExactKey(
            $numberMatch['unpairedGold'],
            $numberMatch['unpairedPredicted'],
            $this->normalizedKeyMap($goldEstimates, static fn (array $estimate): mixed => is_array($estimate['passport'] ?? null) ? $estimate['passport']['address'] ?? null : null),
            $this->normalizedKeyMap($predictedEstimates, static fn (array $estimate): mixed => is_array($estimate['passport'] ?? null) ? $estimate['passport']['address'] ?? null : null),
            'address',
        );

        $unpairedGold = $addressMatch['unpairedGold'];
        $unpairedPredicted = $addressMatch['unpairedPredicted'];
        $positionCount = min(count($unpairedGold), count($unpairedPredicted));
        $positionPairs = [];

        for ($i = 0; $i < $positionCount; $i++) {
            $positionPairs[] = [$unpairedGold[$i], $unpairedPredicted[$i], 'position'];
        }

        /** @var list<array{gold_index: int|null, predicted_index: int|null, rule: string|null}> $entries */
        $entries = [];

        foreach ([...$numberMatch['pairs'], ...$addressMatch['pairs'], ...$positionPairs] as [$goldIndex, $predictedIndex, $rule]) {
            $entries[] = ['gold_index' => $goldIndex, 'predicted_index' => $predictedIndex, 'rule' => $rule];
        }

        foreach (array_slice($unpairedGold, $positionCount) as $goldIndex) {
            $entries[] = ['gold_index' => $goldIndex, 'predicted_index' => null, 'rule' => null];
        }

        foreach (array_slice($unpairedPredicted, $positionCount) as $predictedIndex) {
            $entries[] = ['gold_index' => null, 'predicted_index' => $predictedIndex, 'rule' => null];
        }

        usort($entries, static fn (array $a, array $b): int => [$a['gold_index'] ?? PHP_INT_MAX, $a['predicted_index'] ?? PHP_INT_MAX]
            <=> [$b['gold_index'] ?? PHP_INT_MAX, $b['predicted_index'] ?? PHP_INT_MAX]);

        /** @var list<array{slot: int, gold_index: int|null, predicted_index: int|null, rule: string|null}> $result */
        $result = [];

        foreach ($entries as $slot => $entry) {
            $result[] = ['slot' => $slot, ...$entry];
        }

        return $result;
    }

    public function fieldsMatch(mixed $gold, mixed $predicted, bool $numeric): bool
    {
        $goldPresent = $this->isPresent($gold);
        $predictedPresent = $this->isPresent($predicted);

        if (! $goldPresent && ! $predictedPresent) {
            return true;
        }

        return $goldPresent && $predictedPresent && $this->valuesMatch($gold, $predicted, $numeric);
    }

    public function isPresent(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    public function valuesMatch(mixed $gold, mixed $predicted, bool $numeric): bool
    {
        if ($numeric) {
            return $this->numbersEqual($this->scalarString($gold), $this->scalarString($predicted));
        }

        return $this->normalizeText($this->scalarString($gold)) === $this->normalizeText($this->scalarString($predicted));
    }

    /**
     * Needleman-Wunsch DP row alignment per matched estimate slot so inserted/deleted rows
     * do not shift and break all subsequent rows in the estimate.
     *
     * @param  list<array<string, mixed>>  $goldEstimates
     * @param  list<array<string, mixed>>  $predictedEstimates
     * @param  list<array{slot: int, gold_index: ?int, predicted_index: ?int, rule: ?string}>  $matches
     * @return array{gold: array<string, array<string, mixed>>, predicted: array<string, array<string, mixed>>}
     */
    public function alignRows(array $goldEstimates, array $predictedEstimates, array $matches): array
    {
        $goldFlat = [];
        $predictedFlat = [];
        $occurrences = [];

        foreach ($matches as $entry) {
            $slot = $entry['slot'];
            $goldRows = $entry['gold_index'] !== null
                ? $this->normalizedRows($goldEstimates[$entry['gold_index']]['rows'] ?? [])
                : [];
            $predictedRows = $entry['predicted_index'] !== null
                ? $this->normalizedRows($predictedEstimates[$entry['predicted_index']]['rows'] ?? [])
                : [];

            $alignment = $this->dpAlignSlotRows($goldRows, $predictedRows);

            foreach ($alignment as [$goldIdx, $predIdx]) {
                if ($goldIdx !== null && $predIdx !== null) {
                    $gRow = $goldRows[$goldIdx];
                    $pRow = $predictedRows[$predIdx];
                    $rowIndex = $this->resolvedRowIndex($gRow, $goldIdx);
                    $key = $this->occurrenceKey(key: "{$slot}:{$rowIndex}", occurrences: $occurrences);
                    $goldFlat[$key] = $gRow;
                    $predictedFlat[$key] = $pRow;
                } elseif ($goldIdx !== null) {
                    $gRow = $goldRows[$goldIdx];
                    $rowIndex = $this->resolvedRowIndex($gRow, $goldIdx);
                    $key = $this->occurrenceKey(key: "unmatched_gold:{$slot}:{$rowIndex}", occurrences: $occurrences);
                    $goldFlat[$key] = $gRow;
                } elseif ($predIdx !== null) {
                    $pRow = $predictedRows[$predIdx];
                    $rowIndex = $this->resolvedRowIndex($pRow, $predIdx);
                    $key = $this->occurrenceKey(key: "unmatched_pred:{$slot}:{$rowIndex}", occurrences: $occurrences);
                    $predictedFlat[$key] = $pRow;
                }
            }
        }

        return ['gold' => $goldFlat, 'predicted' => $predictedFlat];
    }

    /**
     * @param  array<string, array<string, mixed>>  $alignedRows
     * @return array<string, array<string, mixed>>
     */
    public function flattenResourcesFromAlignedRows(array $alignedRows): array
    {
        $flat = [];
        $occurrences = [];

        foreach ($alignedRows as $rowKey => $row) {
            $resources = $row['resources'] ?? [];
            if (! is_array($resources)) {
                continue;
            }

            foreach ($resources as $resource) {
                if (! is_array($resource)) {
                    continue;
                }

                $type = $this->normalizeText($this->scalarString($resource['resource_type'] ?? ''));
                $codeOrName = $this->isPresent($resource['code'] ?? null)
                    ? $this->normalizeText($this->scalarString($resource['code']))
                    : $this->normalizeText($this->scalarString($resource['name'] ?? ''));

                $key = $this->occurrenceKey(key: "{$rowKey}::res::{$type}::{$codeOrName}", occurrences: $occurrences);

                /** @var array<string, mixed> $resource */
                $flat[$key] = $resource;
            }
        }

        return $flat;
    }

    /**
     * @param  list<array<string, mixed>>  $estimates
     * @param  list<array{slot: int, gold_index: ?int, predicted_index: ?int, rule: ?string}>  $matches
     * @return array<string, array<string, mixed>> первая строка по ключу "{слот}:{row_index}", повторные по порядку
     */
    public function flattenRows(array $estimates, array $matches, bool $forGold): array
    {
        $slotByIndex = $this->slotByOriginalIndex($matches, $forGold);
        $flat = [];
        $occurrences = [];

        foreach ($estimates as $estimateIndex => $estimate) {
            $slot = $slotByIndex[$estimateIndex] ?? null;

            if ($slot === null) {
                continue;
            }

            $rows = $estimate['rows'] ?? [];

            if (! is_array($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                /** @var array<string, mixed> $row */
                $rowIndex = $row['row_index'] ?? null;

                if (! is_int($rowIndex) && ! is_string($rowIndex)) {
                    continue;
                }

                $key = $this->occurrenceKey(key: "{$slot}:{$rowIndex}", occurrences: $occurrences);
                $flat[$key] = $row;
            }
        }

        return $flat;
    }

    /**
     * Разбирает ключ строки из {@see flattenRows()} / {@see alignRows()}.
     *
     * @return array{slot: int, row_index: int}
     */
    public static function parseRowKey(string $key): array
    {
        if (str_starts_with($key, 'duplicate:')) {
            $rest = explode(':', $key, 3)[2] ?? '';
            if ($rest === '') {
                throw new \InvalidArgumentException("Invalid duplicate row key: {$key}");
            }

            return self::parseRowKey($rest);
        }

        if (str_starts_with($key, 'unmatched_gold:') || str_starts_with($key, 'unmatched_pred:')) {
            $parts = explode(':', $key, 3);

            if (count($parts) !== 3) {
                throw new \InvalidArgumentException("Invalid unmatched row key: {$key}");
            }

            return ['slot' => (int) $parts[1], 'row_index' => (int) $parts[2]];
        }

        $parts = explode(':', $key, 2);

        if (count($parts) !== 2) {
            throw new \InvalidArgumentException("Invalid row key: {$key}");
        }

        return ['slot' => (int) $parts[0], 'row_index' => (int) $parts[1]];
    }

    /**
     * @param  list<array<string, mixed>>  $estimates
     * @param  list<array{slot: int, gold_index: ?int, predicted_index: ?int, rule: ?string}>  $matches
     * @return array<int, array<string, mixed>>
     */
    public function flattenPassport(array $estimates, array $matches, bool $forGold): array
    {
        $slotByIndex = $this->slotByOriginalIndex($matches, $forGold);
        $flat = [];

        foreach ($estimates as $estimateIndex => $estimate) {
            $slot = $slotByIndex[$estimateIndex] ?? null;

            if ($slot === null) {
                continue;
            }

            $passport = (array) ($estimate['passport'] ?? []);

            $flat[$slot] = [
                'estimate_number' => $estimate['estimate_number'] ?? null,
                'currency' => $estimate['currency'] ?? null,
                'base_year' => $estimate['base_year'] ?? null,
                'price_level' => $estimate['price_level'] ?? null,
                'regulatory_base' => $estimate['regulatory_base'] ?? null,
                'calc_method' => $estimate['calc_method'] ?? null,
                'labor_hours_workers' => $estimate['labor_hours_workers'] ?? null,
                'labor_hours_machinists' => $estimate['labor_hours_machinists'] ?? null,
                'document_number' => $estimate['document_number'] ?? null,
                'document_date' => $estimate['document_date'] ?? null,
                'period_start' => $estimate['period_start'] ?? null,
                'period_end' => $estimate['period_end'] ?? null,
                'passport.type' => $passport['type'] ?? null,
                'passport.reference' => $passport['reference'] ?? null,
                'passport.target' => $passport['target'] ?? null,
                'passport.address' => $passport['address'] ?? null,
                'passport.generator' => $passport['generator'] ?? null,
                'passport.contract_number' => $passport['contract_number'] ?? null,
                'passport.contract_date' => $passport['contract_date'] ?? null,
            ];
        }

        return $flat;
    }

    /**
     * @param  list<array<string, mixed>>  $estimates
     * @param  list<array{slot: int, gold_index: ?int, predicted_index: ?int, rule: ?string}>  $matches
     * @return array<string, array{estimate_index: int, label: string, value: mixed, kind: mixed, chapter_number: mixed, rate: mixed}>
     */
    public function flattenTotals(array $estimates, array $matches, bool $forGold): array
    {
        $slotByIndex = $this->slotByOriginalIndex($matches, $forGold);
        $flat = [];
        $occurrences = [];

        foreach ($estimates as $estimateIndex => $estimate) {
            $slot = $slotByIndex[$estimateIndex] ?? null;

            if ($slot === null) {
                continue;
            }

            $totals = $estimate['totals'] ?? [];
            $footer = is_array($totals) && is_array($totals['footer'] ?? null) ? array_values($totals['footer']) : [];
            $this->flattenTotalLines(lines: $footer, slot: $slot, flat: $flat, occurrences: $occurrences);
        }

        return $flat;
    }

    public function numbersEqual(string $a, string $b): bool
    {
        $normA = DecimalNormalizer::normalize($a);
        $normB = DecimalNormalizer::normalize($b);

        if ($normA === null || $normB === null) {
            return $this->normalizeText($a) === $this->normalizeText($b);
        }

        // Сохраняем точность исходных величин вплоть до сравнения с границей допуска.
        $diff = (new Number($normA))->sub($normB);

        return $diff->compare('-'.self::TOLERANCE) >= 0 && $diff->compare(self::TOLERANCE) <= 0;
    }

    public function normalizeText(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    public function scalarString(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        throw new \RuntimeException('Метрика ожидает скалярное значение поля.');
    }

    /**
     * @param  list<array<string, mixed>>  $estimates
     * @param  callable(array<string, mixed>): mixed  $extractor
     * @return array<int, ?string>
     */
    private function normalizedKeyMap(array $estimates, callable $extractor): array
    {
        $map = [];

        foreach ($estimates as $index => $estimate) {
            $value = $extractor($estimate);
            $map[$index] = $this->isPresent($value) ? $this->normalizeText($this->scalarString($value)) : null;
        }

        return $map;
    }

    /**
     * @param  list<int>  $unpairedGold
     * @param  list<int>  $unpairedPredicted
     * @param  array<int, ?string>  $goldKeys
     * @param  array<int, ?string>  $predictedKeys
     * @return array{pairs: list<array{0: int, 1: int, 2: string}>, unpairedGold: list<int>, unpairedPredicted: list<int>}
     */
    private function matchByExactKey(array $unpairedGold, array $unpairedPredicted, array $goldKeys, array $predictedKeys, string $rule): array
    {
        $goldCounts = [];

        foreach ($unpairedGold as $goldIndex) {
            $key = $goldKeys[$goldIndex] ?? null;

            if ($key !== null) {
                $goldCounts[$key] = ($goldCounts[$key] ?? 0) + 1;
            }
        }

        $predictedCounts = [];
        $predictedIndexByKey = [];

        foreach ($unpairedPredicted as $predictedIndex) {
            $key = $predictedKeys[$predictedIndex] ?? null;

            if ($key !== null) {
                $predictedCounts[$key] = ($predictedCounts[$key] ?? 0) + 1;
                $predictedIndexByKey[$key] = $predictedIndex;
            }
        }

        $pairs = [];
        $matchedGold = [];
        $matchedPredicted = [];

        foreach ($unpairedGold as $goldIndex) {
            $key = $goldKeys[$goldIndex] ?? null;

            if ($key === null || $goldCounts[$key] !== 1 || ($predictedCounts[$key] ?? 0) !== 1) {
                continue;
            }

            $predictedIndex = $predictedIndexByKey[$key];
            $pairs[] = [$goldIndex, $predictedIndex, $rule];
            $matchedGold[] = $goldIndex;
            $matchedPredicted[] = $predictedIndex;
        }

        return [
            'pairs' => $pairs,
            'unpairedGold' => array_values(array_diff($unpairedGold, $matchedGold)),
            'unpairedPredicted' => array_values(array_diff($unpairedPredicted, $matchedPredicted)),
        ];
    }

    /**
     * @param  list<array{slot: int, gold_index: ?int, predicted_index: ?int, rule: ?string}>  $matches
     * @return array<int, int>
     */
    private function slotByOriginalIndex(array $matches, bool $forGold): array
    {
        $side = $forGold ? 'gold_index' : 'predicted_index';
        $map = [];

        foreach ($matches as $entry) {
            if ($entry[$side] !== null) {
                $map[$entry[$side]] = $entry['slot'];
            }
        }

        return $map;
    }

    /**
     * @param  array<string, int>  $occurrences
     */
    private function occurrenceKey(string $key, array &$occurrences): string
    {
        $occurrence = $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;

        return $occurrence === 1 ? $key : "duplicate:{$occurrence}:{$key}";
    }

    /**
     * @param  list<mixed>  $lines
     * @param  array<string, array{estimate_index: int, label: string, value: mixed, kind: mixed, chapter_number: mixed, rate: mixed}>  $flat
     * @param  array<string, int>  $occurrences
     */
    private function flattenTotalLines(array $lines, int $slot, array &$flat, array &$occurrences): void
    {
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            /** @var array<string, mixed> $line */
            $label = is_string($line['label'] ?? null) ? $line['label'] : '';
            $kind = $line['kind'] ?? null;
            $key = $this->occurrenceKey(
                key: $slot.'::'.$this->normalizeText($label).'::'.$this->scalarString($kind ?? ''),
                occurrences: $occurrences,
            );

            $flat[$key] = [
                'estimate_index' => $slot,
                'label' => $label,
                'value' => $line['value'] ?? null,
                'kind' => $kind,
                'chapter_number' => $line['chapter_number'] ?? null,
                'rate' => $line['rate'] ?? null,
            ];

            $children = $line['children'] ?? [];
            $this->flattenTotalLines(
                lines: is_array($children) ? array_values($children) : [],
                slot: $slot,
                flat: $flat,
                occurrences: $occurrences,
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizedRows(mixed $rawRows): array
    {
        if (! is_array($rawRows)) {
            return [];
        }

        $rows = [];
        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rowIndex = $row['row_index'] ?? null;
            if (! is_int($rowIndex) && ! is_string($rowIndex)) {
                continue;
            }
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function resolvedRowIndex(array $row, int $fallback): int
    {
        $rowIndex = $row['row_index'] ?? $fallback;

        return is_int($rowIndex) || (is_string($rowIndex) && is_numeric($rowIndex)) ? (int) $rowIndex : $fallback;
    }

    /**
     * @param  list<array<string, mixed>>  $goldRows
     * @param  list<array<string, mixed>>  $predictedRows
     * @return list<array{0: int|null, 1: int|null}>
     */
    private function dpAlignSlotRows(array $goldRows, array $predictedRows): array
    {
        $n = count($goldRows);
        $m = count($predictedRows);

        if ($n === 0) {
            $pairs = [];
            for ($j = 0; $j < $m; $j++) {
                $pairs[] = [null, $j];
            }

            return $pairs;
        }

        if ($m === 0) {
            $pairs = [];
            for ($i = 0; $i < $n; $i++) {
                $pairs[] = [$i, null];
            }

            return $pairs;
        }

        $bandRadius = $n * $m > 2_500_000 ? abs($n - $m) + 200 : max($n, $m);
        if (($n + 1) * min($m + 1, 2 * $bandRadius + 1) > 5_000_000) {
            return $this->alignByUniqueAnchors($goldRows, $predictedRows);
        }

        $goldRows = $this->normalizeAlignmentFields($goldRows);
        $predictedRows = $this->normalizeAlignmentFields($predictedRows);
        /** @var array<int, array<int, float>> $dp */
        $dp = [];
        /** @var array<int, string> $choice */
        $choice = []; // One byte per cell: match, skip gold or skip predicted.

        for ($i = 0; $i <= $n; $i++) {
            unset($dp[$i - 2]);
            $dp[$i] = [];
            $choice[$i] = '';
            $jMin = max(0, $i - $bandRadius);
            $jMax = min($m, $i + $bandRadius);

            for ($j = $jMin; $j <= $jMax; $j++) {
                if ($i === 0 && $j === 0) {
                    $dp[0][0] = 0.0;
                    $choice[0] = '0';

                    continue;
                }

                $best = -INF;
                $bestChoice = 0;

                if ($i > 0 && isset($dp[$i - 1][$j])) {
                    $best = $dp[$i - 1][$j];
                    $bestChoice = 2;
                }

                if ($j > 0 && isset($dp[$i][$j - 1]) && $dp[$i][$j - 1] > $best) {
                    $best = $dp[$i][$j - 1];
                    $bestChoice = 3;
                }

                if ($i > 0 && $j > 0 && isset($dp[$i - 1][$j - 1])) {
                    $pairScore = $this->rowPairScore($goldRows[$i - 1], $predictedRows[$j - 1]);
                    if ($pairScore >= 1.0) {
                        $cand = $dp[$i - 1][$j - 1] + $pairScore;
                        if ($cand > $best) {
                            $best = $cand;
                            $bestChoice = 1;
                        }
                    }
                }

                $dp[$i][$j] = $best;
                $choice[$i] .= (string) $bestChoice;
            }
        }

        $aligned = [];
        $i = $n;
        $j = $m;
        while ($i > 0 || $j > 0) {
            $c = (int) $choice[$i][$j - max(0, $i - $bandRadius)];
            if ($c === 1) {
                $aligned[] = [$i - 1, $j - 1];
                $i--;
                $j--;
            } elseif ($c === 2) {
                $aligned[] = [$i - 1, null];
                $i--;
            } else {
                $aligned[] = [null, $j - 1];
                $j--;
            }
        }

        return array_reverse($aligned);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function normalizeAlignmentFields(array $rows): array
    {
        foreach ($rows as $index => $row) {
            foreach (['name', 'code', 'source_position_number', 'row_type', 'unit'] as $field) {
                if ($this->isPresent($row[$field] ?? null)) {
                    $rows[$index][$field] = $this->normalizeText($this->scalarString($row[$field]));
                }
            }
        }

        return $rows;
    }

    /**
     * При слишком широкой полосе подтверждаем только уникальные совпадения
     * в порядке документа. Пропуски и неоднозначные дубли остаются в метрике.
     *
     * @param  list<array<string, mixed>>  $goldRows
     * @param  list<array<string, mixed>>  $predictedRows
     * @return list<array{0: int|null, 1: int|null}>
     */
    private function alignByUniqueAnchors(array $goldRows, array $predictedRows): array
    {
        $gold = $this->uniqueAnchors($goldRows);
        $predicted = $this->uniqueAnchors($predictedRows);
        $pairs = [];
        $i = $j = 0;
        foreach ($gold as $key => $goldIndex) {
            $predictedIndex = $predicted[$key] ?? -1;
            if ($goldIndex < $i || $predictedIndex < $j) {
                continue;
            }
            while ($i < $goldIndex) {
                $pairs[] = [$i++, null];
            }
            while ($j < $predictedIndex) {
                $pairs[] = [null, $j++];
            }
            $pairs[] = [$i++, $j++];
        }
        while ($i < count($goldRows)) {
            $pairs[] = [$i++, null];
        }
        while ($j < count($predictedRows)) {
            $pairs[] = [null, $j++];
        }

        return $pairs;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function uniqueAnchors(array $rows): array
    {
        $anchors = [];
        foreach ($rows as $index => $row) {
            $identity = [];
            foreach (['source_position_number', 'code', 'name'] as $field) {
                $identity[] = $this->normalizeText($this->scalarString($row[$field] ?? ''));
            }
            if ($identity === ['', '', '']) {
                continue;
            }
            $key = json_encode($identity, JSON_THROW_ON_ERROR);
            $anchors[$key] = isset($anchors[$key]) ? -1 : $index;
        }

        return $anchors;
    }

    /**
     * @param  array<string, mixed>  $gold
     * @param  array<string, mixed>  $predicted
     */
    private function rowPairScore(array $gold, array $predicted): float
    {
        $score = 0.0;

        $gName = $this->scalarString($gold['name'] ?? '');
        $pName = $this->scalarString($predicted['name'] ?? '');
        if ($gName !== '' && $pName !== '') {
            if ($gName === $pName) {
                $score += 4.0;
            } else {
                similar_text($gName, $pName, $percent);
                if ($percent >= 60.0) {
                    $score += 1.5;
                }
            }
        }

        $bothCoded = $this->isPresent($gold['code'] ?? null) && $this->isPresent($predicted['code'] ?? null);
        if ($bothCoded && $gold['code'] === $predicted['code']) {
            $score += 2.0;
        }

        if ($this->isPresent($gold['source_position_number'] ?? null) && $this->isPresent($predicted['source_position_number'] ?? null)
            && $gold['source_position_number'] === $predicted['source_position_number']) {
            $score += 1.5;
        }

        // При противоречии и названий, и кодов нужен общий номер позиции в исходнике.
        if ($score === 0.0 && $bothCoded && $gName !== '' && $pName !== '') {
            return 0.0;
        }

        if ($this->isPresent($gold['row_type'] ?? null) && $this->isPresent($predicted['row_type'] ?? null)
            && $gold['row_type'] === $predicted['row_type']) {
            $score += 1.0;
        }

        if ($this->isPresent($gold['unit'] ?? null) && $this->isPresent($predicted['unit'] ?? null)
            && $gold['unit'] === $predicted['unit']) {
            $score += 0.5;
        }

        if ($this->isPresent($gold['quantity'] ?? null) && $this->isPresent($predicted['quantity'] ?? null)
            && $this->valuesMatch($gold['quantity'], $predicted['quantity'], true)) {
            $score += 1.0;
        }

        if ($this->isPresent($gold['total_price_curr'] ?? null) && $this->isPresent($predicted['total_price_curr'] ?? null)
            && $this->valuesMatch($gold['total_price_curr'], $predicted['total_price_curr'], true)) {
            $score += 1.0;
        }

        if (isset($gold['row_index'], $predicted['row_index'])
            && $this->scalarString($gold['row_index']) === $this->scalarString($predicted['row_index'])) {
            $score += 0.25;
        }

        return $score;
    }
}
