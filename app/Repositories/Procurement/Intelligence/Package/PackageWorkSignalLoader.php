<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Package;

use App\Dto\Procurement\Intelligence\Package\PackageReadCapabilities;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Пакетная загрузка сигналов активных и сбойных работ Process Core
 * по разрешённым стадиям без N+1 и без утечки скрытых анализов.
 *
 * Учитывает контракт владения `prc_process_work_owner_check`:
 * - `download` владеет `document_id`;
 * - `prepare` / `screening` владеют `document_version_id`;
 * - `extraction` владеет `analysis_window_id` или `analysis_run_id`;
 * - `publication` владеет `analysis_run_id`.
 */
final readonly class PackageWorkSignalLoader
{
    /** @var list<string> */
    private const array RELEVANT_STATES = [
        WorkState::Ready->value,
        WorkState::Admitted->value,
        WorkState::Running->value,
        WorkState::Deferred->value,
        WorkState::Blocked->value,
        WorkState::FailedItem->value,
    ];

    /**
     * @param  list<int>  $workingDocumentIds
     * @param  list<int>  $workingVersionIds
     * @return array{
     *     by_document: array<int, array{active: list<string>, failed: list<string>}>,
     *     by_version: array<int, array{active: list<string>, failed: list<string>}>
     * }
     */
    public function load(
        array $workingDocumentIds,
        array $workingVersionIds,
        PackageReadCapabilities $capabilities,
    ): array {
        if ($workingDocumentIds === []) {
            return ['by_document' => [], 'by_version' => []];
        }

        $query = $this->downloadWorksQuery($workingDocumentIds);

        if ($workingVersionIds !== []) {
            $query->unionAll($this->versionStageWorksQuery($workingVersionIds, $capabilities));

            if ($capabilities->canReadAnalyses || $capabilities->canReadEstimates) {
                $query->unionAll($this->runStageWorksQuery($workingVersionIds));
                $query->unionAll($this->windowExtractionWorksQuery($workingVersionIds));
            }
        }

        $rows = $query->get();

        /** @var array<int, array{active: list<string>, failed: list<string>}> $byDocument */
        $byDocument = [];
        /** @var array<int, array{active: list<string>, failed: list<string>}> $byVersion */
        $byVersion = [];

        foreach ($rows as $row) {
            $stage = is_string($row->stage) ? $row->stage : null;
            $state = is_string($row->state) ? $row->state : null;
            if ($stage === null || $state === null) {
                continue;
            }

            $isFailed = $state === WorkState::Blocked->value || $state === WorkState::FailedItem->value;
            $docId = $this->nullableInt($row->document_id);
            $verId = $this->nullableInt($row->document_version_id);

            if ($docId !== null) {
                $byDocument[$docId] ??= ['active' => [], 'failed' => []];
                if ($isFailed) {
                    $byDocument[$docId]['failed'][] = $stage;
                } else {
                    $byDocument[$docId]['active'][] = $stage;
                }
            }

            if ($verId !== null) {
                $byVersion[$verId] ??= ['active' => [], 'failed' => []];
                if ($isFailed) {
                    $byVersion[$verId]['failed'][] = $stage;
                } else {
                    $byVersion[$verId]['active'][] = $stage;
                }
            }
        }

        return ['by_document' => $byDocument, 'by_version' => $byVersion];
    }

    /**
     * @param  list<int>  $workingDocumentIds
     */
    private function downloadWorksQuery(array $workingDocumentIds): QueryBuilder
    {
        return DB::table('prc_process_work as w')
            ->selectRaw('w.document_id::bigint AS document_id, NULL::bigint AS document_version_id, w.stage, w.state')
            ->where('w.stage', StageCode::Download->value)
            ->whereIn('w.state', self::RELEVANT_STATES)
            ->whereIn('w.document_id', $workingDocumentIds);
    }

    /**
     * @param  list<int>  $workingVersionIds
     */
    private function versionStageWorksQuery(
        array $workingVersionIds,
        PackageReadCapabilities $capabilities,
    ): QueryBuilder {
        $stages = [StageCode::Prepare->value];
        if ($capabilities->canReadAnalyses) {
            $stages[] = StageCode::Screening->value;
        }

        return DB::table('prc_process_work as w')
            ->selectRaw('NULL::bigint AS document_id, w.document_version_id::bigint AS document_version_id, w.stage, w.state')
            ->whereIn('w.stage', $stages)
            ->whereIn('w.state', self::RELEVANT_STATES)
            ->whereIn('w.document_version_id', $workingVersionIds);
    }

    /**
     * @param  list<int>  $workingVersionIds
     */
    private function runStageWorksQuery(array $workingVersionIds): QueryBuilder
    {
        return DB::table('prc_process_work as w')
            ->join('prc_analysis_runs as r', 'r.id', '=', 'w.analysis_run_id')
            ->join('prc_document_versions as v', 'v.id', '=', 'r.document_version_id')
            ->selectRaw('NULL::bigint AS document_id, r.document_version_id::bigint AS document_version_id, w.stage, w.state')
            ->whereIn('w.stage', [StageCode::Extraction->value, StageCode::Publication->value])
            ->whereIn('w.state', self::RELEVANT_STATES)
            ->whereIn('r.document_version_id', $workingVersionIds)
            ->where('r.run_role', 'default')
            ->whereRaw('(v.current_analysis_run_id IS NULL OR r.id = v.current_analysis_run_id)');
    }

    /**
     * @param  list<int>  $workingVersionIds
     */
    private function windowExtractionWorksQuery(array $workingVersionIds): QueryBuilder
    {
        return DB::table('prc_process_work as w')
            ->join('prc_analysis_windows as aw', 'aw.id', '=', 'w.analysis_window_id')
            ->join('prc_analysis_runs as r', 'r.id', '=', 'aw.run_id')
            ->join('prc_document_versions as v', 'v.id', '=', 'r.document_version_id')
            ->selectRaw('NULL::bigint AS document_id, r.document_version_id::bigint AS document_version_id, w.stage, w.state')
            ->where('w.stage', StageCode::Extraction->value)
            ->whereIn('w.state', self::RELEVANT_STATES)
            ->whereIn('r.document_version_id', $workingVersionIds)
            ->where('r.run_role', 'default')
            ->whereRaw('(v.current_analysis_run_id IS NULL OR r.id = v.current_analysis_run_id)');
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
