<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Orchestration;

use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Dto\Procurement\Process\Authority\CohortKey;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\Crawler\AcquisitionScheduleRepository;
use App\Repositories\Procurement\Crawler\CrawlStoreRepository;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Health\PlatformCertificateCheck;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

/** Durable producers never execute a stage or publish a queue message directly. */
final readonly class AcquisitionScheduler
{
    public function __construct(private AcquisitionScheduleRepository $schedules, private ProcessTransaction $transactions, private RunStoreRepository $runs,
        private CrawlStoreRepository $crawl, private ListingStoreRepository $listing,
        private WorkStoreRepository $works, private TransitionRepository $transitions,
        private PlatformCertificateCheck $certificates) {}

    public function configure(int $profileId, AcquisitionKind $kind, string $cron, string $timezone,
        int $profileVersion): void
    {
        if ($profileId < 1 || $profileVersion < 1) {
            throw new \InvalidArgumentException('Invalid acquisition schedule.');
        }
        $schedule = new AcquisitionCron($cron, $timezone);
        $this->transactions->run(function () use ($profileId, $kind, $cron, $timezone, $profileVersion, $schedule): void {
            $now = $this->schedules->clock();
            $next = $schedule->next($now, allowCurrent: true);
            $stored = $this->schedules->upsertAndLock($profileId, $kind, $cron, $timezone, $profileVersion, $next);
            if ($stored?->int('profile_version') === $profileVersion
                && ($stored->string('cron') !== $cron || $stored->string('timezone') !== $timezone)) {
                throw new \InvalidArgumentException('Conflicting schedule for the same profile version.');
            }
        });
    }

    /** Prepared outside locks; the locked schedule rejects stale profile preparation. */
    public function due(AcquisitionLaunch $launch): ?ProcessUuid
    {
        return $this->transactions->run(function () use ($launch): ?ProcessUuid {
            $schedule = $this->schedules->lockSchedule($launch);
            if ($schedule === null || ! $schedule->bool('due') || $schedule->int('profile_version') !== $launch->profileVersion) {
                return null;
            }
            // Coalesce missed cron slots. Immutable coverage debt, not queued missed minutes,
            // owns the unobserved source range.
            $next = (new AcquisitionCron($schedule->string('cron'), $schedule->string('timezone')))->next($schedule->string('now'));
            $slot = new \DateTimeImmutable($schedule->string('slot'));
            $id = $this->allocate($launch, RunKind::Schedule, self::scheduledKey($launch->profileId, $launch->kind, $slot), null);
            $this->schedules->advance($launch, $next);

            return $id;
        });
    }

    public function scheduled(AcquisitionLaunch $launch, \DateTimeImmutable $slot): ProcessUuid
    {
        return $this->transactions->run(fn (): ProcessUuid => $this->allocate($launch, RunKind::Schedule,
            self::scheduledKey($launch->profileId, $launch->kind, $slot), null));
    }

    public function manual(AcquisitionLaunch $launch, ProcessUuid $command, ?int $actor, ?int $collectionVersion = null): ProcessUuid
    {
        return $this->transactions->run(function () use ($launch, $command, $actor, $collectionVersion): ProcessUuid {
            if ($collectionVersion !== null && ($actor === null || $launch->kind !== AcquisitionKind::Archive
                || ! $this->schedules->lockCollectionControls($launch->platformId, $collectionVersion))) {
                throw new \InvalidArgumentException('Collection controls or acquisition version changed.');
            }

            return $this->allocate($launch, RunKind::Manual, 'manual:'.$command->value, $actor);
        });
    }

    public function recovery(AcquisitionLaunch $launch, ProcessUuid $root, string $day): ProcessUuid
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($date === false || $date->format('Y-m-d') !== $day) {
            throw new \InvalidArgumentException('Invalid recovery cycle.');
        }

        return $this->transactions->run(fn (): ProcessUuid => $this->allocate($launch, RunKind::Recovery,
            'reconcile:'.$root->value.':'.$day, null));
    }

    public static function scheduledKey(int $profileId, AcquisitionKind $kind, \DateTimeImmutable $slot): string
    {
        return 'schedule:'.$profileId.':'.$kind->value.':'.$slot->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function allocate(AcquisitionLaunch $launch, RunKind $kind, string $trigger, ?int $actor): ProcessUuid
    {
        // Stable IDs survive transaction retries. No existing work is locked by this producer.
        $id = ListingStoreRepository::id('producer:'.$trigger);
        $crawlId = ListingStoreRepository::id('crawl:'.$trigger);
        $existing = $this->schedules->lockTriggerAndFindRun($trigger);
        if ($existing !== null) {
            if ($existing->int('profile_id') !== $launch->profileId
                || $existing->string('listing_kind') !== $launch->kind->value
                || ($kind === RunKind::Manual && ($existing->nullableInt('requested_by') !== $actor
                    || self::requestFingerprint(new VersionedPayload($existing->string('configuration'), $existing->int('configuration_schema_version')))->hex !== self::requestFingerprint($launch->configuration)->hex
                    || $existing->string('filter_hash') !== $launch->filter->payloadHash->hex
                    || $existing->string('access_hash') !== $launch->accessPolicyHash->hex
                    || $existing->string('adapter_version') !== $launch->adapterVersion))) {
                throw new \InvalidArgumentException('Command UUID belongs to another immutable acquisition request.');
            }

            return new ProcessUuid($existing->string('id'));
        }
        $profile = $this->schedules->lockProfile($launch->profileId);
        if ($profile === null || $profile->int('registry_id') !== $launch->registryId
            || $profile->int('platform_id') !== $launch->platformId || $profile->string('code') !== $launch->registry) {
            throw new \InvalidArgumentException('Acquisition profile/registry/platform mismatch.');
        }
        if (! $profile->bool('is_active') || $profile->int('profile_version') !== $launch->profileVersion) {
            throw new \InvalidArgumentException('Acquisition profile changed during preparation.');
        }
        $this->certificates->check($profile->string('platform_code'));
        $this->runs->storeRun($id, $kind, $trigger, $launch->profileId, $launch->configuration, $actor,
            ListingStoreRepository::id('run-event:'.$trigger), ListingStoreRepository::id('run-project:'.$trigger));
        $this->crawl->storeCrawlRun($crawlId, $id, $launch->kind,
            new VersionedPayload($launch->filter->serializedPayload, $launch->filter->schemaVersion), $launch->accessPolicyHash, $launch->adapterVersion);
        $inputs = $this->listing->allocate($crawlId, $launch->plan, $launch->registryId, $launch->registry, $launch->filter, $launch->streamKey);
        foreach ($inputs as $input) {
            $key = $input->crawlBlockId->value;
            $work = new WorkId(ListingStoreRepository::id('root-work:'.$key));
            $this->works->storeWork(new StoreWorkData(
                id: $work,
                input: $input,
                inputRevision: 1,
                intentId: null,
                cohortKey: CohortKey::platform($profile->string('platform_code')),
                platformId: $launch->platformId,
                originRunId: $id,
                priority: 100,
                eventId: ListingStoreRepository::id('root-event:'.$key),
                projectionMessageId: ListingStoreRepository::id('root-project:'.$key),
            ));
            $this->works->linkRun($id, $work, RunWorkRelation::Created, AccountingRole::Required);
        }
        if ($inputs === []) {
            $outcome = $launch->plan->continuation === null ? DiscoveryOutcome::Complete->value : DiscoveryOutcome::Incomplete->value;
            $reason = $outcome === DiscoveryOutcome::Complete->value ? null : 'root_allocation_bound';
            $this->schedules->closeEmptyRun($id, $outcome, $reason);
            $this->transitions->recordRun(new TransitionData(
                eventId: ListingStoreRepository::id('close-event:'.$trigger),
                projectionMessageId: ListingStoreRepository::id('close-project:'.$trigger),
                entityId: $id,
                entitySeq: 2,
                previousState: DiscoveryOutcome::Collecting->value,
                newState: $outcome,
                reasonCode: $reason,
                actor: ActorKind::System,
            ));
        }

        return $id;
    }

    private static function requestFingerprint(VersionedPayload $configuration): ContentHash
    {
        if (in_array($configuration->schemaVersion, [2, 3], true)) {
            return AcquisitionConfiguration::decode($configuration)->requestFingerprint();
        }
        $fields = json_decode($configuration->json ?? throw new \InvalidArgumentException('Missing acquisition configuration.'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($fields) || array_is_list($fields)) {
            throw new \InvalidArgumentException('Acquisition configuration must be an object.');
        }
        ksort($fields, SORT_STRING);

        return ContentHash::of(json_encode([$configuration->schemaVersion, $fields], JSON_THROW_ON_ERROR));
    }
}
