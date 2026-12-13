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

        usort($candidates, static fn (array $a, array $b): int => bccomp($a['total_amount'], $b['total_amount'], 4));
        // Разрыв больше допуска отделяет независимые группы. Внутри группы по-прежнему
        // проверяем каждую пару с каноном, поскольку совпадение сумм нетранзитивно.
        $groupById = [];
        $group = 0;
        foreach ($candidates as $i => $candidate) {
            if ($i > 0 && ! self::amountsMatch($candidate, $candidates[$i - 1])) {
                $group++;
            }
            $groupById[$candidate['id']] = $group;
        }

        $fingerprints = $unnumbered ? $this->loadFingerprints($this->comparableIds($candidates)) : [];
        usort($candidates, static fn (array $a, array $b): int => ($a['priority'] <=> $b['priority']) ?: ($a['id'] <=> $b['id']));

        /** @var array<int, list<EstimateCandidate>> $anchors */
        $anchors = [];
        $duplicates = [];
        foreach ($candidates as $candidate) {
            $id = $candidate['id'];
            if ($unnumbered && ! isset($fingerprints[$id])) {
                continue;
            }

            $group = $groupById[$id];
            foreach ($anchors[$group] ?? [] as $anchor) {
                if (! self::amountsMatch($candidate, $anchor) || ! self::rowsMatchAcrossDocuments($candidate, $anchor)) {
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

            while (! self::amountsMatch($candidate, $candidates[$left])) {
                $left++;
            }
            for ($i = $left; isset($candidates[$i]) && self::amountsMatch($candidate, $candidates[$i]); $i++) {
                $other = $candidates[$i];
                if (self::rowsMatchAcrossDocuments($candidate, $other)) {
                    $ids[$candidate['id']] = true;
                    $ids[$other['id']] = true;
                    break;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  EstimateCandidate  $a
     * @param  EstimateCandidate  $b
     */
    private static function amountsMatch(array $a, array $b): bool
    {
        $diff = bcsub($a['total_amount'], $b['total_amount'], 4);

        return bccomp($diff, '-0.0500', 4) >= 0 && bccomp($diff, '0.0500', 4) <= 0;
    }

    /**
     * @param  EstimateCandidate  $a
     * @param  EstimateCandidate  $b
     */
    private static function rowsMatchAcrossDocuments(array $a, array $b): bool
    {
        if ($a['document_id'] === $b['document_id']) {
            return false;
        }

        $maxRows = max($a['rows'], $b['rows'], 1);
        $rowRatio = bcdiv((string) abs($a['rows'] - $b['rows']), (string) $maxRows, 6);

        return bccomp($rowRatio, '0.020000', 6) <= 0;
    }

    /**
     * @param  Fingerprint  $a
     * @param  Fingerprint  $b
     */
    private static function fingerprintsMatch(array $a, array $b): bool
    {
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
