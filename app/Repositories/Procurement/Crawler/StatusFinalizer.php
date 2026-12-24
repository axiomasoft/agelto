<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Dto\Procurement\Acquisition\Control\LockedProcurement;
use App\Dto\Procurement\Acquisition\Control\StatusProgress;
use App\Dto\Procurement\Acquisition\Control\StatusResult;
use App\Dto\Procurement\Process\Inputs\StatusRefreshInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Acquisition\Detail\HeadSnapshot;
use App\Services\Procurement\Acquisition\Detail\IdentityResolver;
use App\Services\Procurement\Acquisition\Detail\SnapshotFinalizer;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionProvenance;
use App\Services\Procurement\Acquisition\Status\UnmappedStatusReporter;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class StatusFinalizer implements StageResultRepository
{
    public function __construct(private RefreshRepository $refreshes, private DetailSnapshotRepository $details,
        private SnapshotFinalizer $snapshots, private IdentityResolver $identities, private HeadSnapshot $heads,
        private UnmappedStatusReporter $unknown) {}

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        if (! $input instanceof StatusRefreshInput || ! $progress instanceof StatusProgress) {
            throw new \InvalidArgumentException('Status progress required.');
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Fenced status publication');
        if (! $input instanceof StatusRefreshInput || ! $result instanceof StatusResult) {
            throw new \InvalidArgumentException('Status result required.');
        }
        $intent = $this->refreshes->intent($input);
        $activeIntentId = LedgerRow::one(
            "SELECT intent_id FROM prc_process_work WHERE procurement_id=? AND stage='".StageCode::StatusRefresh->value."' AND state='".WorkState::Running->value."' AND intent_id IS NOT NULL ORDER BY updated_at DESC, id DESC LIMIT 1",
            [$input->procurementId],
        )?->string('intent_id') ?? $intent->value;
        $row = LedgerRow::one('SELECT expected_head_generation FROM prc_operation_intents WHERE id=?', [$activeIntentId]) ?? throw new \LogicException('Missing status intent.');
        $p = Procurement::query()->findOrFail($input->procurementId);
        $request = $this->details->request($p->id, $intent);
        if ($request->identity->toArray() !== $result->snapshot->identity->toArray()) {
            throw new \InvalidArgumentException('Status result identity mismatch.');
        }
        $this->details->saveStatus($p->id, $row->int('expected_head_generation'), new ProcessUuid($activeIntentId), $result, $result->snapshot->sourceRevision);
        $current = $p->head_generation === $row->int('expected_head_generation') && $p->status_cycle_seq === $input->cycleSeq;
        if ($current) {
            $oldHead = $p->head_generation;
            $identity = $this->identities->resolve($p->registry_id, $request->identity);
            $tx = LedgerRow::one('SELECT txid_current()::text AS id') ?? throw new \LogicException('Missing tx');
            $p = $this->snapshots->persistLocked($this->heads->make($p, $request->identity, $result->snapshot->title, $result->snapshot->sourceStage),
                new LockedProcurement($identity, $p, $tx->string('id')),
                processRunId: AcquisitionProvenance::runFor($input), observedAt: Carbon::instance($result->observedAt));
            $this->unknown->record($p);
            if ($p->head_generation !== $oldHead) {
                $intentTerminal = IntentState::Terminal->value;
                $stageDetail = StageCode::Detail->value;
                $subjectProcurements = SubjectKind::Procurement->value;
                DB::update("UPDATE prc_operation_intents SET next_due_at=clock_timestamp() WHERE subject_kind='{$subjectProcurements}'
                    AND subject_id=? AND stage='{$stageDetail}' AND state='{$intentTerminal}'", [(string) $p->id]);
            }
        }
        // A conflicting head is history-only and requests a new reconciliation cycle.
        $seconds = $current ? $this->refreshes->statusSeconds($p) : 0;
        DB::update("UPDATE prc_procurements SET next_status_due_at=clock_timestamp()+(? * interval '1 second') WHERE id=?", [$seconds, $p->id]);
        DB::update('UPDATE prc_status_refreshes SET source_version=?,observed_at=?,next_due_at=(SELECT next_status_due_at FROM prc_procurements WHERE id=?) WHERE id=?',
            [$result->snapshot->sourceRevision, $result->observedAt->format('Y-m-d H:i:s.uP'), $p->id, $intent->value]);
        if (DB::update("UPDATE prc_operation_intents SET state='".IntentState::Terminal->value."' WHERE id=? AND state='".IntentState::Active->value."'", [$activeIntentId]) !== 1) {
            throw new \LogicException('Status intent fence failed.');
        }
        if ($result->desktopTaskId !== null) {
            app(AgeltoBrowseHubTasks::class)->markDetailTaskConsumedForProcurementLocked(
                $input->procurementId,
                StageCode::StatusRefresh->value,
                $result->desktopTaskId,
            );
        }

        return [];
    }
}
