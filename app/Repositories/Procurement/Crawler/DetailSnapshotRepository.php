<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Dto\Procurement\Acquisition\Control\StatusResult;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Listing\ListingDetailReference;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;

final readonly class DetailSnapshotRepository
{
    public function __construct(private DetailValueCodec $codec) {}

    public function request(int $procurement, ProcessUuid $intent): DetailRequest
    {
        return $this->findRequest($procurement, $intent) ?? throw new \LogicException('Missing immutable detail request.');
    }

    public function findRequest(int $procurement, ProcessUuid $intent): ?DetailRequest
    {
        $row = LedgerRow::one(
            'SELECT result_ref::text AS payload FROM prc_detail_snapshots WHERE procurement_id=? AND part_key=? ORDER BY input_revision DESC, created_at DESC, id DESC LIMIT 1',
            [$procurement, $intent->value.':request'],
        );
        if ($row !== null) {
            return $this->decodeRequest($row->string('payload'));
        }
        $reference = $this->findReference($intent);
        if ($reference !== null) {
            if ($reference->procurementId !== $procurement) {
                throw new \LogicException('Missing immutable detail request.');
            }

            return $this->fromReference($procurement, $reference);
        }
        $predecessor = LedgerRow::one(
            "SELECT work_identity->'input'->>'intent_id' AS base_intent
             FROM prc_process_work
             WHERE stage = '".StageCode::Detail->value."'
               AND intent_id = ?
               AND (input_payload->>'procurement_id')::bigint = ?
               AND work_identity->'manual_retry'->>'intent_id' = ?
             ORDER BY created_at DESC, id DESC
             LIMIT 1",
            [$intent->value, $procurement, $intent->value],
        );
        $baseIntent = $predecessor?->nullableString('base_intent');
        if ($baseIntent !== null && $baseIntent !== $intent->value) {
            return $this->findRequest($procurement, new ProcessUuid($baseIntent));
        }

        return null;
    }

    public function findReference(ProcessUuid $intentId): ?ListingDetailReference
    {
        $id = ListingStoreRepository::id('reference:'.$intentId->value);
        $row = LedgerRow::one(
            "SELECT procurement_id, source_version, result_ref::text AS reference
             FROM prc_detail_snapshots
             WHERE id = ? AND part_key = ? AND completeness = 'not_applicable' AND result_ref_schema_version = 1",
            [$id->value, $intentId->value.':reference'],
        );
        if ($row === null) {
            return null;
        }
        $reference = ListingDetailReference::fromJson($row->string('reference'));
        if ($reference->intentId->value !== $intentId->value
            || $reference->procurementId !== $row->int('procurement_id')
            || $reference->sourceRevision !== $row->nullableString('source_version')) {
            throw new \LogicException('Corrupted listing detail reference snapshot.');
        }

        return $reference;
    }

    private function decodeRequest(string $payload): DetailRequest
    {
        $request = $this->codec->decode($payload);
        if (! $request instanceof DetailRequest) {
            throw new \LogicException('Invalid persisted request.');
        }

        return $request;
    }

    private function fromReference(int $procurement, ListingDetailReference $reference): DetailRequest
    {
        $head = LedgerRow::one('SELECT p.source_identity_type,p.source_identity_value,r.code AS registry,f.code AS platform
            FROM prc_procurements p JOIN prc_registries r ON r.id=p.registry_id JOIN prc_platforms f ON f.id=p.platform_id WHERE p.id=?', [$procurement]) ?? throw new \LogicException('Missing subject.');

        return new DetailRequest($head->string('registry'), new SourceIdentity(new PlatformCode($head->string('platform')),
            new SourceIdentifierType($head->string('source_identity_type')), new SourceIdentifierValue($head->string('source_identity_value'))), $reference->locator);
    }

    public function saveRequest(int $procurement, int $head, ProcessUuid $intent, DetailRequest $request): void
    {
        $this->insert($procurement, $head, $intent->value.':request', 'not_applicable', $this->codec->encode($request), null);
    }

    public function savePublished(int $procurement, int $head, ProcessUuid $intent, DetailResult $result, ?string $revision): bool
    {
        return $this->insert($procurement, $head, $intent->value.':published', 'complete', $this->codec->encode($result), $revision);
    }

    public function saveStatus(int $procurement, int $head, ProcessUuid $intent, StatusResult $result, ?string $revision): bool
    {
        return $this->insert($procurement, $head, $intent->value.':status', 'complete', $this->codec->encode($result), $revision);
    }

    public function storeReference(ListingDetailReference $reference): bool
    {
        CallerTransaction::require('Listing detail reference');
        $meta = LedgerRow::one(
            "SELECT p.head_generation, i.expected_head_generation
             FROM prc_procurements p
             LEFT JOIN prc_operation_intents i ON i.id = ? AND i.subject_kind = 'prc_procurements' AND i.subject_id = p.id::text
             WHERE p.id = ?",
            [$reference->intentId->value, $reference->procurementId],
        ) ?? throw new \LogicException('Listing detail reference requires an existing procurement subject.');
        $revision = $meta->nullableInt('expected_head_generation') ?? $meta->int('head_generation');
        $id = ListingStoreRepository::id('reference:'.$reference->intentId->value);

        return $this->persistSnapshot(
            id: $id,
            procurement: $reference->procurementId,
            head: $revision,
            part: $reference->intentId->value.':reference',
            completeness: 'not_applicable',
            payload: $reference->json(),
            revision: $reference->sourceRevision,
            matchByIdFirst: true,
            conflictMessage: 'Immutable listing detail reference conflict.',
        );
    }

    public function progress(DetailInput $input, DetailProgress $progress): void
    {
        CallerTransaction::require('Detail part checkpoint');
        $this->saveRequest($input->procurementId, $input->expectedHeadGeneration, $input->intentId, $this->request($input->procurementId, $input->intentId));
        foreach ($progress->parts as $part => $ref) {
            $this->insert($input->procurementId, $input->expectedHeadGeneration, $input->intentId->value.':'.$progress->pass.':'.$part,
                'complete', $this->codec->encode($ref), null);
        }
        if ($progress->consistency === SnapshotConsistency::Unstable) {
            $this->insert($input->procurementId, $input->expectedHeadGeneration, $input->intentId->value.':unstable_source', 'partial', $this->codec->encode($progress), null);
        }
    }

    public function insert(
        int $procurement,
        int $head,
        string $part,
        string $completeness,
        string $payload,
        ?string $revision,
        ?ProcessUuid $id = null,
    ): bool {
        CallerTransaction::require('Detail immutable observation');
        $snapshotId = $id ?? ListingStoreRepository::id('snapshot:'.$procurement.':'.$head.':'.$part);

        return $this->persistSnapshot(
            id: $snapshotId,
            procurement: $procurement,
            head: $head,
            part: $part,
            completeness: $completeness,
            payload: $payload,
            revision: $revision,
            matchByIdFirst: $id !== null,
            conflictMessage: 'Immutable detail checkpoint conflict.',
        );
    }

    public static function payloadHashHex(string $payload): string
    {
        return CanonicalJson::hash(CanonicalJson::decodeObject($payload));
    }

    private function persistSnapshot(
        ProcessUuid $id,
        int $procurement,
        int $head,
        string $part,
        string $completeness,
        string $payload,
        ?string $revision,
        bool $matchByIdFirst,
        string $conflictMessage,
    ): bool {
        $payloadHashHex = self::payloadHashHex($payload);
        $dedupSuffix = self::dedupSuffix($part);
        if ($dedupSuffix !== null && ! $matchByIdFirst && $this->shouldSkipUnchangedLatest(
            $procurement,
            $head,
            $part,
            $completeness,
            $revision,
            $payload,
            $payloadHashHex,
            $dedupSuffix,
        )) {
            return false;
        }

        $inserted = DB::affectingStatement(
            "INSERT INTO prc_detail_snapshots (
                id, procurement_id, input_revision, part_key, completeness,
                result_ref, result_ref_schema_version, source_version, payload_hash, created_at
             )
             VALUES (?, ?, ?, ?, ?, ?::jsonb, 1, ?, decode(?, 'hex'), clock_timestamp())
             ON CONFLICT DO NOTHING",
            [$id->value, $procurement, $head, $part, $completeness, $payload, $revision, $payloadHashHex],
        ) === 1;

        if ($inserted) {
            return true;
        }

        $stored = $this->findConflictingRow($id, $procurement, $head, $part, $payload, $matchByIdFirst);
        $storedHash = $stored?->nullableString('payload_hash_hex');
        if ($stored === null
            || $stored->int('procurement_id') !== $procurement
            || $stored->string('part_key') !== $part
            || $stored->string('completeness') !== $completeness
            || $stored->int('result_ref_schema_version') !== 1
            || $stored->nullableString('source_version') !== $revision
            || ! $stored->bool('same_payload')
            || ($storedHash !== null && $storedHash !== $payloadHashHex)
            || ($matchByIdFirst && $stored->string('id') !== $id->value)) {
            throw new \LogicException($conflictMessage);
        }

        return false;
    }

    private function findConflictingRow(
        ProcessUuid $id,
        int $procurement,
        int $head,
        string $part,
        string $payload,
        bool $matchByIdFirst,
    ): ?LedgerRow {
        $byIdSql = "SELECT id, procurement_id, part_key, completeness, result_ref_schema_version, source_version,
                           encode(payload_hash, 'hex') AS payload_hash_hex,
                           result_ref = ?::jsonb AS same_payload
                    FROM prc_detail_snapshots
                    WHERE id = ?";
        $byKeySql = "SELECT id, procurement_id, part_key, completeness, result_ref_schema_version, source_version,
                            encode(payload_hash, 'hex') AS payload_hash_hex,
                            result_ref = ?::jsonb AS same_payload
                     FROM prc_detail_snapshots
                     WHERE procurement_id = ? AND input_revision = ? AND part_key = ?";

        if ($matchByIdFirst) {
            return LedgerRow::one($byIdSql, [$payload, $id->value])
                ?? LedgerRow::one($byKeySql, [$payload, $procurement, $head, $part]);
        }

        return LedgerRow::one($byKeySql, [$payload, $procurement, $head, $part])
            ?? LedgerRow::one($byIdSql, [$payload, $id->value]);
    }

    private function shouldSkipUnchangedLatest(
        int $procurement,
        int $head,
        string $part,
        string $completeness,
        ?string $revision,
        string $payload,
        string $payloadHashHex,
        string $dedupSuffix,
    ): bool {
        $sameKeyExists = LedgerRow::one(
            'SELECT 1 AS found FROM prc_detail_snapshots WHERE procurement_id = ? AND input_revision = ? AND part_key = ?',
            [$procurement, $head, $part],
        ) !== null;
        if ($sameKeyExists) {
            return false;
        }

        $latest = LedgerRow::one(
            "SELECT completeness, source_version,
                    encode(payload_hash, 'hex') AS payload_hash_hex,
                    result_ref = ?::jsonb AS same_payload
             FROM prc_detail_snapshots
             WHERE procurement_id = ?
               AND part_key LIKE ?
             ORDER BY created_at DESC, id DESC
             LIMIT 1",
            [$payload, $procurement, '%'.$dedupSuffix],
        );
        if ($latest === null
            || $latest->string('completeness') !== $completeness
            || $latest->nullableString('source_version') !== $revision) {
            return false;
        }

        $latestHash = $latest->nullableString('payload_hash_hex');

        return $latestHash === null
            ? $latest->bool('same_payload')
            : $latestHash === $payloadHashHex;
    }

    private static function dedupSuffix(string $part): ?string
    {
        if (str_ends_with($part, ':published')) {
            return ':published';
        }
        if (str_ends_with($part, ':status')) {
            return ':status';
        }

        return null;
    }
}
