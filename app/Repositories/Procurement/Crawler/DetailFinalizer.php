<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Dto\Procurement\Acquisition\Control\LockedProcurement;
use App\Dto\Procurement\Acquisition\Control\RefreshPolicy;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Details\CommonInfoData;
use App\Dto\Procurement\Details\CommonInfoSnapshot;
use App\Dto\Procurement\Parsing\Primitives\EventClassificationRule;
use App\Dto\Procurement\Parsing\Rules\DetailRuleSetDto;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\DetailSnapshotStatus;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Parsing\ParsingRuleSetDisabled;
use App\Exceptions\Procurement\Parsing\ParsingRuleSetUnavailable;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentReferenceLocks;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileRepository;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\ProcurementDetailStoreRepository;
use App\Services\Procurement\Acquisition\Detail\HeadSnapshot;
use App\Services\Procurement\Acquisition\Detail\IdentityResolver;
use App\Services\Procurement\Acquisition\Detail\SnapshotFinalizer;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionProvenance;
use App\Services\Procurement\Acquisition\Status\UnmappedStatusReporter;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Detail\CommonInfoProcessor;
use App\Services\Procurement\Detail\EventJournalProcessor;
use App\Services\Procurement\Detail\SupplierResultsProcessor;
use App\Services\Procurement\Parsing\ParsingRuleSetResolver;
use App\Services\Procurement\Process\Contracts\PublicationLocks;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StagePublicationRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class DetailFinalizer implements StagePublicationPreparation, StagePublicationRepository
{
    public function __construct(private DetailSnapshotRepository $parts, private SnapshotFinalizer $snapshots,
        private IdentityResolver $identities, private HeadSnapshot $heads, private CommonInfoProcessor $common,
        private EventJournalProcessor $events, private SupplierResultsProcessor $results,
        private UnmappedStatusReporter $unknown, private RefreshPolicy $policy,
        private DocumentCatalogRepository $documents, private RefreshRepository $refreshes,
        private ?PackageMembershipEventRepository $membershipEvents = null,
        private ?LotProfileRepository $lotProfiles = null,
        private ?ProcurementDetailStoreRepository $detailStore = null) {}

    public function preparePublication(ValidatedStageResult $result): void
    {
        if (! $result instanceof DetailResult) {
            throw new \InvalidArgumentException('Detail result required.');
        }
        $snapshot = $result->snapshot;
        $complete = $this->completeParts($snapshot);
        $results = isset($complete['results']) ? $snapshot->results : null;
        // Older checkpoints can contain flattened bids that were incorrectly marked complete.
        if ($results?->hasMultipleWinners()) {
            throw new PublicationBlocked(BlockedReason::PolicyReview);
        }
        if (isset($complete['events'])) {
            $patterns = $this->resolveEventPatterns($snapshot->identity);
            $this->events->ensurePartitions($snapshot->events, $patterns);
        }
        if ($results !== null) {
            $this->results->ensurePartitions(data: $results, observedAt: Carbon::instance($result->observedAt));
        }
    }

    public function publicationLocks(WorkInput $input, ValidatedStageResult $result): PublicationLocks
    {
        if (! $input instanceof DetailInput || ! $result instanceof DetailResult) {
            throw new \InvalidArgumentException('Detail result required.');
        }
        $p = Procurement::query()->findOrFail($input->procurementId);

        return new DocumentReferenceLocks($p->platform_id, $p->id, $result->snapshot->documents);
    }

    public function afterSuccessors(WorkInput $input, WorkId $workId,
        ProcessUuid $eventId, ProcessUuid $projectionId): void {}

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        if (! $input instanceof DetailInput || ! $progress instanceof DetailProgress) {
            throw new \InvalidArgumentException('Detail checkpoint required.');
        }
        $this->parts->progress($input, $progress);
        if ($progress->desktopTaskId !== null) {
            $desktopTasks = app(AgeltoBrowseHubTasks::class);
            if ($progress->desktopTaskRejected) {
                $desktopTasks->markDetailTaskRejectedForProcurementLocked(
                    $input->procurementId,
                    StageCode::Detail->value,
                    $progress->desktopTaskId,
                    'detail_part_partial',
                    'Detail part parsed as incomplete; slot released for next logical attempt.',
                );
            } else {
                $desktopTasks->markDetailTaskConsumedForProcurementLocked(
                    $input->procurementId,
                    StageCode::Detail->value,
                    $progress->desktopTaskId,
                );
            }
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Fenced detail publication');
        if (! $input instanceof DetailInput || ! $result instanceof DetailResult) {
            throw new \InvalidArgumentException('Detail result required.');
        }
        $p = Procurement::query()->findOrFail($input->procurementId);
        $request = $this->parts->request($p->id, $input->intentId);
        if ($request->identity->toArray() !== $result->snapshot->identity->toArray()) {
            throw new \InvalidArgumentException('Detail result identity mismatch.');
        }
        $identity = $this->identities->resolve($p->registry_id, $request->identity);
        $tx = LedgerRow::one('SELECT txid_current()::text AS id') ?? throw new \LogicException('Missing tx');
        $s = $result->snapshot;
        $complete = $this->completeParts($s);
        $observedAt = Carbon::instance($result->observedAt);
        $hasAttributes = isset($complete['attributes']);
        $extension = $hasAttributes ? $s->extension : null;
        if ($extension !== null && $this->hasPart($s, 'extension') && ! isset($complete['extension'])) {
            $extension = $this->heads->mergeObservedExtension($p, $s->identity, $extension);
        }
        $p = $this->snapshots->persistLocked($this->heads->make(
            p: $p,
            identity: $s->identity,
            title: $hasAttributes ? $s->title : null,
            stage: $hasAttributes && trim($s->sourceStage) !== '' ? $s->sourceStage : null,
            extension: $extension,
            initialPrice: $hasAttributes ? $s->initialPrice : null,
            regionCode: $hasAttributes ? $s->regionCode : null,
        ),
            new LockedProcurement($identity, $p, $tx->string('id')),
            processRunId: AcquisitionProvenance::runFor($input), observedAt: $observedAt);
        $hasItemsPart = $this->hasPart($s, 'items');
        $hasFinancingPart = $this->hasPart($s, 'financing');
        $hasLotsPart = $this->hasPart($s, 'lots');
        $itemsComplete = $hasItemsPart ? isset($complete['items']) : isset($complete['attributes']);
        $financingComplete = $hasFinancingPart ? isset($complete['financing']) : isset($complete['attributes']);
        $lotsComplete = $hasLotsPart ? isset($complete['lots']) : isset($complete['attributes']);
        $this->common->process($p, new CommonInfoSnapshot(
            status: isset($complete['attributes']) ? DetailSnapshotStatus::Complete : DetailSnapshotStatus::Incomplete,
            commonInfo: new CommonInfoData(extension: $extension, financingRows: $s->financing, items: $s->items, lots: $s->lots),
            parties: $s->parties,
            partiesComplete: isset($complete['parties']),
            itemsComplete: $itemsComplete,
            financingComplete: $financingComplete,
            lotsComplete: $lotsComplete,
        ));
        if (isset($complete['events'])) {
            $patterns = $this->resolveEventPatterns($s->identity, $p->id);
            $this->events->storePrepared(procurement: $p, entries: $s->events, patterns: $patterns);
        }
        if ($s->results !== null && isset($complete['results'])) {
            $this->results->storePrepared(procurement: $p, data: $s->results, observedAt: $observedAt);
        }
        $references = [];
        $membershipDeltas = [];
        foreach ($s->documents as $reference) {
            $upsert = $this->documents->upsertReferenceWithDelta(
                procurement: $p,
                reference: $reference,
                accessPolicyHash: $input->accessPolicyHash,
                sourceRevisionRef: $s->sourceRevision,
                observedAt: $result->observedAt,
            );
            $references[] = $upsert->result->reference->value;
            if ($upsert->membershipEvent !== null) {
                $membershipDeltas[] = $upsert->membershipEvent;
            }
        }
        if (isset($complete['documents'])) {
            foreach ($this->documents->reconcileWithDeltas(
                procurementId: $p->id,
                active: $references,
                sourceRevisionRef: $s->sourceRevision,
                observedAt: $result->observedAt,
            ) as $delta) {
                $membershipDeltas[] = $delta;
            }
        }
        $activeIntentId = LedgerRow::one(
            "SELECT intent_id FROM prc_process_work WHERE procurement_id=? AND stage='".StageCode::Detail->value."' AND state='".WorkState::Running->value."' AND intent_id IS NOT NULL ORDER BY updated_at DESC, id DESC LIMIT 1",
            [$p->id],
        )?->string('intent_id') ?? $input->intentId->value;
        $this->parts->progress($input, $result->progress);
        if ($result->desktopTaskId !== null) {
            app(AgeltoBrowseHubTasks::class)->markDetailTaskConsumedForProcurementLocked(
                $input->procurementId,
                StageCode::Detail->value,
                $result->desktopTaskId,
            );
        }
        if ($activeIntentId !== $input->intentId->value) {
            $this->parts->saveRequest($p->id, $input->expectedHeadGeneration, new ProcessUuid($activeIntentId), $request);
        }
        $this->parts->savePublished($p->id, $input->expectedHeadGeneration, new ProcessUuid($activeIntentId), $result, $s->sourceRevision);
        $this->unknown->record($p);
        if (DB::update(
            "UPDATE prc_operation_intents
             SET state = '".IntentState::Terminal->value."',
                 next_due_at = clock_timestamp() + make_interval(secs =>
                     CASE WHEN EXISTS (
                         SELECT 1 FROM prc_procurements p
                         WHERE p.id = ?
                           AND p.source_updated_has_day_precision = true
                           AND p.source_updated_before IS NOT NULL
                           AND clock_timestamp() < p.source_updated_before
                     ) THEN ?::integer ELSE ?::integer END
                 )
             WHERE id = ? AND state = '".IntentState::Active->value."'",
            [$p->id, $this->policy->sameDayDetailSeconds, $this->policy->detailSeconds, $activeIntentId],
        ) !== 1) {
            throw new \LogicException('Detail intent fence failed.');
        }
        // A verified control read already checked the first tab. Preserve an existing
        // due trigger, and keep immediate verification for legacy or incomplete evidence.
        $observedStage = $result->progress->parts !== [] && $hasAttributes
            && trim($s->title) !== '' && trim($s->sourceStage) !== ''
            && (! $this->hasPart($s, 'source_stage') || isset($complete['source_stage']));
        $delay = $observedStage ? $this->refreshes->statusSeconds($p) : 0;
        DB::update("UPDATE prc_procurements SET next_status_due_at=clock_timestamp()+(? * interval '1 second')
            WHERE id=? AND next_status_due_at IS NULL", [$delay, $p->id]);

        if ($membershipDeltas !== []) {
            ($this->membershipEvents ?? app(PackageMembershipEventRepository::class))
                ->scheduleAfterCommit($membershipDeltas);
        }

        $lotProfileInputs = ($this->detailStore ?? app(ProcurementDetailStoreRepository::class))
            ->buildLotProfileInputs($p, $result->observedAt);
        ($this->lotProfiles ?? app(LotProfileRepository::class))
            ->scheduleAfterCommit($p->id, $lotProfileInputs);

        return [];
    }

    /** @return array<string, true> */
    private function completeParts(ProcurementSnapshot $snapshot): array
    {
        $complete = [];
        foreach ($snapshot->parts as $part) {
            if (in_array($part->completeness, [Completeness::Complete, Completeness::CompleteEmpty], true)) {
                $complete[$part->name] = true;
            }
        }

        return $complete;
    }

    private function hasPart(ProcurementSnapshot $snapshot, string $name): bool
    {
        foreach ($snapshot->parts as $part) {
            if ($part->name === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<EventClassificationRule>|null
     */
    private function resolveEventPatterns(SourceIdentity $identity, ?int $procurementId = null): ?array
    {
        $row = $procurementId !== null
            ? LedgerRow::one(
                'SELECT p.platform_id, pl.code AS platform_code, r.code AS registry_code
                 FROM prc_procurements p
                 JOIN prc_platforms pl ON pl.id = p.platform_id
                 LEFT JOIN prc_registries r ON r.id = p.registry_id
                 WHERE p.id = ?',
                [$procurementId],
            )
            : LedgerRow::one(
                'SELECT p.platform_id, pl.code AS platform_code, r.code AS registry_code
                 FROM prc_procurements p
                 JOIN prc_platforms pl ON pl.id = p.platform_id
                 LEFT JOIN prc_registries r ON r.id = p.registry_id
                 WHERE pl.code = ? AND p.source_identity_type = ? AND p.source_identity_value = ?
                 LIMIT 1',
                [$identity->platform->value, $identity->type->value, $identity->value->value],
            );

        $platformId = $row?->int('platform_id');
        $platformCode = $row?->string('platform_code') ?? $identity->platform->value;
        $registryCode = $row?->nullableString('registry_code');

        if ($platformId === null) {
            $platformRow = LedgerRow::one('SELECT id FROM prc_platforms WHERE code = ?', [$platformCode]);
            if ($platformRow === null) {
                return null;
            }
            $platformId = $platformRow->int('id');
        }

        try {
            $resolved = app(ParsingRuleSetResolver::class)->resolveForPlatformId(
                platformId: $platformId,
                platformCode: $platformCode,
                stage: StageCode::Detail,
                registryCode: $registryCode,
            );

            $rules = $resolved?->rules;

            return $rules instanceof DetailRuleSetDto ? $rules->eventJournal?->classifications : null;
        } catch (ParsingRuleSetDisabled|ParsingRuleSetUnavailable) {
            return null;
        }
    }
}
