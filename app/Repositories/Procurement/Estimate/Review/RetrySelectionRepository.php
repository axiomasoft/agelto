<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Review;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Models\Procurement\Estimate\Estimate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class RetrySelectionRepository
{
    /** @param list<string> $stages
     * @return Collection<int, \stdClass>
     */
    public function unretriedFailures(array $stages): Collection
    {
        return DB::table('prc_process_work as w')
            ->whereIn('w.stage', $stages)
            ->where('w.state', 'failed_item')
            ->whereNotExists(static function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('prc_process_work as s')
                    ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
            })
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(50)
            ->get(['w.id', 'w.transition_seq']);
    }

    /** @return Collection<int, Estimate> */
    public function discrepancies(): Collection
    {
        return Estimate::query()
            ->publicPlatform()
            ->primary()
            ->with('documentVersion:id,document_id')
            ->where('validation_status', EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value)
            ->whereHas('documentVersion.document', static function ($documents): void {
                $documents->whereNull('removed_at')
                    ->whereColumn('prc_documents.current_version_id', 'prc_document_versions.id');
            })
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'document_version_id']);
    }
}
