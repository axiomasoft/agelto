<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Pipeline\AnalysisRangeCodec;
use App\Services\Procurement\Extraction\Pipeline\WindowPlanner;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;

/** Required source ranges are declared before generation, never inferred from successful chunks. */
final readonly class AnalysisPlanRepository
{
    public function __construct(private AnalysisRepository $analyses) {}

    /** Called only after accepted discovery progress and its receipt consumption committed. */
    public function sealDiscoveryLocked(AnalysisRunSnapshot $run, DiscoveryCheckpoint $discovery, bool $mappedSheets = false, bool $deterministic = false): void
    {
        CallerTransaction::require('Accepted source discovery');
        $source = $run->source ?? throw new \InvalidArgumentException('Independent source required.');
        $discovery->assertPartition($source);
        if ($discovery->pending !== [] || $source->representationHash != $run->representationHash) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $assignments = $discovery->assignments;
        ksort($assignments, SORT_NUMERIC);
        $groups = [];
        $previous = 1;
        foreach ($assignments as $page => $ordinal) {
            if (($page === 0 && $ordinal !== 1) || $ordinal < $previous || $ordinal > $previous + 1) {
                throw new PublicationBlocked(BlockedReason::SemanticReviewRequired);
            }
            $groups[$ordinal][] = $page;
            $previous = $ordinal;
        }
        $declarations = [];
        $windows = [];
        $manifest = $source->positions;
        $positionGroups = [];
        if ($manifest !== null && $manifest->confidence !== 'unknown') {
            // Discovery владеет границами смет. Позиция, пересёкшая границу
            // технических страниц TextGrid, принадлежит странице начала.
            // Два листа могут оказаться на одной технической странице. Для
            // ColumnMapper единицей сметы является лист в исходном порядке.
            $bySheet = $mappedSheets && str_starts_with($manifest->entries[0]->containerKey ?? '', 'sheet:');
            if ($bySheet) {
                $groups = [];
            }
            $sheetOrdinals = [];
            foreach ($manifest->entries as $id => $entry) {
                $page = intdiv($manifest->span($id)[0], 100000);
                $ordinal = $assignments[$page] ?? throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                if ($bySheet) {
                    $ordinal = $sheetOrdinals[$entry->containerKey] ??= count($sheetOrdinals) + 1;
                    if ($ordinal < count($sheetOrdinals)) {
                        throw new PublicationBlocked(BlockedReason::SemanticReviewRequired);
                    }
                    $groups[$ordinal][] = $page;
                }
                $positionGroups[$ordinal][] = $id;
            }
            if (array_keys($positionGroups) !== array_keys($groups)) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
        }
        foreach ($groups as $ordinal => $pages) {
            $required = new PageRange($pages[0], $pages[count($pages) - 1] + 1);
            if ($source->logicalPageLines === PageSourceManifest::GRID_WINDOW_LINES) {
                $required = $source->gridRange($required);
            }
            if (isset($positionGroups[$ordinal])) {
                $ids = $positionGroups[$ordinal];
                $required = new PositionRange($ids[0], $ids[count($ids) - 1] + 1);
            }
            if ($deterministic) {
                $declarations[] = ['estimate_ordinal' => $ordinal, 'required' => $required->fields(), 'windows' => []];

                continue;
            }
            $plan = (new WindowPlanner)->plan($run, $ordinal, $required, $required instanceof PageRange ? $source->anchorsFor($required) : []);
            array_push($windows, ...$plan->windows);
            $declarations[] = ['estimate_ordinal' => $ordinal, 'required' => $required->fields(),
                'windows' => array_map(static fn ($w): string => $w->id->value, $plan->windows)];
        }
        $json = CanonicalJson::encode(['source' => $source->fields(), 'estimates' => $declarations]);
        $row = LedgerRow::one('SELECT declared_coverage::text AS coverage,declared_coverage_schema_version AS version FROM prc_analysis_runs WHERE id=?', [$run->id->value]);
        if ($row === null || $row->int('version') !== ($manifest === null ? 2 : 3)) {
            throw new \InvalidArgumentException('Independent page source was not sealed before the first call.');
        }
        $old = PayloadReader::json($row->string('coverage'));
        if (! $old->isNull('estimates')) {
            if (CanonicalJson::encode($old->object) !== $json) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            return;
        }
        if ($declarations === [] || count($declarations) > 128 || count($windows) > 4096) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        if (! $deterministic) {
            $this->analyses->storeWindowsLocked($run, $windows);
        }
        if (DB::update("UPDATE prc_analysis_runs SET declared_coverage=?::jsonb WHERE id=? AND declared_coverage_schema_version IN (2,3) AND declared_coverage->'estimates'='null'::jsonb", [$json, $run->id->value]) !== 1) {
            throw new \LogicException('Source discovery sealing CAS failed.');
        }
    }

    /**
     * Caller owns the document/version/run subjects. All windows must already be persisted.
     *
     * @param  list<AnalysisWindowPlan>  $plans
     */
    public function sealLocked(AnalysisRunSnapshot $run, array $plans): void
    {
        CallerTransaction::require('Analysis source coverage declaration');
        if ($plans === [] || count($plans) > 128) {
            throw new \InvalidArgumentException('A bounded independent source plan is required.');
        }
        $stored = $this->analyses->windowsForRun($run);
        $declarations = [];
        foreach ($plans as $plan) {
            if ($plan->run != $run || isset($declarations[$plan->estimateOrdinal])) {
                throw new \InvalidArgumentException('Conflicting source plan identity.');
            }
            foreach ($plan->windows as $window) {
                if (($stored[$window->id->value] ?? null) != $window) {
                    throw new \InvalidArgumentException('Source plan window drift.');
                }
                unset($stored[$window->id->value]);
            }
            $declarations[$plan->estimateOrdinal] = ['estimate_ordinal' => $plan->estimateOrdinal,
                'required' => $plan->required->fields(), 'windows' => array_map(static fn ($w): string => $w->id->value, $plan->windows)];
        }
        if ($stored !== []) {
            throw new \InvalidArgumentException('Undeclared analysis windows.');
        }
        ksort($declarations);
        $json = CanonicalJson::encode(['estimates' => array_values($declarations), ...($run->source === null ? [] : ['source' => $run->source->fields()])]);
        $row = LedgerRow::one('SELECT declared_coverage,declared_coverage_schema_version FROM prc_analysis_runs WHERE id=?', [$run->id->value]);
        if ($row !== null && $row->nullableString('declared_coverage') !== null) {
            if ($run->source !== null && in_array($row->int('declared_coverage_schema_version'), [2, 3], true)
                && DB::update("UPDATE prc_analysis_runs SET declared_coverage=?::jsonb WHERE id=? AND declared_coverage->'estimates'='null'::jsonb
                    AND NOT EXISTS (SELECT 1 FROM prc_analysis_llm_requests WHERE analysis_run_id=?)", [$json, $run->id->value, $run->id->value]) === 1) {
                return;
            }
            if ($row->int('declared_coverage_schema_version') !== ($run->source === null ? 1 : ($run->source->positions === null ? 2 : 3)) || CanonicalJson::encode(json_decode($row->string('declared_coverage'), flags: JSON_THROW_ON_ERROR)) !== $json) {
                throw new \InvalidArgumentException('Declared source coverage is immutable.');
            }

            return;
        }
        if (LedgerRow::one('SELECT 1 AS found FROM prc_analysis_llm_requests WHERE analysis_run_id=? LIMIT 1', [$run->id->value]) !== null
            || DB::update('UPDATE prc_analysis_runs SET declared_coverage=?::jsonb,declared_coverage_schema_version=1 WHERE id=? AND declared_coverage IS NULL', [$json, $run->id->value]) !== 1) {
            throw new \InvalidArgumentException('Source coverage must be sealed before the first provider operation.');
        }
    }

    /**
     * @param  list<AnalysisWindowPlan>  $sourcePlans
     * @return non-empty-list<AnalysisWindowPlan>
     */
    public function copyPlansLocked(array $sourcePlans, AnalysisRunSnapshot $targetRun): array
    {
        CallerTransaction::require('Analysis window plan copy');
        if ($sourcePlans === []) {
            throw new \InvalidArgumentException('Cannot copy an empty source plan.');
        }
        $basis = $sourcePlans[0]->run;
        if ($basis->representationHash != $targetRun->representationHash || $basis->recipe->preparationHash != $targetRun->recipe->preparationHash) {
            throw new \InvalidArgumentException('Source plan representation mismatch.');
        }
        $plans = [];
        $allWindows = [];
        foreach ($sourcePlans as $original) {
            if ($original->run != $basis) {
                throw new \InvalidArgumentException('Cannot combine windows from different analysis runs.');
            }
            // При смене модели сохраняем границы сметы, но вместимость окна
            // вычисляем из бюджета нового рецепта. План донора не меняется.
            if ($original->required instanceof PositionRange && $targetRun->recipe->hash != $basis->recipe->hash) {
                $plan = (new WindowPlanner)->plan($targetRun, $original->estimateOrdinal, $original->required, []);
                array_push($allWindows, ...$plan->windows);
                $plans[] = $plan;

                continue;
            }
            $windows = [];
            foreach ($original->windows as $source) {
                $window = new AnalysisWindowSnapshot(
                    ProcessUuid::derived('analysis-window:'.$targetRun->id->value.':'.$source->windowKey),
                    $targetRun,
                    $source->windowKey,
                    $source->range,
                    $source->estimateOrdinal,
                    $source->sourceAnchors,
                );
                $windows[] = $window;
                $allWindows[] = $window;
            }
            $plans[] = new AnalysisWindowPlan($targetRun, $original->estimateOrdinal, $original->required, $windows);
        }
        $this->analyses->storeWindowsLocked($targetRun, $allWindows);
        $this->sealLocked($targetRun, $plans);

        return $plans;
    }

    /**
     * Проверка отдельного окна не должна загружать все соседние окна перед каждым ответом.
     * Ранний выход разрешает лишь пропустить ремонт. Разрешить его может только полный план.
     */
    public function planForWindow(AnalysisWindowSnapshot $window, bool $singleOnly = false): ?AnalysisWindowPlan
    {
        if ($singleOnly && LedgerRow::one(
            "SELECT id FROM prc_analysis_windows WHERE run_id=? AND id<>? AND expected_coverage->>'estimate_ordinal'=? LIMIT 1",
            [$window->run->id->value, $window->id->value, (string) $window->estimateOrdinal],
        ) !== null) {
            return null;
        }
        foreach ($this->plans($window->run) as $plan) {
            if ($plan->estimateOrdinal === $window->estimateOrdinal && (! $singleOnly || count($plan->windows) === 1)
                && in_array($window, $plan->windows)) {
                return $plan;
            }
        }

        return null;
    }

    /** @return non-empty-list<AnalysisWindowPlan> */
    public function plans(AnalysisRunSnapshot $run): array
    {
        $visited = [];
        while (! isset($visited[$run->id->value])) {
            $visited[$run->id->value] = true;
            $row = LedgerRow::one('SELECT declared_coverage,declared_coverage_schema_version,reused_from_run_id FROM prc_analysis_runs WHERE id=?', [$run->id->value]);
            if ($row === null) {
                break;
            }
            $reusedFrom = $row->nullableString('reused_from_run_id');
            $declared = $row->nullableString('declared_coverage');
            $version = $row->nullableInt('declared_coverage_schema_version');
            if ($declared !== null && in_array($version, [1, 2, 3], true)) {
                $data = PayloadReader::json($declared);
                if ($version === 1 || ! $data->isNull('estimates')) {
                    $stored = $this->analyses->windowsForRun($run);
                    if ($stored !== [] || $reusedFrom === null) {
                        return $this->restorePlans($run, $data, $version !== 1, $stored);
                    }
                }
            }

            $nextId = $reusedFrom ?? ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue ? $run->basisRunId?->value : null);
            if ($nextId === null || isset($visited[$nextId])) {
                break;
            }
            $basis = $this->analyses->getRun(new ProcessUuid($nextId));
            // Копия может принадлежать другой версии документа, но имеет тот же рецепт.
            // У кандидата допустима смена модели, а версия документа должна совпасть.
            if ($basis->representationHash != $run->representationHash
                || ($reusedFrom !== null ? $basis->recipe->hash != $run->recipe->hash : $basis->documentVersionId !== $run->documentVersionId)) {
                throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            $run = $basis;
        }

        throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
    }

    /**
     * @param  array<string, AnalysisWindowSnapshot>  $stored
     * @return non-empty-list<AnalysisWindowPlan>
     */
    private function restorePlans(AnalysisRunSnapshot $run, PayloadReader $data, bool $pageSource, array $stored): array
    {
        $data->keys($pageSource ? ['source', 'estimates'] : ['estimates']);
        if ($pageSource && ($run->source === null || CanonicalJson::encode($run->source->fields()) !== CanonicalJson::encode($data->object('source')->object))) {
            throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        $plans = [];
        foreach ($data->list('estimates') as $entry) {
            if (! $entry instanceof \stdClass) {
                throw new \InvalidArgumentException('Invalid source estimate declaration.');
            }
            $estimate = new PayloadReader($entry);
            $estimate->keys(['estimate_ordinal', 'required', 'windows']);
            $range = $estimate->object('required');
            $required = AnalysisRangeCodec::restore($range);
            $positions = $run->source?->positions;
            $positionPlan = $positions !== null && $positions->confidence !== 'unknown';
            $grid = $run->source?->logicalPageLines === PageSourceManifest::GRID_WINDOW_LINES;
            if ($positionPlan !== ($required instanceof PositionRange) || ($grid || ! $pageSource) !== ($required instanceof RowRange)) {
                throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            $windows = [];
            foreach ($estimate->list('windows') as $id) {
                if (! is_string($id) || ! isset($stored[$id])) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                $windows[] = $stored[$id];
                unset($stored[$id]);
            }
            if ($windows === []) {
                // На полностью локальном базисе кандидат планирует окна заново.
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
            $plans[] = new AnalysisWindowPlan($run, $estimate->integer('estimate_ordinal'), $required, $windows);
        }
        if ($plans === [] || count($plans) > 128 || $stored !== []) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        if ($pageSource) {
            $cursor = 0;
            foreach ($plans as $i => $plan) {
                if ($plan->estimateOrdinal !== $i + 1 || $plan->required->start !== $cursor) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                $cursor = $plan->required->end;
            }
            $expected = match (true) {
                $plans[0]->required instanceof PositionRange => count($run->source->positions->entries ?? []),
                $plans[0]->required instanceof RowRange => $run->source->gridRange(new PageRange(0, $run->source->pageCount))->end,
                default => $run->source->pageCount,
            };
            if ($cursor !== $expected) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
        }

        return $plans;
    }
}
