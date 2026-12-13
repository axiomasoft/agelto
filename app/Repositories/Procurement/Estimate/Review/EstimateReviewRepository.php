<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Review;

use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use Illuminate\Support\Facades\DB;

final readonly class EstimateReviewRepository
{
    /**
     * Сначала фиксируем текущую версию документа и выбранную публикацию.
     * Новый запуск может ещё выполняться, а прежний оставаться основным.
     *
     * @param  list<int>  $estimateIds
     * @return array<int, Analysis> Активный разбор по идентификатору сметы
     */
    public function lockForReview(array $estimateIds): array
    {
        CallerTransaction::require('Estimate review locks');
        if ($estimateIds === []) {
            return [];
        }
        $documentIds = Estimate::query()
            ->publicPlatform()
            ->join('prc_document_versions as v', 'v.id', '=', 'prc_estimates.document_version_id')
            ->whereIn('prc_estimates.id', $estimateIds)
            ->distinct()
            ->pluck('v.document_id');
        if ($documentIds->isEmpty()) {
            return [];
        }
        $versionIds = DB::table('prc_documents')
            ->whereIn('id', $documentIds)
            ->whereNull('removed_at')
            ->whereNotNull('current_version_id')
            ->orderBy('id')->lockForUpdate()->pluck('current_version_id');
        if ($versionIds->isEmpty()) {
            return [];
        }
        $published = DB::table('prc_document_versions')
            ->whereIn('id', $versionIds)
            ->orderBy('id')->lockForUpdate()->pluck('published_analysis_run_id', 'id');
        $analyses = Analysis::query()
            ->whereIn('document_version_id', $versionIds)
            ->where('step', AnalysisStep::Extraction)
            ->whereNull('superseded_at')
            ->where('status', AnalysisStatus::Succeeded)
            ->orderBy('id')->lockForUpdate()
            ->get(['id', 'document_version_id', 'analysis_run_id', 'step', 'review_status'])
            ->keyBy('id');
        $extractions = $analyses->keyBy('document_version_id');
        $estimates = Estimate::query()
            ->publicPlatform()
            ->whereIn('id', $estimateIds)
            ->whereIn('document_version_id', $versionIds)
            ->orderBy('id')->lockForUpdate()
            ->get(['id', 'document_version_id', 'analysis_id', 'analysis_run_id']);

        $locked = [];
        foreach ($estimates as $estimate) {
            $version = $estimate->document_version_id;
            $analysis = $estimate->analysis_id !== null
                ? $analyses->get($estimate->analysis_id)
                : $extractions->get($version);
            if ($analysis === null || $analysis->document_version_id !== $version
                || $analysis->analysis_run_id !== $estimate->analysis_run_id
                || $published->get($version) !== $estimate->analysis_run_id) {
                continue;
            }
            $locked[$estimate->id] = $analysis;
        }

        return $locked;
    }

    /** @param list<int> $estimateIds Идентификаторы из lockForReview */
    public function verifyLocked(array $estimateIds, int $actorId): int
    {
        CallerTransaction::require('Estimate verification');
        if ($estimateIds === []) {
            return 0;
        }

        $now = now();

        return DB::table('prc_estimates')
            ->whereIn('id', $estimateIds)
            ->whereNull('verified_at')
            ->update([
                'verified_at' => $now,
                'verified_by' => $actorId,
                'updated_at' => $now,
            ]);
    }

    public function hasUnverifiedSiblings(Analysis $analysis): bool
    {
        // Тот же набор, который GoldExampleRecorder читает при подтверждении.
        // При противоречивой привязке версии автоматически подтверждать нельзя.
        return $analysis->estimates()
            ->where(static fn ($query) => $query->whereNull('verified_at')
                ->orWhere('document_version_id', '<>', $analysis->document_version_id))
            ->exists();
    }
}
