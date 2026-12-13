<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Dedup;

use App\Repositories\Procurement\Estimate\Dedup\EstimateSiblingRepository;

/**
 * @phpstan-type EstimateCandidate array{id: int, document_id: int, total_amount: numeric-string, rows: int, priority: int}
 * @phpstan-type Fingerprint array<string, true>
 */
final readonly class EstimateSiblingMatcher
{
    public function __construct(private EstimateSiblingRepository $estimates) {}

    /**
     * Внутри одной валюты и номера сравниваем только с прямыми канонами.
     * Порядок приоритета и ID задаёт победителя при нескольких подходящих канонах.
     *
     * @param  list<EstimateCandidate>  $candidates
     * @return array<int, int> ID дубля → ID канона
     */
    public function match(array $candidates, bool $unnumbered): array
    {
        if (count($candidates) < 2
            || ! array_any($candidates, static fn (array $candidate): bool => $candidate['document_id'] !== $candidates[0]['document_id'])) {
            return [];
        }

        $groupById = [];
        $allWithinTolerance = [];
        $fingerprintIds = [];
        foreach (EstimateComparisonGroup::partition($candidates) as $index => $group) {
            $allWithinTolerance[$index] = $group->allWithinTolerance;
            foreach ($group->candidates as $candidate) {
                $groupById[$candidate['id']] = $index;
            }
            if ($unnumbered) {
                $ids = $group->allWithinTolerance ? array_column($group->candidates, 'id') : $this->comparableIds($group->candidates);
                array_push($fingerprintIds, ...$ids);
            }
        }
        if ($groupById === []) {
            return [];
        }

        $fingerprints = $this->loadFingerprints($fingerprintIds);
        usort($candidates, static fn (array $a, array $b): int => ($a['priority'] <=> $b['priority']) ?: ($a['id'] <=> $b['id']));

        /** @var array<int, list<EstimateCandidate>> $anchors */
        $anchors = [];
        $duplicates = [];
        foreach ($candidates as $candidate) {
            $id = $candidate['id'];
            $group = $groupById[$id] ?? null;
            if ($group === null || ($unnumbered && ! isset($fingerprints[$id]))) {
                continue;
            }

            if (! $unnumbered && $allWithinTolerance[$group]) {
                // Все остальные документы совпадут с первым каноном. Его собственные сметы независимы.
                $first = $anchors[$group][0] ??= $candidate;
                if ($candidate['document_id'] !== $first['document_id']) {
                    $duplicates[$id] = $first['id'];
                }

                continue;
            }

            foreach ($anchors[$group] ?? [] as $anchor) {
                if ($candidate['document_id'] === $anchor['document_id']) {
                    continue;
                }
                if (! $allWithinTolerance[$group]
                    && (! EstimateComparisonGroup::amountsMatch($candidate, $anchor) || ! EstimateComparisonGroup::rowsMatch($candidate, $anchor))) {
                    continue;
                }
                if ($unnumbered && ! self::fingerprintsMatch($fingerprints[$id], $fingerprints[$anchor['id']])) {
                    continue;
                }

                $duplicates[$id] = $anchor['id'];

                continue 2;
            }
            $anchors[$group][] = $candidate;
        }

        return $duplicates;
    }

    /**
     * Окно по отсортированным суммам отсекает сметы без возможной пары до чтения разделов и позиций.
     * Каждой смете достаточно найти одного соседа. Поиск канона идёт отдельно по приоритету.
     *
     * @param  list<EstimateCandidate>  $candidates
     * @return list<int>
     */
    private function comparableIds(array $candidates): array
    {
        $ids = [];
        $left = 0;
        foreach ($candidates as $candidate) {
            if (isset($ids[$candidate['id']])) {
                continue;
            }

            while (! EstimateComparisonGroup::amountsMatch($candidate, $candidates[$left])) {
                $left++;
            }
            for ($i = $left; isset($candidates[$i]) && EstimateComparisonGroup::amountsMatch($candidate, $candidates[$i]); $i++) {
                $other = $candidates[$i];
                if ($candidate['document_id'] !== $other['document_id'] && EstimateComparisonGroup::rowsMatch($candidate, $other)) {
                    $ids[$candidate['id']] = true;
                    $ids[$other['id']] = true;
                    break;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  Fingerprint  $a
     * @param  Fingerprint  $b
     */
    private static function fingerprintsMatch(array $a, array $b): bool
    {
        if (10 * min(count($a), count($b)) < 7 * max(count($a), count($b))) {
            return false;
        }

        $intersection = count(array_intersect_key($a, $b));
        $union = count($a) + count($b) - $intersection;

        return 10 * $intersection >= 7 * $union;
    }

    /**
     * @param  list<int>  $estimateIds
     * @return array<int, Fingerprint>
     */
    private function loadFingerprints(array $estimateIds): array
    {
        /** @var array<int, Fingerprint> $tokens */
        $tokens = [];
        foreach ($this->estimates->fingerprintRows($estimateIds) as $row) {
            $id = $row->int('estimate_id');
            $title = $row->nullableString('title');
            if ($title !== null) {
                $norm = mb_strtolower(trim($title), 'UTF-8');
                if ($norm !== '') {
                    $tokens[$id]['s:'.$norm] = true;
                }

                continue;
            }

            $code = mb_strtolower(trim($row->nullableString('code') ?? ''), 'UTF-8');
            if ($code !== '') {
                $tokens[$id]['c:'.$code] = true;

                continue;
            }
            $name = mb_strtolower(trim($row->string('name')), 'UTF-8');
            if ($name !== '') {
                $tokens[$id]['n:'.mb_substr($name, 0, 64, 'UTF-8')] = true;
            }
        }

        return $tokens;
    }
}
