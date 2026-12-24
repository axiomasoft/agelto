<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Dto\Procurement\Acquisition\Control\RefreshPolicy;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummary;
use App\Dto\Procurement\Acquisition\Listing\ListingDetailReference;
use App\Dto\Procurement\Acquisition\Listing\ListingFacts;
use App\Dto\Procurement\Acquisition\Listing\ListingReceipt;
use App\Dto\Procurement\Acquisition\Listing\ListingResult;
use App\Dto\Procurement\Acquisition\Listing\ListingTask;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\ListingInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\ProcurementSnapshotData;
use App\Enums\Procurement\Crawler\ListingProofOutcome;
use App\Enums\Procurement\Platform\TerminalProof;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\AttemptTerminalKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Parsing\ParsingRuleSetDisabled;
use App\Exceptions\Procurement\Parsing\ParsingRuleSetUnavailable;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Acquisition\Detail\HeadSnapshot;
use App\Services\Procurement\Acquisition\Detail\IdentityResolver;
use App\Services\Procurement\Acquisition\Detail\SnapshotFinalizer;
use App\Services\Procurement\Acquisition\Listing\ListingPublicationLocks;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionProvenance;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Parsing\ParsingRuleSetResolver;
use App\Services\Procurement\Process\Contracts\PublicationLocks;
use App\Services\Procurement\Process\Contracts\StagePublicationRepository;
use App\Support\Database\PostgresAdvisoryLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Invoked only by WorkFinalizer: summary, intents, page receipt, graph and run closure share its fence and transaction. */
final class ListingFinalizer implements StagePublicationRepository
{
    private ?ListingPublicationLocks $publication = null;

    public function __construct(private readonly ListingStoreRepository $store, private readonly SnapshotFinalizer $snapshots,
        private readonly IdentityResolver $identities, private readonly PostgresAdvisoryLock $locks,
        private readonly TransitionRepository $transitions, private readonly HeadSnapshot $heads,
        private readonly RefreshPolicy $refreshPolicy = new RefreshPolicy) {}

    public function publicationLocks(WorkInput $input, ValidatedStageResult $result): PublicationLocks
    {
        $result = $this->result($input, $result);
        $identities = $this->identities->resolvePage($result->task->registryId, $result->task->registry, array_map(
            static fn (ProcurementSummary $summary) => $summary->identity,
            $result->page->assessment->usable() ? $result->page->summaries->items : [],
        ));

        return $this->publication = new ListingPublicationLocks($identities, $this->locks, $this->snapshots);
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        throw new \LogicException('Listing page progress is committed with its receipt and successor.');
    }

