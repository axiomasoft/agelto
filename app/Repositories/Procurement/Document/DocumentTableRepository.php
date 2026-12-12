<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Models\Procurement\Document\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class DocumentTableRepository
{
    /** @return Builder<Document> */
    public function catalog(): Builder
    {
        return Document::query()->procurementCatalog();
    }

    /** @return Builder<Document> */
    public function children(): Builder
    {
        return Document::query();
    }

    /**
     * @param  Builder<Document>  $query
     * @param  Builder<Document>  $children
     * @return Builder<Document>
     */
    public function withChildren(Builder $query, Builder $children): Builder
    {
        $visibleChildCounts = $children
            ->selectRaw('parent_document_id, count(*) AS cnt')
            ->whereNotNull('parent_document_id')
            ->groupBy('parent_document_id');

        return $query
            ->with([
                'parentDocument',
                'deduplicatedByDocument',
                'latestVersion',
                'currentVersion.currentAnalysisRun',
            ])
            ->leftJoinSub(
                $visibleChildCounts,
                'visible_child_counts',
                'visible_child_counts.parent_document_id',
                '=',
                'prc_documents.id',
            )
            ->select('prc_documents.*')
            ->selectRaw('COALESCE(visible_child_counts.cnt, 0) AS child_documents_count')
            ->selectRaw("EXISTS (SELECT 1 FROM prc_document_representations r WHERE r.document_version_id = prc_documents.current_version_id AND r.meta->>'reused_from_representation_id' IS NOT NULL) AS has_reused_prepare")
            ->withCasts([
                'child_documents_count' => 'integer',
                'has_reused_prepare' => 'boolean',
            ]);
    }

    private const string FORMAT = 'lower(trim(prc_documents.extension))';

    /** @param Builder<Document> $query
     * @return array<array-key,string>
     */
    public function formats(Builder $query): array
    {
        $extension = self::FORMAT;

        $formats = $query
            ->toBase()
            ->selectRaw("{$extension} as format_key, upper(trim(prc_documents.extension)) as format_label")
            ->whereRaw("{$extension} <> ''")
            ->distinct()
            ->orderBy('format_key')
            ->pluck('format_label', 'format_key');

        $options = [];
        foreach ($formats as $key => $label) {
            if (! is_string($label)) {
                throw new \LogicException('Invalid document format label.');
            }
            $options[$key] = $label;
        }

        return $options;
    }

    /** @param Builder<Document> $query
     * @param  array<array-key,mixed>  $formats
     */
    public function filterFormats(Builder $query, array $formats): void
    {
        $extension = self::FORMAT;
        $query->whereIn(DB::raw($extension), $formats);
    }

    /** @param Builder<Document> $visible
     * @return Collection<int,Document> */
    public function withAnalysisEvidence(Builder $visible, int $procurementId): Collection
    {
        return $visible
            ->where('procurement_id', $procurementId)
            ->where(function (Builder $query): void {
                $query->whereHas('estimates')
                    ->orWhereHas('analysisRuns');
            })
            ->with(['parentDocument.parentDocument', 'latestVersion'])
            ->orderBy('id')
            ->get();
    }

    /** @param Builder<Document> $visible */
    public function containsDocument(Builder $visible, int $id): bool
    {
        return $visible->whereKey($id)->exists();
    }
}
