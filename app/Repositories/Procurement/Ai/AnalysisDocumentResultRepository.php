<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 */
final readonly class AnalysisDocumentResultRepository
{
    private const string SLICE_NAMESPACE = 'attached_slice_result';

    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisRequestRepository $requests,
        private PipelineRunStateRepository $runStates = new PipelineRunStateRepository,
    ) {}

    public function effectiveInputMode(AnalysisRunSnapshot $run): AnalysisInputMode
    {
        return $this->requests->effectiveInputMode($run);
    }

    public function storeLocked(DocumentExtractionInput $input, DocumentExtractionCompleted $result): ?PublicationInput
    {
        CallerTransaction::require('Attached document extraction finalization');
        LedgerRow::one('SELECT id FROM prc_analysis_runs WHERE id=? FOR UPDATE', [$input->analysisRunId->value]);
        $run = $this->analyses->getRun($input->analysisRunId);
        $physical = $result->physicalCallId->value;
        $link = $this->requests->physicalForInput($physical, $run, $input);
        if ($link === null || $this->requests->effectiveInputMode($run, $link->workId) !== AnalysisInputMode::AttachedDocumentDialogue
            || $run->recipe->hash != $input->recipeHash) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        if (! $this->isVerifiedCompletedCall($physical, $run->id->value, $input->recipeHash->hex, $result->sourceHash->hex, $result->remoteJobId->value)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        if ($input->sliceIndex === null) {
            $inserted = $this->insertCanonicalResult(
                runId: $run->id->value,
                recipeHashHex: $input->recipeHash->hex,
                physicalCallId: $physical,
                remoteJobId: $result->remoteJobId->value,
                sourceHashHex: $result->sourceHash->hex,
                outputHashHex: $result->outputHash->hex,
                canonicalJson: $result->canonicalJson,
                validationSummary: array_filter([
                    'notes' => [AttachedEstimateContract::COVERAGE_NOTE],
                    'reask_attempts' => $result->reaskAttempts,
                    'reask_reason' => $result->reaskReason,
                    'cumulative_reask_cost_usd' => $result->cumulativeReaskCostUsd,
                ], static fn (mixed $v): bool => $v !== null),
            );
            if ($inserted !== 1) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $this->requests->consumeLocked($link->workId, $physical);

            return new PublicationInput($run->id, $input->recipeHash, $run->generation);
        }

        $this->runStates->putRunState(
            runId: $run->id->value,
            namespace: self::SLICE_NAMESPACE,
            payloadJson: CanonicalJson::encode([
                'slice_index' => $input->sliceIndex,
                'estimate_ordinal' => $input->estimateOrdinal,
                'target_start_page' => $input->targetStartPage,
                'target_end_page' => $input->targetEndPage,
                'slice_start_page' => $input->sliceStartPage,
                'slice_end_page' => $input->sliceEndPage,
                'context_lead_pages' => $input->contextLeadPages,
                'physical_call_id' => $physical,
                'remote_job_id' => $result->remoteJobId->value,
                'source_hash' => $result->sourceHash->hex,
                'output_hash' => $result->outputHash->hex,
                'canonical_json' => $result->canonicalJson,
            ]),
            stateKey: sprintf('slice:%06d', $input->sliceIndex),
        );
        $this->requests->consumeLocked($link->workId, $physical);

        $pending = LedgerRow::one(
            "SELECT count(*) AS count FROM prc_process_work
             WHERE analysis_run_id=? AND stage='extraction' AND id<>? AND state<>'succeeded'",
            [$run->id->value, $link->workId->value->value],
        )?->int('count') ?? 0;
        if ($pending > 0) {
            return null;
        }

        $rows = $this->runStates->listRunStatePayloads($run->id->value, self::SLICE_NAMESPACE);
        if ($rows === []) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        $merged = $this->mergeSlicePayloads($rows, $result->sourceHash->hex, $run->recipe->arithmetic);
        foreach ($merged['slice_receipts'] as $sliceReceipt) {
            if (! $this->isVerifiedCompletedCall(
                $sliceReceipt['physical_call_id'],
                $run->id->value,
                $input->recipeHash->hex,
                $result->sourceHash->hex,
                $sliceReceipt['remote_job_id'],
            )) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }
        $anchorReceipt = $merged['slice_receipts'][0];
        $mergedOutputHash = hash('sha256', $merged['canonical_json']);
        $inserted = $this->insertCanonicalResult(
            runId: $run->id->value,
            recipeHashHex: $input->recipeHash->hex,
            physicalCallId: $anchorReceipt['physical_call_id'],
            remoteJobId: $anchorReceipt['remote_job_id'],
            sourceHashHex: $result->sourceHash->hex,
            outputHashHex: $mergedOutputHash,
            canonicalJson: $merged['canonical_json'],
            validationSummary: array_filter([
                'notes' => [AttachedEstimateContract::COVERAGE_NOTE],
                'slice_receipts' => $merged['slice_receipts'],
                'row_provenance' => $merged['row_provenance'],
                'total_provenance' => $merged['total_provenance'],
                'reask_attempts' => $result->reaskAttempts,
                'reask_reason' => $result->reaskReason,
                'cumulative_reask_cost_usd' => $result->cumulativeReaskCostUsd,
            ], static fn (mixed $v): bool => $v !== null),
        );
        if ($inserted !== 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $this->runStates->deleteRunState($run->id->value, self::SLICE_NAMESPACE);

        return new PublicationInput($run->id, $input->recipeHash, $run->generation);
    }

    private function isVerifiedCompletedCall(
        string $physical,
        string $runId,
        string $recipeHashHex,
        string $sourceHashHex,
        string $remoteJobId,
    ): bool {
        return LedgerRow::one(
            "SELECT 1 AS ok
             FROM prc_analysis_runs r
             JOIN prc_document_versions v ON v.id=r.document_version_id
             JOIN prc_document_blobs b ON b.id=v.blob_id
             JOIN llm_provider_calls c ON c.physical_call_id=?
             JOIN llm_async_operations a ON a.physical_call_id=c.physical_call_id
             WHERE r.id=? AND r.recipe_hash=decode(?,'hex') AND b.content_hash=decode(?,'hex')
               AND c.receipt_state='verified' AND c.outcome='success' AND a.remote_job_id=? AND a.remote_status='completed'",
            [$physical, $runId, $recipeHashHex, $sourceHashHex, $remoteJobId],
        ) !== null;
    }

    /** @param array<string, mixed> $validationSummary */
    private function insertCanonicalResult(
        string $runId,
        string $recipeHashHex,
        string $physicalCallId,
        string $remoteJobId,
        string $sourceHashHex,
        string $outputHashHex,
        string $canonicalJson,
        array $validationSummary,
    ): int {
        return DB::affectingStatement("INSERT INTO prc_analysis_document_results(analysis_run_id,recipe_hash,physical_call_id,
            remote_job_id,source_blob_sha256,output_hash,canonical_payload,canonical_payload_schema_version,validation_summary)
            SELECT r.id,r.recipe_hash,c.physical_call_id,a.remote_job_id,b.content_hash,decode(?,'hex'),?::jsonb,1,?::jsonb
            FROM prc_analysis_runs r JOIN prc_document_versions v ON v.id=r.document_version_id
            JOIN prc_document_blobs b ON b.id=v.blob_id JOIN llm_provider_calls c ON c.physical_call_id=?
            JOIN llm_async_operations a ON a.physical_call_id=c.physical_call_id
            WHERE r.id=? AND r.recipe_hash=decode(?,'hex') AND b.content_hash=decode(?,'hex')
              AND c.receipt_state='verified' AND c.outcome='success' AND a.remote_job_id=? AND a.remote_status='completed'",
            [$outputHashHex, $canonicalJson, CanonicalJson::encode($validationSummary),
                $physicalCallId, $runId, $recipeHashHex, $sourceHashHex, $remoteJobId]);
    }

    /**
     * @param  list<string>  $payloads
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
    private function mergeSlicePayloads(
        array $payloads,
        string $expectedSourceHash,
        ?ExtractionArithmeticPolicy $arithmetic = null,
    ): array {
        $decodedSlices = [];
        foreach ($payloads as $rawSlice) {
            $slice = CanonicalJson::decodeAssocObject($rawSlice);
            if (($slice['source_hash'] ?? null) !== $expectedSourceHash
                || ! is_string($slice['canonical_json'] ?? null)
                || ! is_int($slice['slice_index'] ?? null)
                || ! is_string($slice['physical_call_id'] ?? null)
                || ! is_string($slice['remote_job_id'] ?? null)
                || ! is_string($slice['output_hash'] ?? null)) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $sliceIndex = $slice['slice_index'];
            if (isset($decodedSlices[$sliceIndex])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $decodedSlices[$sliceIndex] = $slice;
        }
        if ($decodedSlices === []) {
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

        foreach ($decodedSlices as $sliceIndex => $slice) {
            /** @var ?int $sliceEstimateOrdinal */
            $sliceEstimateOrdinal = is_int($slice['estimate_ordinal'] ?? null) ? $slice['estimate_ordinal'] : null;
            $orderedReceipts[] = [
                'slice_index' => $sliceIndex,
                'estimate_ordinal' => $sliceEstimateOrdinal,
                'target_start_page' => is_int($slice['target_start_page'] ?? null) ? $slice['target_start_page'] : null,
                'target_end_page' => is_int($slice['target_end_page'] ?? null) ? $slice['target_end_page'] : null,
                'slice_start_page' => is_int($slice['slice_start_page'] ?? null) ? $slice['slice_start_page'] : null,
                'slice_end_page' => is_int($slice['slice_end_page'] ?? null) ? $slice['slice_end_page'] : null,
                'context_lead_pages' => is_int($slice['context_lead_pages'] ?? null) ? $slice['context_lead_pages'] : null,
                'physical_call_id' => (string) $slice['physical_call_id'],
                'remote_job_id' => (string) $slice['remote_job_id'],
                'output_hash' => (string) $slice['output_hash'],
            ];

            $doc = CanonicalJson::decodeAssocObject((string) $slice['canonical_json']);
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
                $prefixedTotals = [];
                foreach ($estimate['totals'] as $total) {
                    $prefixedNodeId = $prefix.$total['node_id'];
                    $total['node_id'] = $prefixedNodeId;
                    if (is_string($total['parent_id'] ?? null)) {
                        $total['parent_id'] = $prefix.$total['parent_id'];
                    }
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
        $normLoc = mb_strtolower(trim((string) $row['source_location']));
        $pos = $this->normalizedNonEmpty($row['source_position_number'] ?? null);
        $rowType = (string) $row['row_type'];

        if ($pos !== null) {
            return CanonicalJson::encode(['pos', $rowType, $normLoc, $pos]);
        }

        $isPageOnlyLocation = preg_match('/^(?:p|page:|стр\.?\s*)[0-9]+$/Du', $normLoc) === 1;
        if (! $isPageOnlyLocation) {
            return CanonicalJson::encode(['loc', $rowType, $normLoc]);
        }

        return CanonicalJson::encode(['page', $rowType, $normLoc, mb_strtolower(trim((string) $row['name']))]);
    }

    /**
     * @param  AttachedRow  $existing
     * @param  AttachedRow  $incoming
     */
    private function assertCompatibleDuplicateRow(array $existing, array $incoming): void
    {
        if (trim((string) $existing['name']) !== trim((string) $incoming['name'])) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        foreach (['code', 'unit', 'index_code', 'work_type_name', 'vor_formula', 'vor_project_link'] as $stringField) {
            $left = $this->normalizedNonEmpty($existing[$stringField] ?? null);
            $right = $this->normalizedNonEmpty($incoming[$stringField] ?? null);
            if ($left !== null && $right !== null && $left !== $right) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }

        foreach (['quantity' => 6, 'unit_price_base' => 6, 'unit_price_curr' => 6, 'index_value' => 6, 'total_price_base' => 2, 'total_price_curr' => 2] as $numField => $scale) {
            $left = $existing[$numField] ?? null;
            $right = $incoming[$numField] ?? null;
            if (is_string($left) && is_string($right) && is_numeric($left) && is_numeric($right)
                && ! ExtractionSemanticValidator::withinTolerance($left, $right, '0.00')) {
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
        foreach (['code', 'unit', 'quantity', 'unit_price_base', 'unit_price_curr', 'index_code', 'index_value',
            'total_price_base', 'total_price_curr', 'work_type_name', 'vor_formula', 'vor_project_link',
            'equipment_costs', 'ks3_amounts'] as $field) {
            if (($existing[$field] ?? null) === null && isset($incoming[$field])) {
                $existing[$field] = $incoming[$field];
            }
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

    public function get(AnalysisRunSnapshot $run): LedgerRow
    {
        return LedgerRow::one("SELECT canonical_payload::text, validation_summary::text AS validation_summary, remote_job_id,
            encode(source_blob_sha256,'hex') AS source_hash, encode(output_hash,'hex') AS output_hash
            FROM prc_analysis_document_results
            WHERE analysis_run_id=? AND recipe_hash=decode(?,'hex') AND canonical_payload_schema_version=1", [$run->id->value, $run->recipe->hash->hex])
            ?? throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
    }
}
