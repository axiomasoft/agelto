<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;
use ControLlm\Application\Schema\CanonicalJson;

final class ExtractionStageCodec implements StagePayloadCodec
{
    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new ExtractionProgress;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if ($checkpoint instanceof AttachedDocumentUpload) {
            return $this->encodeAttachment($checkpoint);
        }
        if (! $checkpoint instanceof ExtractionProgress) {
            throw new \InvalidArgumentException('Unexpected extraction checkpoint.');
        }

        $payload = [
            'progress' => $checkpoint->checkpoint === null ? null : json_decode($checkpoint->checkpoint->json(), flags: JSON_THROW_ON_ERROR),
            'depths' => (object) $checkpoint->depths,
            'reasks' => (object) $checkpoint->reasks,
            'blocked' => $checkpoint->blocked?->value,
        ];
        if ($checkpoint->geminiContinuation !== null) {
            $payload['gemini_continuation'] = $checkpoint->geminiContinuation;
        }
        // До первого ремонта уже могут быть учтены платные части одного окна.
        $v5 = $checkpoint->calls > 0 || $checkpoint->local
            || ($checkpoint->checkpoint->pending[0] ?? null) instanceof PositionRange;
        if (! $v5 && $checkpoint->repairAttempts === 0 && $checkpoint->repairReason === null
            && $checkpoint->repairPayload === null && $checkpoint->pendingFallbackChunkJson === null
            && $checkpoint->primaryCostUsd === '0.00000000' && $checkpoint->cumulativeRepairCostUsd === '0.00000000') {
            return new VersionedPayload(CanonicalJson::encode($payload), 1);
        }

