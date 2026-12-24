<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisPromotionRepository
{
    public function __construct(private AnalysisResultProjectionRepository $projection) {}

    public function selectionRevision(int $documentVersionId): int
    {
        $row = LedgerRow::one('SELECT coalesce(max(selection_revision),0) AS revision FROM prc_analysis_promotions WHERE document_version_id=?', [$documentVersionId]);

        return $row?->int('revision') ?? 0;
    }

    public function currentSelectionRevisionLocked(int $documentVersionId): int
    {
        CallerTransaction::require('Primary selection revision');

        return $this->selectionRevision($documentVersionId);
    }

    public function findByCommandId(ProcessUuid $commandId): ?SelectPrimaryResult
    {
        $row = LedgerRow::one('SELECT document_version_id,from_run_id,to_run_id,selection_revision FROM prc_analysis_promotions WHERE command_id=?', [$commandId->value]);

        return $row === null ? null : new SelectPrimaryResult($row->int('document_version_id'), $row->nullableString('from_run_id'),
            $row->string('to_run_id'), $row->int('selection_revision'), true);
    }

    /** Caller holds document, version and target run locks. */
    public function activateLocked(AnalysisRunSnapshot $run, ContentHash $digest, ProcessUuid $commandId, ?string $previous,
        int $revision, ?int $actorId, string $reason): SelectPrimaryResult
    {
        CallerTransaction::require('Primary estimate activation');
        DB::update('UPDATE prc_document_versions SET published_analysis_run_id=? WHERE id=?', [$run->id->value, $run->documentVersionId]);
        $this->projection->activateExtractionLocked($run, $digest, $commandId);
        DB::insert("INSERT INTO prc_analysis_promotions (id, document_version_id, selection_revision, command_id, from_run_id,
            to_run_id, to_publication_digest, actor_id, reason) VALUES (?,?,?,?,?,?,decode(?,'hex'),?,?)",
            [ProcessUuid::derived('promotion:'.$commandId->value)->value, $run->documentVersionId, $revision, $commandId->value,
                $previous, $run->id->value, $digest->hex, $actorId, $reason]);

        return new SelectPrimaryResult($run->documentVersionId, $previous, $run->id->value, $revision, false);
    }

    public function lockSelectionDocument(int $versionId): ?LedgerRow
    {
        return LedgerRow::one('SELECT d.id, d.procurement_id, d.current_version_id FROM prc_documents d JOIN prc_document_versions v ON v.document_id=d.id WHERE v.id=? FOR UPDATE OF d', [$versionId]);
    }

    public function lockSelectionVersion(int $versionId): ?LedgerRow
    {
        return LedgerRow::one('SELECT published_analysis_run_id FROM prc_document_versions WHERE id=? FOR UPDATE', [$versionId]);
    }

    public function lockPublishedEstimate(ProcessUuid $target, int $versionId): ?LedgerRow
    {
        return LedgerRow::one("SELECT encode(r.publication_digest,'hex') AS digest FROM prc_analysis_runs r
            WHERE r.id=? AND r.document_version_id=? AND r.publication_status='".PublicationStatus::Published->value."'
            AND NOT EXISTS (SELECT FROM prc_region_runs b WHERE b.analysis_run_id=r.id AND b.parent_run_id<>r.id)
            AND EXISTS (SELECT 1 FROM prc_estimates e WHERE e.analysis_run_id=r.id) FOR UPDATE OF r", [$target->value, $versionId]);
    }

    /** @return list<LedgerRow> */
    public function activeMemberships(int $documentId): array
    {
        return LedgerRow::all(
            'SELECT procurement_id FROM prc_procurement_documents WHERE document_id=? AND removed_at IS NULL ORDER BY procurement_id',
            [$documentId],
        );
    }
}
