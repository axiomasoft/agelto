<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Enums\Llm\ProviderReceiptState;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Legacy\StoredDocumentSlices;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type AttachedResult from AttachedEstimateContract */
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
        if (! $run->recipe->supportsLegacyAttachment()) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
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
                    'needs_review' => $result->needsReview,
                    'branch_reason' => $result->branchReason,
                    'second_opinion' => $result->secondOpinion,
                ], static fn (mixed $v): bool => $v !== null),
            );
            if ($inserted !== 1) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            if (($active = $this->requests->active($link->workId)) !== null) {
                $this->requests->consumeLocked($link->workId, $active->physicalCallId);
            }

            return new PublicationInput($run->id, $input->recipeHash, $run->generation);
        }

        if ($input->repairKey !== null) {
            $this->storeRepairedSlice($run, $input, $result);
            if (($active = $this->requests->active($link->workId)) !== null) {
                $this->requests->consumeLocked($link->workId, $active->physicalCallId);
            }

            return new PublicationInput($run->id, $input->recipeHash, $run->generation, $input->repairKey);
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
                'canonical_hash' => hash('sha256', $result->canonicalJson),
            ]),
            stateKey: sprintf('slice:%06d', $input->sliceIndex),
            ttlDays: null,
        );
        $this->requests->consumeLocked($link->workId, $physical);

        $pending = LedgerRow::one(
            "SELECT count(*) AS count FROM prc_process_work
             WHERE analysis_run_id=? AND stage='".StageCode::Extraction->value."' AND id<>? AND state<>'".WorkState::Succeeded->value."'",
            [$run->id->value, $link->workId->value->value],
        )?->int('count') ?? 0;
        if ($pending > 0) {
            return null;
        }

        $rows = $this->runStates->listRunStatePayloads($run->id->value, self::SLICE_NAMESPACE);
        if ($rows === []) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        $plan = LedgerRow::all(
            "SELECT input_payload::text AS payload FROM prc_process_work
             WHERE analysis_run_id=? AND stage='".StageCode::Extraction->value."' AND input_payload->>'slice_index' IS NOT NULL",
            [$run->id->value],
        );
        $merged = (new StoredDocumentSlices)->restore(
            $rows,
            array_map(static fn (LedgerRow $row): string => $row->string('payload'), $plan),
            $result->sourceHash->hex,
            $run->recipe->arithmetic,
        );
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

        return new PublicationInput($run->id, $input->recipeHash, $run->generation);
    }

    public function originalSlice(DocumentExtractionInput $input): string
    {
        $raw = $this->runStates->getRunState($input->analysisRunId->value, self::SLICE_NAMESPACE, sprintf('slice:%06d', $input->sliceIndex));
        $slice = CanonicalJson::decodeAssocObject($raw ?? throw new PublicationBlocked(BlockedReason::ChunkConflict));
        $json = $slice['canonical_json'] ?? null;
        if (! is_string($json) || ($slice['canonical_hash'] ?? null) !== hash('sha256', $json)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return $json;
    }

    private function storeRepairedSlice(AnalysisRunSnapshot $run, DocumentExtractionInput $input, DocumentExtractionCompleted $result): void
    {
        $payload = (new AssembledRepairRepository)->payload($input);
        $rows = $this->runStates->listRunStatePayloads($run->id->value, self::SLICE_NAMESPACE);
        $plan = LedgerRow::all(
            "SELECT input_payload::text AS payload FROM prc_process_work WHERE analysis_run_id=? AND stage='".StageCode::Extraction->value."'
             AND input_payload->>'slice_index' IS NOT NULL AND input_payload->>'repair_key' IS NULL",
            [$run->id->value],
        );
        $original = $this->originalSlice($input);
        $index = $input->sliceIndex ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
        $base = CanonicalJson::decodeAssocObject($rows[$index] ?? throw new PublicationBlocked(BlockedReason::ChunkConflict));
        if (($base['canonical_json'] ?? null) !== $original || $result->reaskAttempts !== 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        try {
            $before = CanonicalJson::decodeAssocObject($original)['estimates'] ?? null;
            $after = CanonicalJson::decodeAssocObject($result->canonicalJson)['estimates'] ?? null;
            if (! is_array($before) || ! is_array($after) || count($before) !== count($after) || $original === $result->canonicalJson) {
                throw new \InvalidArgumentException('Repair did not produce a bounded revision.');
            }
            foreach ($before as $position => $estimate) {
                if (! AssembledRepairGuard::preservesOutsidePages(CanonicalJson::encode($estimate), CanonicalJson::encode($after[$position] ?? null), $payload)) {
                    throw new \InvalidArgumentException('Repair changed another page.');
                }
            }
            $rows[$index] = CanonicalJson::encode([...$base,
                'physical_call_id' => $result->physicalCallId->value, 'remote_job_id' => $result->remoteJobId->value,
                'canonical_json' => $result->canonicalJson, 'canonical_hash' => hash('sha256', $result->canonicalJson),
                'output_hash' => $result->outputHash->hex,
            ]);
            $merged = (new StoredDocumentSlices)->restore($rows, array_map(static fn (LedgerRow $row): string => $row->string('payload'), $plan),
                $result->sourceHash->hex, $run->recipe->arithmetic);
            /** @var AttachedResult $document */
            $document = CanonicalJson::decodeAssocObject($merged['canonical_json']);
            foreach ($document['estimates'] as $estimate) {
                if ((new AttachedEstimateContract)->verifyEstimate($estimate, $run->recipe->arithmetic)->hasMonetaryDiscrepancy()) {
                    throw new \InvalidArgumentException('Unresolved discrepancy.');
                }
            }
            $revision = [
                'canonical_json' => $merged['canonical_json'], 'hash' => hash('sha256', $merged['canonical_json']),
                'summary' => [
                    'slice_receipts' => $merged['slice_receipts'], 'row_provenance' => $merged['row_provenance'],
                    'total_provenance' => $merged['total_provenance'], 'reask_attempts' => 1, 'reask_reason' => 'repair_succeeded',
                    'cumulative_reask_cost_usd' => $result->cumulativeReaskCostUsd,
                ],
            ];
        } catch (PublicationBlocked|\InvalidArgumentException|\JsonException) {
            $revision = ['summary' => ['reask_attempts' => 1, 'reask_reason' => 'repair_response_invalid']];
        }
        if (! $this->runStates->insertRunStateIfAbsent($run->id->value, 'attached_repair_revision', CanonicalJson::encode($revision), ttlDays: null)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
    }

    private function isVerifiedCompletedCall(
        string $physical,
        string $runId,
        string $recipeHashHex,
        string $sourceHashHex,
        string $remoteJobId,
    ): bool {
        $asyncCompleted = AsyncOperationStatus::Completed->value;
        $receiptOutcomeSuccess = ReceiptOutcome::Success->value;
        $receiptStateVerified = ProviderReceiptState::Verified->value;

        return LedgerRow::one(
            "SELECT 1 AS ok
             FROM prc_analysis_runs r
             JOIN prc_document_versions v ON v.id=r.document_version_id
             JOIN prc_document_blobs b ON b.id=v.blob_id
             JOIN llm_provider_calls c ON c.physical_call_id=?
             JOIN llm_async_operations a ON a.physical_call_id=c.physical_call_id
             WHERE r.id=? AND r.recipe_hash=decode(?,'hex') AND b.content_hash=decode(?,'hex')
               AND c.receipt_state='{$receiptStateVerified}' AND c.outcome='{$receiptOutcomeSuccess}' AND a.remote_job_id=? AND a.remote_status='{$asyncCompleted}'",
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
        $asyncCompleted = AsyncOperationStatus::Completed->value;
        $receiptOutcomeSuccess = ReceiptOutcome::Success->value;
        $receiptStateVerified = ProviderReceiptState::Verified->value;

        return DB::affectingStatement("INSERT INTO prc_analysis_document_results(analysis_run_id,recipe_hash,physical_call_id,
            remote_job_id,source_blob_sha256,output_hash,canonical_payload,canonical_payload_schema_version,validation_summary)
            SELECT r.id,r.recipe_hash,c.physical_call_id,a.remote_job_id,b.content_hash,decode(?,'hex'),?::jsonb,1,?::jsonb
            FROM prc_analysis_runs r JOIN prc_document_versions v ON v.id=r.document_version_id
            JOIN prc_document_blobs b ON b.id=v.blob_id JOIN llm_provider_calls c ON c.physical_call_id=?
            JOIN llm_async_operations a ON a.physical_call_id=c.physical_call_id
            WHERE r.id=? AND r.recipe_hash=decode(?,'hex') AND b.content_hash=decode(?,'hex')
              AND c.receipt_state='{$receiptStateVerified}' AND c.outcome='{$receiptOutcomeSuccess}' AND a.remote_job_id=? AND a.remote_status='{$asyncCompleted}'",
            [$outputHashHex, $canonicalJson, CanonicalJson::encode($validationSummary),
                $physicalCallId, $runId, $recipeHashHex, $sourceHashHex, $remoteJobId]);
    }

    public function get(AnalysisRunSnapshot $run): LedgerRow
    {
        return LedgerRow::one("SELECT COALESCE(s.payload->>'canonical_json',d.canonical_payload::text) AS canonical_payload,
            (d.validation_summary || COALESCE(s.payload->'summary','{}'::jsonb))::text AS validation_summary, d.remote_job_id,
            encode(d.source_blob_sha256,'hex') AS source_hash, COALESCE(s.payload->>'hash',encode(d.output_hash,'hex')) AS output_hash
            FROM prc_analysis_document_results d LEFT JOIN prc_analysis_run_states s ON s.analysis_run_id=d.analysis_run_id
                AND s.namespace='attached_repair_revision' AND s.state_key='' AND s.locked
            WHERE d.analysis_run_id=? AND recipe_hash=decode(?,'hex') AND canonical_payload_schema_version=1", [$run->id->value, $run->recipe->hash->hex])
            ?? throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
    }
}
