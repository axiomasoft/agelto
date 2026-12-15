<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class EstimateSummaryRepository
{
    /** @param array<int,int> $missingTotalIds
     * @return Collection<int, \stdClass> */
    public function rootFallbacks(array $missingTotalIds): Collection
    {
        return DB::table('prc_estimate_totals')
            ->whereIn('estimate_id', $missingTotalIds)
            ->whereNull('parent_id')
            ->groupBy('estimate_id')
            ->selectRaw('estimate_id, CASE WHEN count(*) = 1 THEN min(amount) END AS amount')
            ->get();
    }

    /** @param array<int,int> $versionIds
     * @return Collection<int,mixed> */
    public function reusedVersions(array $versionIds): Collection
    {
        return DB::table('prc_document_representations')
            ->whereIn('document_version_id', $versionIds)
            ->whereRaw("meta->>'reused_from_representation_id' IS NOT NULL")
            ->distinct()
            ->pluck('document_version_id');
    }

    /** @return Builder<Document> */
    public function documents(int $procurementId): Builder
    {
        return Document::query()
            ->publicPlatform()
            ->with(['currentVersion.currentAnalysisRun'])
            ->where('procurement_id', $procurementId)
            ->whereNull('removed_at')
            ->whereRaw(
                'NOT EXISTS (SELECT 1 FROM prc_procurement_documents pd WHERE pd.procurement_id = ? AND pd.document_id = prc_documents.id AND pd.removed_at IS NOT NULL)',
                [$procurementId],
            );
    }

    /** @param array<int,int> $documentIds
     * @return Builder<Document>
     */
    public function titles(array $documentIds): Builder
    {
        return Document::query()
            ->procurementCatalog()
            ->whereNull('removed_at')
            ->whereIn('id', $documentIds);
    }

    /** @param Builder<Estimate> $query
     * @return EloquentCollection<int,Estimate>
     */
    public function currentEstimates(Builder $query, int $procurementId): EloquentCollection
    {
        return $query
            ->primary()
            ->with(['documentVersion:id,document_id', 'analysisRun'])
            ->where('procurement_id', $procurementId)
            ->whereHas('documentVersion.document', static function ($documents) use ($procurementId): void {
                $documents->whereNull('removed_at')
                    ->whereColumn('prc_documents.current_version_id', 'prc_document_versions.id')
                    ->whereRaw(
                        'NOT EXISTS (SELECT 1 FROM prc_procurement_documents pd WHERE pd.procurement_id = ? AND pd.document_id = prc_documents.id AND pd.removed_at IS NOT NULL)',
                        [$procurementId],
                    );
            })
            ->orderBy('id')
            ->get();
    }

    public function procurementCount(int $id): int
    {
        return Estimate::query()->where('procurement_id', $id)->count();
    }
}
