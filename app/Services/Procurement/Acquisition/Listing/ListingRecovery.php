<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Listing;

use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Models\Procurement\Crawler\Crawler;
use App\Repositories\Procurement\Crawler\AcquisitionScheduleRepository;
use App\Repositories\Procurement\Crawler\ListingCoverageRepository;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Services\Procurement\Acquisition\Contracts\CoverageAwareProfilePreparer;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionScheduler;

/** Reconciliation retains the original filter and access policy after the fresh horizon moves on. */
final readonly class ListingRecovery
{
    public function __construct(private AcquisitionScheduleRepository $schedules, private ListingCoverageRepository $coverage, private AcquisitionProfiles $profiles,
        private AcquisitionScheduler $scheduler) {}

    public function due(Crawler $profile): int
    {
        $now = new \DateTimeImmutable($this->schedules->clock());
        $streams = $this->coverage->streamsForProfile($profile->id);
        if ($streams === []) {
            return 0;
        }
        $preparer = $this->profiles->preparer($profile);
        if ($preparer instanceof CoverageAwareProfilePreparer && ! $preparer->canVerifyCoverage()) {
            return 0;
        }
        $count = 0;
        foreach ($streams as $stream) {
            foreach ($this->coverage->due(new ContentHash($stream->string('stream')), $now, 100 - $count) as $task) {
                $assignment = ListingStoreRepository::id('closing:'.$task->rootBlockId->value.':'.$task->windowStart.':'.$task->windowEnd);
                $day = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
                if ($this->schedules->recoveryExists($assignment, $day)) {
                    continue;
                }
                $original = $this->coverage->originalRequest($task, $profile->id);
                $registry = $profile->registry ?? throw new \LogicException('Missing recovery registry.');
                $launch = new AcquisitionLaunch($profile->id, $profile->profile_version, $registry->platform_id,
                    $task->registryId, $task->registry, AcquisitionKind::from($original->string('listing_kind')),
                    $original->string('adapter_version'), $task->filter, new ContentHash($original->string('access_hash')),
                    $task->streamKey, $preparer->recoveryPlan($task),
                    new VersionedPayload($original->string('configuration'), $original->int('configuration_schema_version')));
                $this->scheduler->recovery($launch, $assignment, $day);
                if (++$count === 100) {
                    return $count;
                }
            }
        }

        return $count;
    }
}
