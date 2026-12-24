<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentBlob;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class DocumentActionRepository
{
    public function inCatalog(int $id): bool
    {
        return Document::query()->procurementCatalog()->whereKey($id)->exists();
    }

    public function lockHead(int $id): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT id, current_version_id, removed_at FROM prc_documents WHERE id = ? FOR UPDATE',
            [$id],
        );
    }

    public function blockingPreparation(int $versionId): ?LedgerRow
    {
        $workFailedItem = WorkState::FailedItem->value;
        $stagePrepare = StageCode::Prepare->value;
        $workStateOutstanding = WorkStateSql::OUTSTANDING;

        return LedgerRow::one(
            "SELECT w.id, w.state, w.reason_code, w.transition_seq
             FROM prc_process_work w
             WHERE w.stage = '{$stagePrepare}'
               AND w.document_version_id = ?
               AND (
                   w.state IN ({$workStateOutstanding})
                   OR (
                       w.state = '{$workFailedItem}'
                       AND NOT EXISTS (
                           SELECT 1 FROM prc_process_work s
                           WHERE s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text
                       )
                   )
               )
             ORDER BY w.created_at DESC, w.id DESC
             LIMIT 1",
            [$versionId],
        );
    }

    public function activeInCatalog(int $documentId): bool
    {
        return Document::query()->procurementCatalog()->whereNull('removed_at')->whereKey($documentId)->exists();
    }

    /**
     * @param  list<int>  $documentIds
     * @return array<int, true>
     */
    public function activeIdsInCatalog(array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }

        $ids = Document::query()
            ->procurementCatalog()
            ->whereNull('removed_at')
            ->whereIn('id', $documentIds)
            ->pluck('id')
            ->all();

        $active = [];
        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $active[(int) $id] = true;
            }
        }

        return $active;
    }

    /** @return Collection<int, \stdClass> */
    public function protocolCandidates(int $procurementId): Collection
    {
        return DB::table('prc_documents')
            ->where('procurement_id', $procurementId)
            ->whereNull('removed_at')
            ->whereNotNull('current_version_id')
            ->get(['current_version_id', 'title', 'kind', 'external_id']);
    }

    public function catalogDocument(int $document): Document
    {
        return Document::query()->procurementCatalog()->findOrFail($document);
    }

    public function downloadableBlob(?DocumentVersion $version): ?DocumentBlob
    {
        return $version?->blob()->whereNull('deletion_marked_at')->first();
    }

    public function versionWithDocument(int $id): ?DocumentVersion
    {
        return DocumentVersion::query()->with('document')->find($id);
    }
}
