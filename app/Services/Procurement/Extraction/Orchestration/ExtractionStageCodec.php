<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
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
    public const int DOCUMENT_EXTRACTION_SCHEMA_VERSION = 6;

    public const int DOCUMENT_EXTRACTION_ENVELOPE_SCHEMA_VERSION = 1;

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
        if ($checkpoint instanceof DocumentExtractionProgress) {
            return $this->encodeDocumentProgress($checkpoint);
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
            self::DOCUMENT_EXTRACTION_SCHEMA_VERSION => $this->decodeDocumentProgress($reader),
            default => throw new \InvalidArgumentException('Unsupported extraction progress codec.'),
        };
    }

    public function encodeEnvelope(DocumentExtractionEnvelope $envelope): VersionedPayload
    {
        return new VersionedPayload($envelope->toJson(), self::DOCUMENT_EXTRACTION_ENVELOPE_SCHEMA_VERSION);
    }

    public function decodeEnvelope(VersionedPayload $payload): DocumentExtractionEnvelope
    {
        if ($payload->schemaVersion !== self::DOCUMENT_EXTRACTION_ENVELOPE_SCHEMA_VERSION || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported document extraction envelope codec.');
        }

        return DocumentExtractionEnvelope::fromJson($payload->json);
    }

    private function encodeDocumentProgress(DocumentExtractionProgress $checkpoint): VersionedPayload
    {
        return new VersionedPayload(CanonicalJson::encode([
            'input_hash' => $checkpoint->inputHash?->hex,
            'receipt_id' => $checkpoint->receiptId?->value,
            'reask_ordinal' => $checkpoint->reaskOrdinal,
            'blocked_reason' => $checkpoint->blockedReason?->value,
            'intel_synthesis_id' => $checkpoint->intelSynthesisId?->value,
            'epoch_month' => $checkpoint->epochMonth,
            'payload_sha256' => $checkpoint->payloadSha256?->hex,
        ]), self::DOCUMENT_EXTRACTION_SCHEMA_VERSION);
    }

    private function decodeDocumentProgress(PayloadReader $r): DocumentExtractionProgress
    {
        $r->keys([
            'input_hash',
            'receipt_id',
            'reask_ordinal',
            'blocked_reason',
            'intel_synthesis_id',
            'epoch_month',
            'payload_sha256',
        ]);

        try {
            $blockedReason = $r->isNull('blocked_reason') ? null : BlockedReason::from($r->string('blocked_reason'));
        } catch (\ValueError $error) {
            throw new \InvalidArgumentException('Unknown extraction blocked reason.', previous: $error);
        }

        return new DocumentExtractionProgress(
            inputHash: $r->isNull('input_hash') ? null : new ContentHash($r->string('input_hash')),
            receiptId: $r->isNull('receipt_id') ? null : new ProcessUuid($r->string('receipt_id')),
            reaskOrdinal: $r->integer('reask_ordinal'),
            blockedReason: $blockedReason,
            intelSynthesisId: $r->isNull('intel_synthesis_id') ? null : new ProcessUuid($r->string('intel_synthesis_id')),
            epochMonth: $r->isNull('epoch_month') ? null : $r->string('epoch_month'),
            payloadSha256: $r->isNull('payload_sha256') ? null : new ContentHash($r->string('payload_sha256')),
        );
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
            geminiContinuation: $hasContinuation
                ? GeminiContinuationCheckpoint::decode($r->object->gemini_continuation, $this->stage()->value)
                : null,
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
}