    /** @return list<WorkInput> */
    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Listing finalization');
        $result = $this->result($input, $result);
        if (! $input instanceof ListingInput || $this->publication === null) {
            throw new \LogicException('Missing listing publication locks.');
        }
        $publication = $this->publication;
        try {
            $task = $result->task;
            $uninterrupted = $this->isBlockUninterrupted($input, $task);
            ['successors' => $successors, 'references' => $references] = $this->persistSummariesLocked($input, $result, $publication);
            // Run graph/budget authority is acquired in derived-domain tier, never before a work lock.
            $run = LedgerRow::one('SELECT r.id FROM prc_crawl_runs r JOIN prc_crawl_blocks b ON b.crawl_run_id=r.id WHERE b.id=? FOR UPDATE OF r',
                [$input->crawlBlockId->value]) ?? throw new \LogicException('Missing crawl run.');
            $crawlRun = new ProcessUuid($run->string('id'));
            ['outcome' => $outcome, 'reason' => $reason, 'next' => $next] = $this->decideNextCrawlStep($input, $result, $crawlRun, $uninterrupted);
            foreach ($next as [$id, $nextTask]) {
                $successors[$id->value] = $this->store->storeTask($crawlRun, $id, $input->crawlBlockId, $nextTask);
            }
            $this->store->receipt($input, ListingReceipt::page($result->page, $outcome, $reason, $uninterrupted, $references, $result->activeRulesHash));
            app(AgeltoBrowseHubTasks::class)->markListingConsumedLocked($input->crawlBlockId->value, $result->desktopTaskId);

            return array_values($successors);
        } finally {
            $this->publication = null;
        }
    }

    private function isBlockUninterrupted(ListingInput $input, ListingTask $task): bool
    {
        // Recovery clears the work reason, but the transition keeps the hold for that attempt.
        $workBlocked = WorkState::Blocked->value;
        $workRunning = WorkState::Running->value;
        $attemptBlocked = AttemptTerminalKind::Blocked->value;
        $attemptInterrupted = AttemptTerminalKind::Interrupted->value;
        $uninterrupted = LedgerRow::one("SELECT NOT EXISTS (
            SELECT 1 FROM prc_process_attempts a JOIN prc_process_work w ON w.id=a.work_id
            WHERE w.crawl_block_id=? AND (
                a.terminal_kind='{$attemptInterrupted}' OR a.fault_signature IS NOT NULL
                OR (a.terminal_kind='{$attemptBlocked}' AND EXISTS (
                    SELECT 1 FROM prc_process_transitions t
                    WHERE t.work_id=a.work_id AND t.generation=a.generation
                      AND t.previous_state='{$workRunning}' AND t.new_state='{$workBlocked}' AND t.reason_code=?
                ))
            )
        ) AS uninterrupted", [$input->crawlBlockId->value, BlockedReason::HandlerHold->value])?->bool('uninterrupted') ?? false;
        foreach ($this->store->receipts($task) as $prior) {
            $uninterrupted = $uninterrupted && $prior->uninterrupted && $prior->rulesHash === $task->rulesHash;
        }

        return $uninterrupted;
    }

    /**
     * @return array{successors: array<string, WorkInput>, references: list<ListingDetailReference>}
     */
    private function persistSummariesLocked(ListingInput $input, ListingResult $result, ListingPublicationLocks $publication): array
    {
        $successors = [];
        $references = [];
        if (! $result->page->assessment->usable()) {
            return ['successors' => $successors, 'references' => $references];
        }
        $task = $result->task;
        $ignored = DB::table('prc_ignored_items')->where('registry_id', $task->registryId)
            ->whereIn('registry_number', array_map(fn (ProcurementSummary $s) => $s->identity->value->value, $result->page->summaries->items))
            ->pluck('registry_number')->all();
        $seen = [];
        $semantic = null;
        foreach ($result->page->summaries->items as $i => $summary) {
            $identityKey = json_encode($summary->identity->toArray(), JSON_THROW_ON_ERROR);
            if (isset($seen[$identityKey]) || in_array($summary->identity->value->value, $ignored, true)) {
                continue;
            }
            $seen[$identityKey] = true;
            $locked = $publication->locked[$i] ?? throw new \LogicException("Missing locked procurement at index {$i}.");
            $head = $locked->procurement;
            $facts = $summary->facts;
            $extension = $head === null ? null : $this->heads->make($head, $summary->identity)->extension;
            $extension = $facts?->mergeExtension($extension) ?? $extension;
            $data = new ProcurementSnapshotData($task->registryId, $summary->identity, $summary->title, $summary->sourceStage,
                Carbon::instance($summary->publishedAt), Carbon::instance($summary->updatedAt),
                sourceUpdatedAtHasDayPrecision: $summary->updatedAtDayPrecision,
                extension: $extension,
                procedureType: $facts !== null && $facts->observes('procedureType') ? $facts->procedureType : $head?->procedure_type,
                procedureTypeRaw: $facts !== null && $facts->observes('procedureTypeRaw') ? $facts->procedureTypeRaw : $head?->procedure_type_raw,
                initialPrice: $summary->initialPrice, currency: $summary->currency,
                advancePercent: $head?->advance_percent, okvedCode: $head?->okved_code, okvedAdditional: $head?->okved_additional,
                regionCode: $head?->region_code,
                biddingStartsAt: $facts !== null && $facts->observes('biddingStartsAt') ? ($facts->biddingStartsAt === null ? null : Carbon::instance($facts->biddingStartsAt)) : $head?->bidding_starts_at,
                biddingEndsAt: $facts !== null && $facts->observes('biddingEndsAt') ? ($facts->biddingEndsAt === null ? null : Carbon::instance($facts->biddingEndsAt)) : $head?->bidding_ends_at,
                summaryAt: $head?->summary_at, detailUrl: $head?->detail_url,
                attributes: $this->attributes($head, $facts),
                sourceUpdatedBefore: $summary->updatedBefore === null ? null : Carbon::instance($summary->updatedBefore));
            $procurement = $this->snapshots->persistLocked($data, $locked,
                processRunId: AcquisitionProvenance::runFor($input), observedAt: Carbon::instance($result->observedAt));
            $semantic ??= $this->detailSemanticHash($input, $summary, $locked->identity->platformId, $task->registry);
            $detail = $this->detailIntent($procurement->id, $procurement->head_generation, $input, $summary, $semantic, $result->observedAt);
            $successors[$detail->intentId->value] = $detail;
            $references[] = new ListingDetailReference($detail->intentId, $procurement->id,
                $summary->fingerprint, $summary->sourceRevision, $summary->detailLocator);
        }

        return ['successors' => $successors, 'references' => $references];
    }

    /**
     * @return array{outcome: string, reason: ?string, next: list<array{0: ProcessUuid, 1: ListingTask}>}
     */
    private function decideNextCrawlStep(ListingInput $input, ListingResult $result, ProcessUuid $crawlRun, bool $uninterrupted): array
    {
        $task = $result->task;
        $newHash = $result->activeRulesHash;
        $outcome = ListingProofOutcome::Page->value;
        $reason = null;
        $next = [];
        // Only the first page of a new window has no prior rule version to compare.
        $unbound = $task->rulesHash === null && $task->pass === 1 && $task->page === 1 && $task->ruleEpoch === 0;
        if (! $unbound && $newHash !== $task->rulesHash) {
            if ($task->ruleEpoch >= 3) {
                return ['outcome' => ListingProofOutcome::Incomplete->value, 'reason' => 'unstable_source', 'next' => []];
            }
            $nextEpoch = $task->ruleEpoch + 1;
            $next[] = [
                ListingStoreRepository::id($task->rootBlockId->value.':e'.$nextEpoch.':1:1'),
                $task->withRuleEpoch($nextEpoch, $newHash),
            ];

            return ['outcome' => ListingProofOutcome::Pass->value, 'reason' => null, 'next' => $next];
        }
        if ($result->split !== null) {
            $count = $this->store->allocatedPartitions($input->crawlBlockId);
            if ($result->split->children === [] || $count + count($result->split->children) > $task->maxPartitions) {
                $outcome = ListingProofOutcome::Incomplete->value;
                $reason = 'listing_cap_unresolved';
            } else {
                $outcome = ListingProofOutcome::Split->value;
                foreach ($result->split->children as $cursor) {
                    $id = ListingStoreRepository::id($crawlRun->value.':'.$cursor->payloadHash->hex);
                    $next[] = [$id, $task->child($cursor, $id)];
                }
            }
        } elseif ($result->page->terminalProof === TerminalProof::None) {
            if ($task->page >= 12) {
                $outcome = ListingProofOutcome::Incomplete->value;
                $reason = 'listing_cap_unresolved';
            } else {
                $cursor = $result->page->nextCursor ?? throw new \LogicException('Missing next cursor.');
                if ($cursor->payloadHash->hex === $task->cursor->payloadHash->hex) {
                    throw new \LogicException('Non-progressing listing cursor.');
                }
                $nextTask = $task->next($cursor, rulesHash: $newHash);
                $epochSuffix = $nextTask->ruleEpoch > 0 ? ':e'.$nextTask->ruleEpoch : '';
                $next[] = [ListingStoreRepository::id($task->rootBlockId->value.$epochSuffix.':'.$nextTask->pass.':'.$nextTask->page), $nextTask];
            }
        } else {
            $digest = $this->store->fullDigest($task, ListingReceipt::page($result->page, ListingProofOutcome::Pass->value, rulesHash: $newHash));
            $closed = LedgerRow::one('SELECT clock_timestamp() >= ?::timestamptz AS closed', [$task->closesAt])?->bool('closed') ?? false;
            if (! $result->page->canVerifyCoverage || ! $closed) {
                $outcome = ListingProofOutcome::Observed->value;
            } elseif ($uninterrupted && $task->previousPass?->hex === $digest->hex) {
                $outcome = ListingProofOutcome::Complete->value;
            } elseif ($task->pass === 3) {
                $outcome = ListingProofOutcome::Incomplete->value;
                $reason = 'unstable_source';
            } else {
                $outcome = ListingProofOutcome::Pass->value;
                // Resumed offset passes are best-observed, never the first half of stability proof.
                $comparison = $uninterrupted ? $digest : ContentHash::of('interrupted:'.$task->rootBlockId->value.':'.$task->pass);
                $nextTask = $task->next($task->rootCursor, true, $comparison, $newHash);
                $epochSuffix = $nextTask->ruleEpoch > 0 ? ':e'.$nextTask->ruleEpoch : '';
                $next[] = [ListingStoreRepository::id($task->rootBlockId->value.$epochSuffix.':'.$nextTask->pass.':1'), $nextTask];
            }
        }

        return ['outcome' => $outcome, 'reason' => $reason, 'next' => $next];
    }

    private function detailSemanticHash(ListingInput $input, ProcurementSummary $summary, int $platformId, string $registryCode): ContentHash
    {
        $detailRulesHash = $this->activeDetailRulesHash($summary, $platformId, $registryCode);

        return $detailRulesHash !== null
            ? ContentHash::of($input->filterHash->hex.':'.$input->adapterVersion.':'.$detailRulesHash)
            : ContentHash::of($input->filterHash->hex.':'.$input->adapterVersion);
    }

    private function detailIntent(int $procurementId, int $head, ListingInput $input, ProcurementSummary $summary, ContentHash $semantic, \DateTimeImmutable $observedAt): DetailInput
    {
        $key = ContentHash::of(json_encode([$procurementId, $summary->sourceRevision, $summary->fingerprint->hex,
            $semantic->hex, $input->accessPolicyHash->hex], JSON_THROW_ON_ERROR));
        $id = ListingStoreRepository::id('detail:'.$key->hex);
        $intentActive = IntentState::Active->value;
        $intentPending = IntentState::Pending->value;
        $subjectProcurements = SubjectKind::Procurement->value;
        $stageDetail = StageCode::Detail->value;
        DB::insert("INSERT INTO prc_operation_intents
            (id,intent_key,stage,subject_kind,subject_id,semantic_policy_hash,access_policy_hash,expected_head_generation,state,requested_at)
            VALUES (?,decode(?,'hex'),'{$stageDetail}','{$subjectProcurements}',?,decode(?,'hex'),decode(?,'hex'),?,
            CASE WHEN EXISTS(SELECT 1 FROM prc_operation_intents WHERE stage='{$stageDetail}' AND subject_kind='{$subjectProcurements}'
                AND subject_id=? AND state='{$intentActive}') THEN '{$intentPending}' ELSE '{$intentActive}' END,clock_timestamp())
            ON CONFLICT (intent_key) DO NOTHING", [$id->value, $key->hex, (string) $procurementId, $semantic->hex,
            $input->accessPolicyHash->hex, $head, (string) $procurementId]);
        $row = LedgerRow::one("SELECT id, expected_head_generation, state FROM prc_operation_intents WHERE intent_key=decode(?,'hex')", [$key->hex])
            ?? throw new \LogicException('Missing detail intent.');
        if ($row->string('state') === IntentState::Terminal->value
            && $summary->updatedAtDayPrecision
            && $summary->updatedBefore !== null
            && $observedAt < $summary->updatedBefore) {
            $cooldown = $this->refreshPolicy->sameDayDetailSeconds;
            $intentTerminal = IntentState::Terminal->value;
            $workSucceeded = WorkState::Succeeded->value;
            $workStateOpenIntents = WorkStateSql::OPEN_INTENTS;
            DB::update(
                "UPDATE prc_operation_intents
                 SET next_due_at = LEAST(
                     COALESCE(next_due_at, clock_timestamp() + make_interval(secs => ?::integer)),
                     COALESCE(
                         (SELECT MAX(w.updated_at)
                          FROM prc_operation_intents di
                          JOIN prc_process_work w ON w.intent_id = di.id
                          WHERE di.subject_kind = '{$subjectProcurements}'
                            AND di.subject_id = prc_operation_intents.subject_id
                            AND di.stage = '{$stageDetail}'
                            AND w.state = '{$workSucceeded}'),
                         requested_at
                     ) + make_interval(secs => ?::integer)
                 )
                 WHERE id = ?
                   AND state = '{$intentTerminal}'
                   AND NOT EXISTS (
                       SELECT 1 FROM prc_operation_intents a
                       WHERE a.subject_kind = '{$subjectProcurements}' AND a.subject_id = ?
                         AND a.stage = '{$stageDetail}' AND a.state IN ({$workStateOpenIntents})
                   )",
                [$cooldown, $cooldown, $row->string('id'), (string) $procurementId],
            );
        }

        return new DetailInput($procurementId, new ProcessUuid($row->string('id')), $row->int('expected_head_generation'),
            $semantic, $input->accessPolicyHash, $input->adapterVersion);
    }

    private function activeDetailRulesHash(ProcurementSummary $summary, int $platformId, string $registryCode): ?string
    {
        try {
            $resolved = app(ParsingRuleSetResolver::class)->resolveForPlatformId(
                platformId: $platformId,
                platformCode: $summary->identity->platform->value,
                stage: StageCode::Detail,
                registryCode: $registryCode,
            );

            return $resolved?->rulesHashHex;
        } catch (ParsingRuleSetDisabled|ParsingRuleSetUnavailable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function attributes(?Procurement $head, ?ListingFacts $facts): ?array
    {
        $attributes = $head?->getAttribute('attributes');
        if ($attributes !== null && ! $attributes instanceof Collection) {
            throw new \LogicException('Invalid canonical diagnostic attributes.');
        }
        $result = [];
        foreach ($attributes ?? [] as $key => $value) {
            if (! is_string($key)) {
                throw new \LogicException('Invalid diagnostic attribute key.');
            }
            $result[$key] = $value;
        }
        if ($facts !== null && $facts->observes('customerName')) {
            if ($facts->customerName === null) {
                unset($result['customer_name']);
            } else {
                $result['customer_name'] = $facts->customerName;
            }
        }

        return $result === [] && $attributes === null ? null : $result;
    }

    public function afterSuccessors(WorkInput $input, WorkId $workId, ProcessUuid $eventId, ProcessUuid $projectionId): void
    {
        if (! $input instanceof ListingInput) {
            throw new \InvalidArgumentException('Listing input required.');
        }
        $runs = LedgerRow::all('SELECT r.id, r.transition_seq FROM prc_process_runs r JOIN prc_process_run_work rw ON rw.run_id=r.id
            WHERE rw.work_id=? AND rw.accounting_role=\'required\' AND r.cancel_requested_at IS NULL AND r.discovery_outcome=\'collecting\'
            ORDER BY r.id FOR UPDATE OF r', [$workId->value->value]);
        foreach ($runs as $run) {
            // Required listing graph can span shared runs. Every unfinished registered page retains discovery.
            $accountingRoleRequired = AccountingRole::Required->value;
            $proofObserved = ListingProofOutcome::Observed->value;
            $proofIncomplete = ListingProofOutcome::Incomplete->value;
            $workStateTerminal = WorkStateSql::TERMINAL;
            $counts = LedgerRow::one("SELECT count(*) FILTER (WHERE b.terminal_proof IS NULL AND EXISTS (
                    SELECT 1 FROM prc_process_work lw WHERE lw.crawl_block_id = b.id
                        AND lw.state NOT IN ({$workStateTerminal})
                )) AS pending,
                count(*) FILTER (WHERE b.terminal_proof IS NULL OR b.terminal_proof->>'outcome' IN ('{$proofIncomplete}','{$proofObserved}')) AS debt
                FROM prc_crawl_blocks b WHERE b.crawl_run_id IN (
                    SELECT DISTINCT cb.crawl_run_id FROM prc_process_run_work rw JOIN prc_process_work w ON w.id=rw.work_id
                    JOIN prc_crawl_blocks cb ON cb.id=w.crawl_block_id WHERE rw.run_id=? AND rw.accounting_role='{$accountingRoleRequired}')", [$run->string('id')]);
            if ($counts === null || $counts->int('pending') > 0) {
                continue;
            }
            $outcome = $counts->int('debt') > 0 ? DiscoveryOutcome::Incomplete->value : DiscoveryOutcome::Complete->value;
            $reason = $outcome === DiscoveryOutcome::Incomplete->value ? 'listing_coverage_debt' : null;
            DB::update('UPDATE prc_process_runs SET discovery_outcome=?, discovery_reason_code=?, discovery_closed_at=clock_timestamp(),
                transition_seq=transition_seq+1 WHERE id=?', [$outcome, $reason, $run->string('id')]);
            $this->transitions->recordRun(new TransitionData(
                eventId: ListingStoreRepository::id($eventId->value.':'.$run->string('id')),
                projectionMessageId: ListingStoreRepository::id($projectionId->value.':'.$run->string('id')),
                entityId: new ProcessUuid($run->string('id')),
                entitySeq: $run->int('transition_seq') + 1,
                previousState: DiscoveryOutcome::Collecting->value,
                newState: $outcome,
                reasonCode: $reason,
                actor: ActorKind::Worker,
            ));
        }
    }

    private function result(WorkInput $input, ValidatedStageResult $result): ListingResult
    {
        if (! $input instanceof ListingInput || ! $result instanceof ListingResult
            || $this->store->task($input)->json() !== $result->task->json()) {
            throw new \InvalidArgumentException('Listing result does not match its immutable assignment.');
        }

        return $result;
    }
}
