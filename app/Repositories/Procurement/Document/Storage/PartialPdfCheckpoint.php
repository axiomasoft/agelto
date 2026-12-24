<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Prepare\Dispatcher\StalledOcrCheckpoint;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;

/** Read-only lookup for an already authorized document. No source blob dependency. */
final readonly class PartialPdfCheckpoint
{
    public function __construct(
        private SourceVisibility $visibility,
    ) {}

    /** @return array{manifest:PrepareOcrCheckpoint,fingerprint:string}|null */
    public function current(int $procurementId, int $documentId, int $version, ProcessUuid $work): ?array
    {
        if (! config()->boolean('intel.ir.enabled') || min($procurementId, $documentId, $version) < 1) {
            return null;
        }
        $row = LedgerRow::one(<<<'SQL'
            SELECT w.input_payload::text AS input, w.input_schema_version, encode(w.input_hash,'hex') AS input_hash,
                   w.checkpoint::text AS checkpoint, w.checkpoint_schema_version, w.checkpoint_seq, w.transition_seq,
                   encode(v.content_hash,'hex') AS source
              FROM prc_process_work w
              JOIN prc_document_versions v ON v.id=w.document_version_id
              JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.head_generation=w.input_revision
             WHERE w.id=? AND d.procurement_id=? AND d.id=? AND v.id=? AND d.removed_at IS NULL
               AND (w.platform_id IS NULL OR w.platform_id=d.platform_id)
               AND w.stage='prepare' AND w.state='blocked' AND w.reason_code='document_quality'
               AND w.checkpoint IS NOT NULL AND octet_length(w.checkpoint::text)<=4194304
            SQL, [$work->value, $procurementId, $documentId, $version]);
        if ($row === null || ! $this->visibility->visible($version, $procurementId, $documentId)) {
            return null;
        }

        $codec = new ProcessPayloadCodec([new PrepareStageCodec]);
        $input = $codec->decodeInput(new VersionedPayload($row->string('input'), $row->int('input_schema_version')));
        if (! $input instanceof PrepareInput || $input->documentVersionId !== $version
            || WorkStoreRepository::inputHash($codec->encodeInput($input)->requireV1('Prepare input unavailable.'))->hex !== $row->string('input_hash')) {
            return null;
        }
        $progress = $codec->decodeCheckpoint(new VersionedPayload(
            $row->string('checkpoint'), $row->int('checkpoint_schema_version'),
        ))?->stageProgress;
        $manifest = $progress instanceof StalledOcrCheckpoint ? $progress->manifest : $progress;
        if (! $manifest instanceof PrepareOcrCheckpoint || $manifest->batches === []
            || $manifest->sourceHash?->hex !== $row->string('source') || $manifest->recipeHash?->hex !== $input->preparationRecipeHash->hex
            || ($manifest->pending === [] && $manifest->coverage()->complete())) {
            return null;
        }

        $fingerprint = hash('sha256', implode(':', [
            $row->int('transition_seq'), $row->int('checkpoint_seq'), $row->string('input_hash'), $row->string('checkpoint'),
        ]));

        return compact('manifest', 'fingerprint');
    }
}
