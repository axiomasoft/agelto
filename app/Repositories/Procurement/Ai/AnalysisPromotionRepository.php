<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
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
}
