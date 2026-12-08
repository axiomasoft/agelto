<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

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
            if ($checkpoint->sliceIndex === null && $checkpoint->sliceBytes === null && $checkpoint->uploadedHash === null) {
                return new VersionedPayload(CanonicalJson::encode([
                    'file_id' => $checkpoint->fileId->value, 'source_hash' => $checkpoint->sourceHash->hex,
                ]), 2);
            }

            return new VersionedPayload(CanonicalJson::encode([
                'file_id' => $checkpoint->fileId->value,
                'source_hash' => $checkpoint->sourceHash->hex,
                'slice_index' => $checkpoint->sliceIndex,
                'target_start_page' => $checkpoint->targetStartPage,
                'target_end_page' => $checkpoint->targetEndPage,
                'slice_start_page' => $checkpoint->sliceStartPage,
                'slice_end_page' => $checkpoint->sliceEndPage,
                'context_lead_pages' => $checkpoint->contextLeadPages,
                'slice_bytes' => $checkpoint->sliceBytes,
                'uploaded_hash' => $checkpoint->uploadedHash?->hex,
                ...($checkpoint->estimateOrdinal !== null ? ['estimate_ordinal' => $checkpoint->estimateOrdinal] : []),
            ]), 2);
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

        return new VersionedPayload(CanonicalJson::encode($payload), 1);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        if ($payload->schemaVersion === 2 && $payload->json !== null) {
            $r = PayloadReader::json($payload->json);
            if (! property_exists($r->object, 'slice_index')) {
                $r->keys(['file_id', 'source_hash']);

                return new AttachedDocumentUpload(new ProcessUuid($r->string('file_id')), new ContentHash($r->string('source_hash')));
            }
            $r->keys([
                'file_id', 'source_hash', 'slice_index', 'target_start_page', 'target_end_page',
                'slice_start_page', 'slice_end_page', 'context_lead_pages', 'slice_bytes', 'uploaded_hash',
                ...(property_exists($r->object, 'estimate_ordinal') ? ['estimate_ordinal'] : []),
            ]);

            return new AttachedDocumentUpload(
                fileId: new ProcessUuid($r->string('file_id')),
                sourceHash: new ContentHash($r->string('source_hash')),
                sliceIndex: $r->integer('slice_index'),
                targetStartPage: $r->integer('target_start_page'),
                targetEndPage: $r->integer('target_end_page'),
                sliceStartPage: $r->integer('slice_start_page'),
                sliceEndPage: $r->integer('slice_end_page'),
                contextLeadPages: $r->integer('context_lead_pages'),
                sliceBytes: $r->isNull('slice_bytes') ? null : $r->integer('slice_bytes'),
                uploadedHash: $r->isNull('uploaded_hash') ? null : new ContentHash($r->string('uploaded_hash')),
                estimateOrdinal: property_exists($r->object, 'estimate_ordinal') ? $r->integer('estimate_ordinal') : null,
            );
        }
        if ($payload->schemaVersion !== 1 || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported extraction progress codec.');
        }
        $r = PayloadReader::json($payload->json);
        $allowed = ['progress', 'depths', 'reasks', 'blocked', ...(property_exists($r->object, 'gemini_continuation') ? ['gemini_continuation'] : [])];
        $r->keys($allowed);
        $progress = $r->object->progress;
        $blocked = $r->object->blocked;
        if ($blocked !== null && ! is_string($blocked)) {
            throw new \InvalidArgumentException('Invalid extraction blocked reason.');
        }
        $continuation = property_exists($r->object, 'gemini_continuation')
            ? $this->decodeGeminiContinuation($r->object->gemini_continuation)
            : null;

        return new ExtractionProgress($progress === null ? null : ExtractionCheckpoint::restore(CanonicalJson::encode($progress)),
            $this->ordinals($r->object('depths')), $this->ordinals($r->object('reasks')), $blocked === null ? null : BlockedReason::from($blocked), geminiContinuation: $continuation);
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
        if ($result instanceof DocumentExtractionCompleted) {
            return new VersionedPayload(CanonicalJson::encode([
                'physical_call_id' => $result->physicalCallId->value, 'remote_job_id' => $result->remoteJobId->value,
                'source_hash' => $result->sourceHash->hex, 'output_hash' => $result->outputHash->hex, 'canonical_json' => $result->canonicalJson,
            ]), 2);
        }
        if (! $result instanceof ExtractionCompleted) {
            throw new \InvalidArgumentException('Unexpected extraction result.');
        }

        return new VersionedPayload($result->checkpoint->json(), 1);
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        if ($payload->schemaVersion === 2 && $payload->json !== null) {
            $r = PayloadReader::json($payload->json);
            $r->keys(['physical_call_id', 'remote_job_id', 'source_hash', 'output_hash', 'canonical_json']);

            return new DocumentExtractionCompleted(new ProcessUuid($r->string('physical_call_id')), new ProcessUuid($r->string('remote_job_id')),
                new ContentHash($r->string('source_hash')), new ContentHash($r->string('output_hash')), $r->string('canonical_json'));
        }
        if ($payload->schemaVersion !== 1 || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported extraction result codec.');
        }

        return new ExtractionCompleted(ExtractionCheckpoint::restore($payload->json));
    }
}
