<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Orchestration;

use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Telemetry\LogChannel;
use App\Models\Procurement\Crawler\Crawler;
use App\Repositories\Procurement\Crawler\AcquisitionScheduleRepository;
use App\Repositories\Procurement\Crawler\RefreshRepository;
use App\Services\Procurement\Acquisition\Listing\AcquisitionProfiles;
use App\Services\Procurement\Acquisition\Listing\ListingRecovery;

/** The database schedule is the durable authority; the minute timer only wakes this producer. */
final readonly class AcquisitionTick
{
    public function __construct(private AcquisitionScheduleRepository $schedules, private AcquisitionProfiles $profiles, private AcquisitionScheduler $scheduler,
        private RefreshRepository $refreshes, private ListingRecovery $recovery) {}

    public function tick(): void
    {
        $this->schedules->eachActiveProfile(function (Crawler $profile): void {
            try {
                $cron = trim((string) $profile->schedule);
                if ($cron !== '') {
                    $this->scheduler->configure($profile->id, $profile->listing_kind, $cron, 'UTC', $profile->profile_version);
                }
                foreach ($this->schedules->dueKinds($profile) as $row) {
                    $kind = AcquisitionKind::from($row->string('acquisition_kind'));
                    if ($kind === $profile->listing_kind && $cron === '') {
                        continue;
                    }
                    $this->scheduler->due($this->profiles->prepare($profile, $kind));
                }
                $this->recovery->due($profile);
            } catch (\InvalidArgumentException $failure) {
                // A bad profile is visible and cannot prevent other profiles from making progress.
                LogChannel::Procurement->warning('Acquisition profile requires correction.', ['profile_id' => $profile->id,
                    'profile_version' => $profile->profile_version, 'reason' => $failure->getMessage()]);
            }
        });
        $this->refreshes->due();
    }
}
