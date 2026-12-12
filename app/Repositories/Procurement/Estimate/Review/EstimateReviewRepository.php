<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Review;

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class EstimateReviewRepository
{
    /** @param array<int,int> $estimateIds
     * @return Collection<int, Estimate>
     */
    public function lockForReview(array $estimateIds): Collection
    {
        $owningRows = DB::table('prc_estimates as e')
            ->join('prc_ai_analyses as a', 'a.id', '=', 'e.analysis_id')
            ->whereIn('e.id', $estimateIds)
            ->whereNotNull('e.analysis_id')
            ->select(['a.id as analysis_id', 'a.document_version_id'])
            ->distinct()
            ->get();

        /** @var list<int> $versionIds */
        $versionIds = $owningRows->pluck('document_version_id')
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        if ($versionIds !== []) {
            DocumentVersion::query()->whereIn('id', $versionIds)->orderBy('id')->lockForUpdate()->get();
        }

        /** @var list<int> $analysisIds */
        $analysisIds = $owningRows->pluck('analysis_id')
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        if ($analysisIds !== []) {
            Analysis::query()->whereIn('id', $analysisIds)->orderBy('id')->lockForUpdate()->get();
        }

        return Estimate::query()
            ->publicPlatform()
            ->whereIn('id', $estimateIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function verify(int $id, int $actorId): void
    {
        DB::table('prc_estimates')
            ->where('id', $id)
            ->whereNull('verified_at')
            ->update([
                'verified_at' => now(),
                'verified_by' => $actorId,
                'updated_at' => now(),
            ]);
    }

    public function hasUnverifiedSiblings(int $analysisId): bool
    {
        return DB::table('prc_estimates')
            ->where('analysis_id', $analysisId)
            ->whereNull('verified_at')
            ->exists();
    }

    public function lockAnalysis(int $analysisId): ?Analysis
    {
        return Analysis::query()->lockForUpdate()->find($analysisId);
    }
}