        return new VersionedPayload(CanonicalJson::encode([
            ...$payload,
            ...($v5 ? ['calls' => $checkpoint->calls] : []),
            'repair_attempts' => $checkpoint->repairAttempts,
            'primary_cost_usd' => $checkpoint->primaryCostUsd,
            'cumulative_repair_cost_usd' => $checkpoint->cumulativeRepairCostUsd,
            'repair_reason' => $checkpoint->repairReason,
            'repair_payload' => $checkpoint->repairPayload,
            'pending_fallback_chunk_json' => $checkpoint->pendingFallbackChunkJson,
        ]), $v5 ? 5 : 4);
    }

    private function encodeAttachment(AttachedDocumentUpload $checkpoint): VersionedPayload
    {
        $payload = ['file_id' => $checkpoint->fileId->value, 'source_hash' => $checkpoint->sourceHash->hex];
        if ($checkpoint->sliceIndex !== null) {
            $payload += [
                'slice_index' => $checkpoint->sliceIndex,
                'target_start_page' => $checkpoint->targetStartPage,
                'target_end_page' => $checkpoint->targetEndPage,
                'slice_start_page' => $checkpoint->sliceStartPage,
                'slice_end_page' => $checkpoint->sliceEndPage,
                'context_lead_pages' => $checkpoint->contextLeadPages,
                'slice_bytes' => $checkpoint->sliceBytes,
                'uploaded_hash' => $checkpoint->uploadedHash?->hex,
                ...($checkpoint->estimateOrdinal !== null ? ['estimate_ordinal' => $checkpoint->estimateOrdinal] : []),
            ];
        }
        if ($checkpoint->reaskCount === 0 && $checkpoint->previousJobId === null
            && $checkpoint->pendingCanonicalJson === null && $checkpoint->pendingRepairPayload === null
            && $checkpoint->escalationMode === null
            && $checkpoint->primaryCostUsd === '0.00000000' && $checkpoint->cumulativeReaskCostUsd === '0.00000000') {
            return new VersionedPayload(CanonicalJson::encode($payload), 2);
        }

        return new VersionedPayload(CanonicalJson::encode([
            ...$payload,
            'reask_count' => $checkpoint->reaskCount,
            'primary_cost_usd' => $checkpoint->primaryCostUsd,
            'cumulative_reask_cost_usd' => $checkpoint->cumulativeReaskCostUsd,
            'previous_job_id' => $checkpoint->previousJobId,
            'pending_canonical_json' => $checkpoint->pendingCanonicalJson,
            'pending_repair_payload' => $checkpoint->pendingRepairPayload,
            ...($checkpoint->escalationMode !== null ? ['escalation_mode' => $checkpoint->escalationMode] : []),
        ]), 3);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $reader = PayloadReader::json($payload->json ?? throw new \InvalidArgumentException('Missing extraction progress.'));

        return match ($payload->schemaVersion) {
            1, 4, 5 => $this->decodeWindow($reader, $payload->schemaVersion >= 4, $payload->schemaVersion === 5),
            2, 3 => $this->decodeAttachment($reader, $payload->schemaVersion === 3),
            default => throw new \InvalidArgumentException('Unsupported extraction progress codec.'),
        };
    }

    private function decodeAttachment(PayloadReader $r, bool $withBudget): AttachedDocumentUpload
    {
        $hasSlice = property_exists($r->object, 'slice_index');
        $hasOrdinal = $hasSlice && property_exists($r->object, 'estimate_ordinal');
        $hasEscalationMode = $withBudget && property_exists($r->object, 'escalation_mode');
        $r->keys([
            'file_id', 'source_hash',
            ...($hasSlice ? [
                'slice_index', 'target_start_page', 'target_end_page',
                'slice_start_page', 'slice_end_page', 'context_lead_pages', 'slice_bytes', 'uploaded_hash',
            ] : []),
            ...($hasOrdinal ? ['estimate_ordinal'] : []),
            ...($withBudget ? [
                'reask_count', 'primary_cost_usd', 'cumulative_reask_cost_usd', 'previous_job_id', 'pending_canonical_json', 'pending_repair_payload',
            ] : []),
            ...($hasEscalationMode ? ['escalation_mode'] : []),
        ]);

        return new AttachedDocumentUpload(
            fileId: new ProcessUuid($r->string('file_id')),
            sourceHash: new ContentHash($r->string('source_hash')),
            sliceIndex: $hasSlice ? $r->integer('slice_index') : null,
            targetStartPage: $hasSlice ? $r->integer('target_start_page') : null,
            targetEndPage: $hasSlice ? $r->integer('target_end_page') : null,
            sliceStartPage: $hasSlice ? $r->integer('slice_start_page') : null,
            sliceEndPage: $hasSlice ? $r->integer('slice_end_page') : null,
            contextLeadPages: $hasSlice ? $r->integer('context_lead_pages') : null,
            sliceBytes: $hasSlice && ! $r->isNull('slice_bytes') ? $r->integer('slice_bytes') : null,
            uploadedHash: $hasSlice && ! $r->isNull('uploaded_hash') ? new ContentHash($r->string('uploaded_hash')) : null,
            estimateOrdinal: $hasOrdinal ? $r->integer('estimate_ordinal') : null,
            reaskCount: $withBudget ? $r->integer('reask_count') : 0,
            primaryCostUsd: $withBudget ? $r->string('primary_cost_usd') : '0.00000000',
            cumulativeReaskCostUsd: $withBudget ? $r->string('cumulative_reask_cost_usd') : '0.00000000',
            previousJobId: $withBudget && ! $r->isNull('previous_job_id') ? $r->string('previous_job_id') : null,
            pendingCanonicalJson: $withBudget && ! $r->isNull('pending_canonical_json') ? $r->string('pending_canonical_json') : null,
            pendingRepairPayload: $withBudget ? $this->repairPayload($r, 'pending_repair_payload') : null,
            escalationMode: $hasEscalationMode && ! $r->isNull('escalation_mode') ? $r->string('escalation_mode') : null,
        );
    }

    private function decodeWindow(PayloadReader $r, bool $withBudget, bool $withCalls): ExtractionProgress
    {
        $hasContinuation = property_exists($r->object, 'gemini_continuation');
        $r->keys([
            'progress', 'depths', 'reasks', 'blocked', ...($withCalls ? ['calls'] : []),
            ...($withBudget ? [
                'repair_attempts', 'primary_cost_usd', 'cumulative_repair_cost_usd', 'repair_reason', 'repair_payload', 'pending_fallback_chunk_json',
            ] : []),
            ...($hasContinuation ? ['gemini_continuation'] : []),
        ]);

        return new ExtractionProgress(
            calls: $withCalls ? $r->integer('calls') : 0,
            checkpoint: $r->isNull('progress') ? null : ExtractionCheckpoint::restore(CanonicalJson::encode($r->object('progress')->object)),
            depths: $this->ordinals($r->object('depths')),
            reasks: $this->ordinals($r->object('reasks')),
            blocked: $r->isNull('blocked') ? null : BlockedReason::from($r->string('blocked')),
            geminiContinuation: $hasContinuation ? $this->decodeGeminiContinuation($r->object->gemini_continuation) : null,
            repairAttempts: $withBudget ? $r->integer('repair_attempts') : 0,
            primaryCostUsd: $withBudget ? $r->string('primary_cost_usd') : '0.00000000',
            cumulativeRepairCostUsd: $withBudget ? $r->string('cumulative_repair_cost_usd') : '0.00000000',
            repairReason: $withBudget && ! $r->isNull('repair_reason') ? $r->string('repair_reason') : null,
            repairPayload: $withBudget ? $this->repairPayload($r, 'repair_payload') : null,
            pendingFallbackChunkJson: $withBudget && ! $r->isNull('pending_fallback_chunk_json') ? $r->string('pending_fallback_chunk_json') : null,
        );
    }

    /** @return array<string, mixed>|null */
    private function repairPayload(PayloadReader $reader, string $field): ?array
    {
        // Пустой ассоциативный массив старые версии сохраняли как []. Не смешиваем его с null.
        $raw = $reader->object->{$field};
        if ($raw === null || $raw === []) {
            return $raw;
        }

        return CanonicalJson::decodeAssocObject(CanonicalJson::encode($reader->object($field)->object));
    }

    /** @return array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int} */
    private function decodeGeminiContinuation(mixed $raw): array
    {
        if (! $raw instanceof \stdClass
            || ! is_string($raw->account ?? null) || ! is_string($raw->model ?? null)
            || (property_exists($raw, 'predecessor_id') && $raw->predecessor_id !== null && ! is_string($raw->predecessor_id))
            || (property_exists($raw, 'catalog_account_id') && $raw->catalog_account_id !== null && ! is_string($raw->catalog_account_id))
            || (property_exists($raw, 'used_tokens') && $raw->used_tokens !== null && ! is_int($raw->used_tokens))
            || ! is_string($raw->interaction_id ?? null) || $raw->interaction_id === ''
            || ! is_bool($raw->document_bearing ?? null) || ! is_string($raw->scope ?? null)) {
            throw new \InvalidArgumentException('Invalid extraction gemini_continuation checkpoint.');
        }

        $predecessorId = property_exists($raw, 'predecessor_id') && is_string($raw->predecessor_id)
            ? $raw->predecessor_id
            : null;

        $decoded = [
            'account' => $raw->account,
            'model' => $raw->model,
            'predecessor_id' => $predecessorId,
            'interaction_id' => $raw->interaction_id,
            'document_bearing' => $raw->document_bearing,
            'scope' => $raw->scope,
        ];
        if (property_exists($raw, 'catalog_account_id')) {
            $decoded['catalog_account_id'] = is_string($raw->catalog_account_id) ? $raw->catalog_account_id : null;
        }
        if (property_exists($raw, 'used_tokens')) {
            $decoded['used_tokens'] = is_int($raw->used_tokens) ? $raw->used_tokens : null;
        }

        return $decoded;
    }

    /** @return array<string,int> */
    private function ordinals(PayloadReader $r): array
    {
        $result = [];
        foreach (get_object_vars($r->object) as $key => $value) {
            if (! is_string($key) || ! is_int($value)) {
                throw new \InvalidArgumentException('Invalid extraction ordinal.');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    public function encodeResult(ValidatedStageResult $result): VersionedPayload
    {
        if ($result instanceof RepairDeclined) {
            return new VersionedPayload(CanonicalJson::encode(['repair_key' => $result->repairKey->hex, 'reason' => $result->reason]), 4);
        }
        if ($result instanceof DocumentExtractionCompleted) {
            if ($result->reaskAttempts === 0 && $result->reaskReason === null
                && $result->needsReview === null && $result->branchReason === null && $result->secondOpinion === null) {
                return new VersionedPayload(CanonicalJson::encode([
                    'physical_call_id' => $result->physicalCallId->value, 'remote_job_id' => $result->remoteJobId->value,
                    'source_hash' => $result->sourceHash->hex, 'output_hash' => $result->outputHash->hex, 'canonical_json' => $result->canonicalJson,
                ]), 2);
            }

            return new VersionedPayload(CanonicalJson::encode([
                'physical_call_id' => $result->physicalCallId->value,
                'remote_job_id' => $result->remoteJobId->value,
                'source_hash' => $result->sourceHash->hex,
                'output_hash' => $result->outputHash->hex,
                'canonical_json' => $result->canonicalJson,
                'reask_attempts' => $result->reaskAttempts,
                'reask_reason' => $result->reaskReason,
                'cumulative_reask_cost_usd' => $result->cumulativeReaskCostUsd,
                ...($result->needsReview !== null ? ['needs_review' => $result->needsReview] : []),
                ...($result->branchReason !== null ? ['branch_reason' => $result->branchReason] : []),
                ...($result->secondOpinion !== null ? ['second_opinion' => $result->secondOpinion] : []),
            ]), 3);
        }
        if (! $result instanceof ExtractionCompleted) {
            throw new \InvalidArgumentException('Unexpected extraction result.');
        }

        return new VersionedPayload($result->checkpoint->json(), 1);
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        if ($payload->schemaVersion === 4 && $payload->json !== null) {
            $r = PayloadReader::json($payload->json);
            $r->keys(['repair_key', 'reason']);

            return new RepairDeclined(new ContentHash($r->string('repair_key')), $r->string('reason'));
        }
        if ($payload->schemaVersion === 2 && $payload->json !== null) {
            $r = PayloadReader::json($payload->json);
            $r->keys(['physical_call_id', 'remote_job_id', 'source_hash', 'output_hash', 'canonical_json']);

            return new DocumentExtractionCompleted(new ProcessUuid($r->string('physical_call_id')), new ProcessUuid($r->string('remote_job_id')),
                new ContentHash($r->string('source_hash')), new ContentHash($r->string('output_hash')), $r->string('canonical_json'));
        }
        if ($payload->schemaVersion === 3 && $payload->json !== null) {
            $r = PayloadReader::json($payload->json);
            $optionalV3 = array_values(array_filter(
                ['needs_review', 'branch_reason', 'second_opinion'],
                static fn (string $k): bool => property_exists($r->object, $k),
            ));
            $r->keys(['physical_call_id', 'remote_job_id', 'source_hash', 'output_hash', 'canonical_json', 'reask_attempts', 'reask_reason', 'cumulative_reask_cost_usd', ...$optionalV3]);

            $needsReview = property_exists($r->object, 'needs_review') && is_bool($r->object->needs_review) ? $r->object->needs_review : null;
            $branchReason = property_exists($r->object, 'branch_reason') && ! $r->isNull('branch_reason') ? $r->string('branch_reason') : null;
            $secondOpinion = property_exists($r->object, 'second_opinion') && $r->object->second_opinion instanceof \stdClass
                ? CanonicalJson::decodeAssocObject(CanonicalJson::encode($r->object('second_opinion')->object))
                : null;

            return new DocumentExtractionCompleted(
                physicalCallId: new ProcessUuid($r->string('physical_call_id')),
                remoteJobId: new ProcessUuid($r->string('remote_job_id')),
                sourceHash: new ContentHash($r->string('source_hash')),
                outputHash: new ContentHash($r->string('output_hash')),
                canonicalJson: $r->string('canonical_json'),
                reaskAttempts: $r->integer('reask_attempts'),
                reaskReason: is_string($r->object->reask_reason) ? $r->object->reask_reason : null,
                cumulativeReaskCostUsd: $r->string('cumulative_reask_cost_usd'),
                needsReview: $needsReview,
                branchReason: $branchReason,
                secondOpinion: $secondOpinion,
            );
        }
        if ($payload->schemaVersion !== 1 || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported extraction result codec.');
        }

        return new ExtractionCompleted(ExtractionCheckpoint::restore($payload->json));
    }
}
