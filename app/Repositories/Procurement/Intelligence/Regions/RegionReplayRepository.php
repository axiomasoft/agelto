<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Dto\Procurement\Process\Execution\DeliveryEnvelope;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Illuminate\Support\Facades\DB;

/** CLI читает только актуальные назначения. Допуск и переходы принадлежат Process Core. */
final readonly class RegionReplayRepository
{
    public function __construct(private ProcessPayloadCodec $codec) {}

    public static function actor(int $id): ?User
    {
        return User::query()->find($id);
    }

    public function owner(IrReplayCandidate $candidate): ?Document
    {
        return Document::query()->publicPlatform()
            ->where('prc_documents.procurement_id', $candidate->procurementId)
            ->where('prc_documents.current_version_id', $candidate->versionId)
            ->whereNull('prc_documents.removed_at')->whereNull('prc_documents.deduplicated_by_document_id')
            ->find($candidate->documentId);
    }

    /** @return list<LedgerRow> */
    public function bindings(IrReplayCandidate $candidate, string $digest): array
    {
        return LedgerRow::all(<<<'SQL'
            SELECT r.id,r.analyzer,r.input_hash,r.addresses::text AS addresses,b.analysis_run_id,a.publication_status,
                a.analysis_track,a.screening_result->>'document_type' AS screened_type,
                a.representation_id,a.generation,encode(a.recipe_hash,'hex') AS recipe
            FROM prc_document_versions v
            JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.removed_at IS NULL
            JOIN prc_document_version_runtime_states s ON s.document_version_id=v.id AND s.namespace=? AND s.expires_at IS NULL
                AND s.payload->>'version'=v.id::text AND s.payload->>'source'=encode(v.content_hash,'hex')
                AND s.payload @> '{"exact":true,"structure_checked":true}'::jsonb
            JOIN prc_analysis_regions r ON r.document_version_id=v.id AND r.planner=?
                AND r.ir_hash=s.payload->>'digest' AND r.prepared_hash=s.payload->>'prepared'
            LEFT JOIN prc_region_runs b ON b.region_id=r.id AND b.parent_run_id=v.current_analysis_run_id
            LEFT JOIN prc_analysis_runs a ON a.id=b.analysis_run_id AND a.document_version_id=v.id
                AND d.head_generation=a.expected_document_head_generation AND v.analysis_generation=a.expected_analysis_generation
                AND a.screening_disposition='extract' AND a.representation_hash=decode(r.prepared_hash,'hex')
                AND ((a.id=b.parent_run_id AND r.analyzer='estimate' AND a.analysis_track=?)
                    OR (a.basis_run_id=b.parent_run_id AND a.requested_reason='ir-region:'||r.input_hash AND a.run_role='candidate'))
            WHERE d.id=? AND d.procurement_id=? AND v.id=? AND r.ir_hash=? AND encode(v.content_hash,'hex')=?
                AND d.deduplicated_by_document_id IS NULL
            ORDER BY r.id
            SQL, [DocumentIrProof::KEY, RegionPlanner::VERSION, RegionEstimates::VERSION,
            $candidate->documentId, $candidate->procurementId, $candidate->versionId, $digest, $candidate->contentSha256]);
    }

    public function work(string $run, WorkInput $input): ?LedgerRow
    {
        $encoded = $this->codec->encodeInput($input);
        $rows = LedgerRow::all(<<<'SQL'
            SELECT w.id,w.cohort_key,w.state,w.dispatch_generation
            FROM prc_process_work w
            WHERE w.analysis_run_id=? AND w.stage=? AND w.input_hash=decode(?,'hex')
              AND w.input_schema_version=? AND w.input_payload=?::jsonb
              AND NOT EXISTS (SELECT FROM prc_analysis_llm_requests x WHERE x.work_id=w.id)
              AND (w.state IN ('ready','admitted','succeeded')
                OR (w.state='deferred' AND w.due_at<=clock_timestamp()))
            LIMIT 2
            SQL, [$run, $input->stage()->value, WorkStoreRepository::inputHash($encoded->json ?? '')->hex,
            $encoded->schemaVersion, $encoded->json]);

        return count($rows) === 1 ? $rows[0] : null;
    }

    /** Только производная партия, которую закрепил скрининг. Существующую запись никогда не меняем. */
    public function restoreBatch(string $run, string $batch): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO prc_document_version_runtime_states(document_version_id,namespace,payload,created_at,updated_at)
            SELECT v.id,?,?::jsonb,clock_timestamp(),clock_timestamp()
            FROM prc_analysis_runs a
            JOIN prc_document_versions v ON v.id=a.document_version_id
            JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.removed_at IS NULL
            JOIN prc_document_version_runtime_states s ON s.document_version_id=v.id AND s.namespace=? AND s.expires_at IS NULL
            JOIN prc_analysis_run_states p ON p.analysis_run_id=a.id AND p.namespace=? AND p.locked AND p.expires_at IS NULL
            WHERE a.id=? AND v.current_analysis_run_id=coalesce(a.basis_run_id,a.id)
                AND a.expected_analysis_generation=v.analysis_generation AND a.expected_document_head_generation=d.head_generation
                AND p.state_key='' AND p.payload->>'hash'=? AND s.payload->>'digest'=(?::jsonb)->>'digest'
                AND s.payload->>'version'=v.id::text AND s.payload->>'source'=encode(v.content_hash,'hex')
                AND s.payload->>'prepared'=encode(a.representation_hash,'hex')
                AND s.payload @> '{"exact":true,"structure_checked":true}'::jsonb
            FOR SHARE OF d,v,s,p
            ON CONFLICT DO NOTHING
            SQL, [RegionEstimates::VERSION, $batch, DocumentIrProof::KEY, RegionEstimates::VERSION, $run, hash('sha256', $batch), $batch]);
    }

    /** Читаем исходную доставку и не подтверждаем её за relay. Повторный claim защищён поколением. */
    public function delivery(WorkId $work, int $generation, WorkInput $input): ?DeliveryEnvelope
    {
        $row = LedgerRow::one(<<<'SQL'
            SELECT o.message_id,o.payload_schema_version,o.payload::text AS payload
            FROM prc_process_outbox_dedup k JOIN prc_process_outbox o USING(dedup_key,created_at)
            WHERE k.dedup_key=? AND o.kind='work_wake'
            SQL, ['wake:'.$work->value->value.':'.$generation]);
        if ($row === null) {
            return null;
        }
        $wake = $this->codec->decodeWorkWake(new VersionedPayload($row->string('payload'), $row->int('payload_schema_version')));

        return $wake->workId == $work && $wake->dispatchGeneration->value === $generation
            && $wake->stage === $input->stage() && $wake->messageId->value === $row->string('message_id')
            && $wake->queueSchemaVersion === DeliveryEnvelope::SCHEMA_VERSION ? $wake->envelope() : null;
    }
}
