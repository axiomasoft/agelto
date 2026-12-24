<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Models\Procurement\Crawler\Crawler;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class AcquisitionScheduleRepository
{
    public function clock(): string
    {
        return (LedgerRow::one('SELECT clock_timestamp()::text AS now') ?? throw new \LogicException('Missing DB clock.'))->string('now');
    }

    public function upsertAndLock(int $profileId, AcquisitionKind $kind, string $cron, string $timezone, int $profileVersion, \DateTimeImmutable $next): ?LedgerRow
    {
        DB::insert('INSERT INTO prc_acquisition_schedules (profile_id,acquisition_kind,cron,timezone,profile_version,next_due_at)
            VALUES (?,?,?,?,?,?) ON CONFLICT (profile_id,acquisition_kind) DO UPDATE SET
            cron=EXCLUDED.cron, timezone=EXCLUDED.timezone, profile_version=EXCLUDED.profile_version,
            next_due_at=EXCLUDED.next_due_at WHERE prc_acquisition_schedules.profile_version<EXCLUDED.profile_version',
            [$profileId, $kind->value, $cron, $timezone, $profileVersion, $next->format('Y-m-d H:i:sP')]);

        return LedgerRow::one('SELECT cron,timezone,profile_version FROM prc_acquisition_schedules
            WHERE profile_id=? AND acquisition_kind=? FOR UPDATE', [$profileId, $kind->value]);
    }

    public function lockSchedule(AcquisitionLaunch $launch): ?LedgerRow
    {
        return LedgerRow::one('SELECT cron,timezone,profile_version,next_due_at::text AS slot,
            clock_timestamp()::text AS now,next_due_at<=clock_timestamp() AS due
            FROM prc_acquisition_schedules WHERE profile_id=? AND acquisition_kind=? FOR UPDATE',
            [$launch->profileId, $launch->kind->value]);
    }

    public function advance(AcquisitionLaunch $launch, \DateTimeImmutable $next): void
    {
        DB::update('UPDATE prc_acquisition_schedules SET next_due_at=? WHERE profile_id=? AND acquisition_kind=?',
            [$next->format('Y-m-d H:i:sP'), $launch->profileId, $launch->kind->value]);
    }

    /** Keep the collection-only agreement through allocation, even if another console changes a pause. */
    public function lockCollectionControls(int $platformId, int $version): bool
    {
        $settings = LedgerRow::all("SELECT payload::text AS value FROM prc_settings WHERE name='auto_analysis_enabled' FOR SHARE");
        if (count($settings) !== 1 || $settings[0]->string('value') !== 'false') {
            return false;
        }
        $scopes = LedgerRow::all(<<<'SQL'
            SELECT scope_key FROM prc_control_scopes
            WHERE (scope_key='acquisition' AND desired_mode='enabled' AND control_version=?)
               OR (scope_key IN ('documents','monitoring') AND desired_mode='paused')
               OR (scope_key IN ('system','acquisition:stage:listing','acquisition:stage:detail',
                   'acquisition:platform:' || (SELECT code FROM prc_platforms WHERE id=? AND is_active AND is_public))
                   AND desired_mode='enabled')
            ORDER BY scope_key COLLATE "C" FOR SHARE
            SQL, [$version, $platformId]);

        return count($scopes) === 7;
    }

    public function lockTriggerAndFindRun(string $trigger): ?LedgerRow
    {
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['acquisition:'.$trigger]);

        return LedgerRow::one("SELECT r.id,r.profile_id,r.requested_by,r.configuration_snapshot::text AS configuration,r.configuration_schema_version,
            c.listing_kind,encode(c.filter_hash,'hex') AS filter_hash,encode(c.access_policy_hash,'hex') AS access_hash,c.adapter_version FROM prc_process_runs r
            JOIN prc_crawl_runs c ON c.process_run_id=r.id WHERE r.trigger_key=?", [$trigger]);
    }

    public function lockProfile(int $profileId): ?LedgerRow
    {
        return LedgerRow::one('SELECT c.registry_id,c.profile_version,c.is_active,r.platform_id,r.code,p.code AS platform_code
            FROM prc_crawlers c JOIN prc_registries r ON r.id=c.registry_id JOIN prc_platforms p ON p.id=r.platform_id
            WHERE c.id=? FOR SHARE OF c', [$profileId]);
    }

    public function closeEmptyRun(ProcessUuid $id, string $outcome, ?string $reason): void
    {
        DB::update('UPDATE prc_process_runs SET discovery_outcome=?,discovery_reason_code=?,
            discovery_closed_at=clock_timestamp(),transition_seq=2 WHERE id=?', [$outcome, $reason, $id->value]);
    }

    /** @return list<LedgerRow> */
    public function dueKinds(Crawler $profile): array
    {
        return LedgerRow::all('SELECT acquisition_kind FROM prc_acquisition_schedules
            WHERE profile_id=? AND profile_version=? AND next_due_at<=clock_timestamp() ORDER BY acquisition_kind', [$profile->id, $profile->profile_version]);
    }

    /** @param callable(Crawler): void $visit */
    public function eachActiveProfile(callable $visit): void
    {
        Crawler::query()->with('registry.platform')->where('is_active', true)->orderBy('id')->eachById($visit, 100);
    }

    public function recoveryExists(ProcessUuid $assignment, string $day): bool
    {
        return LedgerRow::one('SELECT id FROM prc_process_runs WHERE trigger_key=?', ['reconcile:'.$assignment->value.':'.$day]) !== null;
    }
}
