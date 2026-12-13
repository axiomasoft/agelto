<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 */
final readonly class AttachedSliceMerger
{
    /**
     * @param  list<string>  $payloads
     * @param  list<string>  $plan
     * @return array{
     *     canonical_json: string,
     *     slice_receipts: non-empty-list<array{
     *         slice_index: int,
     *         estimate_ordinal: ?int,
     *         target_start_page: ?int,
     *         target_end_page: ?int,
     *         slice_start_page: ?int,
     *         slice_end_page: ?int,
     *         context_lead_pages: ?int,
     *         physical_call_id: string,
     *         remote_job_id: string,
     *         output_hash: string
     *     }>,
     *     row_provenance: array<int|string, array<int|string, int>>,
     *     total_provenance: array<int|string, array<int|string, int>>
     * }
     */
    public function merge(
        array $payloads,
        array $plan,
        string $expectedSourceHash,
        ?ExtractionArithmeticPolicy $arithmetic = null,
    ): array {
        $expected = [];
        foreach ($plan as $input) {
            $work = CanonicalJson::decodeAssocObject($input);
            $index = $work['slice_index'] ?? null;
            if (! is_int($index) || $index < 0 || isset($expected[$index])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $expected[$index] = $work;
        }
        $decodedSlices = [];
        foreach ($payloads as $rawSlice) {
            $slice = CanonicalJson::decodeAssocObject($rawSlice);
            if (($slice['source_hash'] ?? null) !== $expectedSourceHash
                || ! is_int($slice['slice_index'] ?? null)
                || ! is_string($slice['canonical_json'] ?? null)) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $sliceIndex = $slice['slice_index'];
            if (isset($decodedSlices[$sliceIndex]) || ! isset($expected[$sliceIndex])
                // Older checkpoints only carry the hash of the raw wire response.
                || (array_key_exists('canonical_hash', $slice) && hash('sha256', $slice['canonical_json']) !== $slice['canonical_hash'])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            foreach (['target_start_page', 'target_end_page', 'slice_start_page', 'slice_end_page', 'context_lead_pages', 'estimate_ordinal'] as $field) {
                if (($slice[$field] ?? null) !== ($expected[$sliceIndex][$field] ?? null)) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
            }
            $decodedSlices[$sliceIndex] = $slice;
        }
        if ($decodedSlices === [] || count($expected) !== count($decodedSlices)) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        ksort($decodedSlices, SORT_NUMERIC);

        /** @var array<int, AttachedEstimate> $byOrdinal */
        $byOrdinal = [];
        /** @var array<int, array<string, int>> $seenRowCoords */
        $seenRowCoords = [];
        /** @var array<int, list<int>> $rowSliceIndices */
        $rowSliceIndices = [];
        /** @var array<int, array<string, int>> $totalSliceIndices */
        $totalSliceIndices = [];
        $orderedReceipts = [];
        $seenTotals = [];
        $seenCalls = [];
        $previousEnd = 0;

        foreach ($decodedSlices as $sliceIndex => $slice) {
            $start = $slice['target_start_page'] ?? null;
            $end = $slice['target_end_page'] ?? null;
            $from = $slice['slice_start_page'] ?? null;
            if (! is_string($slice['physical_call_id'] ?? null)
                || ! is_string($slice['remote_job_id'] ?? null)
                || ! is_string($slice['output_hash'] ?? null)
                || ! is_int($start) || ! is_int($end) || ! is_int($from) || $from < 1 || $start < $from
                || $end < $start || $end !== ($slice['slice_end_page'] ?? null)
                || ($slice['context_lead_pages'] ?? null) !== $start - $from
                || $sliceIndex !== count($orderedReceipts) || $start !== $previousEnd + 1
                || isset($seenCalls[$slice['physical_call_id']])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $previousEnd = $end;
            $seenCalls[$slice['physical_call_id']] = true;
            /** @var ?int $sliceEstimateOrdinal */
            $sliceEstimateOrdinal = is_int($slice['estimate_ordinal'] ?? null) ? $slice['estimate_ordinal'] : null;
            $orderedReceipts[] = [
                'slice_index' => $sliceIndex,
                'estimate_ordinal' => $sliceEstimateOrdinal,
                'target_start_page' => $start,
                'target_end_page' => $end,
                'slice_start_page' => $from,
                'slice_end_page' => $end,
                'context_lead_pages' => $start - $from,
                'physical_call_id' => $slice['physical_call_id'],
                'remote_job_id' => $slice['remote_job_id'],
                'output_hash' => $slice['output_hash'],
            ];

            $doc = CanonicalJson::decodeAssocObject($slice['canonical_json']);
            if (! is_array($doc['estimates'] ?? null) || $doc['estimates'] === [] || ! array_is_list($doc['estimates'])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            /** @var non-empty-list<AttachedEstimate> $estimates */
            $estimates = $doc['estimates'];
            if ($sliceEstimateOrdinal !== null && count($estimates) !== 1) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            foreach ($estimates as $estimate) {
                $rawOrdinal = (int) $estimate['ordinal'];
                if ($sliceEstimateOrdinal !== null) {
                    if ($rawOrdinal !== 1 && $rawOrdinal !== $sliceEstimateOrdinal) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $ordinal = $sliceEstimateOrdinal;
                } else {
                    $ordinal = $rawOrdinal;
                }

                $prefix = "s{$sliceIndex}_";
                foreach ($estimate['rows'] as $row) {
                    [$page, $key] = $this->coordinate($row['source_location']);
                    if ($page < $from || $page > $end || ($page < $start && ! isset($seenRowCoords[$ordinal][$key]))) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                }
                $prefixedTotals = [];
                $ids = [];
                foreach ($estimate['totals'] as $node) {
                    [$page, $key] = $this->coordinate($node['source_location']);
                    if ($page < $from || $page > $end || ($page < $start && ! isset($seenTotals[$ordinal][$key]))) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $seenTotals[$ordinal][$key]['node_id'] ??= $prefix.$node['node_id'];
                    $ids[$node['node_id']] = $seenTotals[$ordinal][$key]['node_id'];
                }
                foreach ($estimate['totals'] as $total) {
                    [, $key] = $this->coordinate($total['source_location']);
                    $prefixedNodeId = $ids[$total['node_id']];
                    $total['node_id'] = $prefixedNodeId;
                    if (is_string($total['parent_id'] ?? null)) {
                        $total['parent_id'] = $ids[$total['parent_id']] ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $signature = CanonicalJson::encode(['source_location' => $key] + $total);
                    if (isset($seenTotals[$ordinal][$key]['signature'])) {
                        if ($seenTotals[$ordinal][$key]['signature'] !== $signature) {
                            throw new PublicationBlocked(BlockedReason::ChunkConflict);
                        }

                        continue;
                    }
                    $seenTotals[$ordinal][$key]['signature'] = $signature;
                    $prefixedTotals[] = $total;
                    $totalSliceIndices[$ordinal][$prefixedNodeId] = $sliceIndex;
                }

                if (! isset($byOrdinal[$ordinal])) {
                    $estimate['ordinal'] = $ordinal;
                    $estimate['totals'] = $prefixedTotals;
                    $keptRows = [];
                    $seenRowCoords[$ordinal] = [];
                    $rowSliceIndices[$ordinal] = [];
                    foreach ($estimate['rows'] as $row) {
                        $coordKey = $this->rowCoordinateKey($row);
                        if (isset($seenRowCoords[$ordinal][$coordKey])) {
                            $existingIdx = $seenRowCoords[$ordinal][$coordKey];
                            $this->assertCompatibleDuplicateRow($keptRows[$existingIdx], $row);
                            $keptRows[$existingIdx] = $this->mergeDuplicateRowFields($keptRows[$existingIdx], $row);

                            continue;
                        }
                        $idx = count($keptRows);
                        $keptRows[] = $row;
                        $seenRowCoords[$ordinal][$coordKey] = $idx;
                        $rowSliceIndices[$ordinal][$idx] = $sliceIndex;
                    }
                    $estimate['rows'] = $keptRows;
                    $byOrdinal[$ordinal] = $estimate;

                    continue;
                }

                $merged = $byOrdinal[$ordinal];
                $incomingIsEmpty = $estimate['rows'] === []
                    && $estimate['totals'] === []
                    && $this->normalizedNonEmpty($estimate['total_amount'] ?? null) === null;
                $mergedIsEmpty = $merged['rows'] === []
                    && $merged['totals'] === []
                    && $this->normalizedNonEmpty($merged['total_amount'] ?? null) === null;
                if ($incomingIsEmpty) {
                    continue;
                }
                if ($mergedIsEmpty) {
                    $estimate['ordinal'] = $ordinal;
                    $estimate['totals'] = $prefixedTotals;
                    $keptRows = [];
                    $seenRowCoords[$ordinal] = [];
                    $rowSliceIndices[$ordinal] = [];
                    foreach ($estimate['rows'] as $row) {
                        $coordKey = $this->rowCoordinateKey($row);
                        if (isset($seenRowCoords[$ordinal][$coordKey])) {
                            $existingIdx = $seenRowCoords[$ordinal][$coordKey];
                            $this->assertCompatibleDuplicateRow($keptRows[$existingIdx], $row);
                            $keptRows[$existingIdx] = $this->mergeDuplicateRowFields($keptRows[$existingIdx], $row);

                            continue;
                        }
                        $idx = count($keptRows);
                        $keptRows[] = $row;
                        $seenRowCoords[$ordinal][$coordKey] = $idx;
                        $rowSliceIndices[$ordinal][$idx] = $sliceIndex;
                    }
                    $estimate['rows'] = $keptRows;
                    $byOrdinal[$ordinal] = $estimate;

                    continue;
                }
                $this->assertCompatibleEstimateIdentity($merged, $estimate);
                if (($merged['estimate_number'] ?? null) === null && isset($estimate['estimate_number'])) {
                    $merged['estimate_number'] = $estimate['estimate_number'];
                }
                if (($merged['source_sheet_name'] ?? null) === null && isset($estimate['source_sheet_name'])) {
                    $merged['source_sheet_name'] = $estimate['source_sheet_name'];
                }
                if (isset($estimate['source_page_start'])) {
                    $merged['source_page_start'] = isset($merged['source_page_start'])
                        ? min((int) $merged['source_page_start'], (int) $estimate['source_page_start'])
                        : (int) $estimate['source_page_start'];
                }
                if (isset($estimate['source_page_end'])) {
                    $merged['source_page_end'] = isset($merged['source_page_end'])
                        ? max((int) $merged['source_page_end'], (int) $estimate['source_page_end'])
                        : (int) $estimate['source_page_end'];
                }
                if (isset($estimate['total_amount'])) {
                    if (isset($merged['total_amount']) && is_numeric($merged['total_amount']) && is_numeric($estimate['total_amount'])
                        && bccomp($merged['total_amount'], $estimate['total_amount'], 2) !== 0) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $merged['total_amount'] = $estimate['total_amount'];
                }
                if (isset($estimate['passport'])) {
                    $mergedPassport = $merged['passport'] ?? [];
                    foreach ($estimate['passport'] as $k => $v) {
                        if (! array_key_exists($k, $mergedPassport) || $mergedPassport[$k] === null) {
                            $mergedPassport[$k] = $v;
                        }
                    }
                    /** @var AttachedEstimate $merged */
                    $merged = [...$merged, 'passport' => $mergedPassport];
                }
                foreach ($estimate['rows'] as $row) {
                    $coordKey = $this->rowCoordinateKey($row);
                    if (isset($seenRowCoords[$ordinal][$coordKey])) {
                        $existingIdx = $seenRowCoords[$ordinal][$coordKey];
                        $this->assertCompatibleDuplicateRow($merged['rows'][$existingIdx], $row);
                        $merged['rows'][$existingIdx] = $this->mergeDuplicateRowFields($merged['rows'][$existingIdx], $row);

                        continue;
                    }
                    $idx = count($merged['rows']);
                    $merged['rows'][] = $row;
                    $seenRowCoords[$ordinal][$coordKey] = $idx;
                    $rowSliceIndices[$ordinal][$idx] = $sliceIndex;
                }
                foreach ($prefixedTotals as $total) {
                    $merged['totals'][] = $total;
                }
                $byOrdinal[$ordinal] = $merged;
            }
        }

        ksort($byOrdinal, SORT_NUMERIC);
        $contract = new AttachedEstimateContract;
        $rowProvenance = [];
        $totalProvenance = [];
        $hasNonEmptyEstimate = false;
        foreach ($byOrdinal as $ordinal => &$est) {
            $est['ordinal'] = $ordinal;
            $nextIndex = 1;
            $rowMap = [];
            foreach ($est['rows'] as $idx => &$row) {
                $assignedIndex = $nextIndex++;
                $row['row_index'] = $assignedIndex;
                $rowMap[(string) $assignedIndex] = $rowSliceIndices[$ordinal][$idx] ?? $orderedReceipts[0]['slice_index'];
            }
            unset($row);
            $rowProvenance[(string) $ordinal] = $rowMap;
            $totalMap = [];
            foreach ($est['totals'] as $node) {
                $totalMap[$node['node_id']] = $totalSliceIndices[$ordinal][$node['node_id']] ?? $orderedReceipts[0]['slice_index'];
            }
            $totalProvenance[(string) $ordinal] = $totalMap;

            if ($est['rows'] !== [] || $est['totals'] !== [] || $this->normalizedNonEmpty($est['total_amount'] ?? null) !== null) {
                $hasNonEmptyEstimate = true;
            }

            try {
                $contract->validateEstimateTotals($est, $arithmetic, validateArithmetic: false);
            } catch (\InvalidArgumentException) {
                throw new PublicationBlocked(BlockedReason::SemanticReviewRequired);
            }
        }
        unset($est);

        if (! $hasNonEmptyEstimate) {
            throw new PublicationBlocked(BlockedReason::SemanticReviewRequired);
        }

        return [
            'canonical_json' => CanonicalJson::encode(['estimates' => array_values($byOrdinal)]),
            'slice_receipts' => $orderedReceipts,
            'row_provenance' => $rowProvenance,
            'total_provenance' => $totalProvenance,
        ];
    }

    /**
     * @param  AttachedEstimate  $existing
     * @param  AttachedEstimate  $incoming
     */
    private function assertCompatibleEstimateIdentity(array $existing, array $incoming): void
    {
        if ($existing['currency'] !== $incoming['currency']) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        foreach (['estimate_number', 'source_sheet_name'] as $field) {
            $left = $this->normalizedNonEmpty($existing[$field] ?? null);
            $right = $this->normalizedNonEmpty($incoming[$field] ?? null);
            if ($left !== null && $right !== null && $left !== $right) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }

        $leftPassport = $existing['passport'] ?? [];
        $rightPassport = $incoming['passport'] ?? [];
        foreach (['estimate_guid', 'document_number', 'estimate_type'] as $field) {
            $left = $this->normalizedNonEmpty($leftPassport[$field] ?? null);
            $right = $this->normalizedNonEmpty($rightPassport[$field] ?? null);
            if ($left !== null && $right !== null && $left !== $right) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }
    }

    /** @param AttachedRow $row */
    private function rowCoordinateKey(array $row): string
    {
        return $this->coordinate($row['source_location'])[1];
    }

    /** @return array{int, string} */
    public function coordinate(string $location): array
    {
        if (preg_match('/^(?:page|p|стр\.?)\s*:?\s*(\d{1,9})[\s,:]+(?:line|row|строка)\s*:?\s*(\d{1,9})$/iuD', trim($location), $m) !== 1
            || (int) $m[1] < 1 || (int) $m[2] < 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $page = (int) $m[1];

        return [$page, $page.':'.(int) $m[2]];
    }

    /**
     * @param  AttachedRow  $existing
     * @param  AttachedRow  $incoming
     */
    private function assertCompatibleDuplicateRow(array $existing, array $incoming): void
    {
        if ($existing['row_type'] !== $incoming['row_type'] || trim((string) $existing['name']) !== trim((string) $incoming['name'])) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        foreach (['source_position_number', 'code', 'unit', 'index_code', 'work_type_name', 'vor_formula', 'vor_project_link'] as $stringField) {
            $left = $this->normalizedNonEmpty($existing[$stringField] ?? null);
            $right = $this->normalizedNonEmpty($incoming[$stringField] ?? null);
            if ($left !== null && $right !== null && $left !== $right) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }

        foreach (['quantity' => 7, 'unit_price_base' => 6, 'unit_price_curr' => 6, 'index_value' => 7, 'nr_coeff' => 7, 'sp_coeff' => 7, 'fot_curr' => 2, 'nr_amount' => 2, 'sp_amount' => 2, 'total_price_base' => 2, 'total_price_curr' => 2] as $numField => $scale) {
            $left = $existing[$numField] ?? null;
            $right = $incoming[$numField] ?? null;
            if (is_string($left) && is_string($right) && is_numeric($left) && is_numeric($right)
                && bccomp($left, $right, $scale) !== 0) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }

        if (isset($existing['is_deductible'], $incoming['is_deductible']) && $existing['is_deductible'] !== $incoming['is_deductible']) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        if (isset($existing['resources'], $incoming['resources']) && $existing['resources'] !== [] && $incoming['resources'] !== []
            && CanonicalJson::encode($existing['resources']) !== CanonicalJson::encode($incoming['resources'])) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
    }

    /**
     * @param  AttachedRow  $existing
     * @param  AttachedRow  $incoming
     * @return AttachedRow
     */
    private function mergeDuplicateRowFields(array $existing, array $incoming): array
    {
        foreach (['source_position_number', 'code', 'unit', 'quantity', 'unit_price_base', 'unit_price_curr', 'index_code', 'index_value',
            'total_price_base', 'total_price_curr', 'fot_curr', 'nr_rate_base', 'nr_coeff', 'nr_rate_applied', 'nr_amount',
            'sp_rate_base', 'sp_coeff', 'sp_rate_applied', 'sp_amount', 'work_type_name', 'vor_formula', 'vor_project_link'] as $field) {
            if (($existing[$field] ?? null) === null && isset($incoming[$field])) {
                $existing[$field] = $incoming[$field];
            }
        }
        if (($existing['nr_table_item'] ?? null) === null && isset($incoming['nr_table_item'])) {
            $existing['nr_table_item'] = $incoming['nr_table_item'];
        }
        if (($existing['equipment_costs'] ?? null) === null && isset($incoming['equipment_costs'])) {
            $existing['equipment_costs'] = $incoming['equipment_costs'];
        }
        if (($existing['ks3_amounts'] ?? null) === null && isset($incoming['ks3_amounts'])) {
            $existing['ks3_amounts'] = $incoming['ks3_amounts'];
        }
        if (($existing['quality'] ?? null) === null && isset($incoming['quality'])) {
            $existing['quality'] = $incoming['quality'];
        }
        if (($existing['modifiers'] ?? []) === [] && ($incoming['modifiers'] ?? []) !== []) {
            $existing['modifiers'] = $incoming['modifiers'];
        }
        if (($existing['resources'] ?? []) === [] && ($incoming['resources'] ?? []) !== []) {
            $existing['resources'] = $incoming['resources'];
        }

        return $existing;
    }

    private function normalizedNonEmpty(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
