<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Repositories\Admin\AdministratorRepository;
use App\Repositories\Procurement\Document\Admission\ResumeBudget;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once __DIR__.'/ProcurementPreflightProfile.php';
try {
    $request = ProcurementPreflightProfile::parse(array_slice($argv, 1));
} catch (Throwable) {
    fwrite(STDERR, "Usage: procurement-preflight.php [--annual] [--collection] [--paused] [--operator=EMAIL_OR_ID]\n".
        "  [--profile=ID [--platform=CODE] [--kind=archive|fresh|delta] [--from=YYYY-MM-DD --to=YYYY-MM-DD]\n".
        "    [--expect-profile-version=N] [--browsehub-acks=N] [--preset=eis-2025]]\n");
    exit(2);
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$annual = $request->annual;
$collection = $request->collection;
try {
    [$profile, $definition, $launch] = $request->prepare();
} catch (Throwable $failure) {
    printf("FAIL profile %d, platform, revision or plan (%s)\n", $request->profileId, $failure::class);
    exit(1);
}
$platform = $definition->code->value;
$eis = $platform === 'eis';
printf("OK %s profile %d v%d %s, %d windows, continuation=%s\n", $platform, $launch->profileId,
    $launch->profileVersion, $launch->kind->value, count($launch->plan->windows), $launch->plan->continuation ? 'yes' : 'no');
// This is a data readiness check, independent of daemon liveness.
$failures = 0;
$check = static function (string $name, callable $probe) use (&$failures): void {
    try {
        $ok = $probe() === true;
    } catch (Throwable $e) {
        $ok = false;
        $name .= ' ('.$e::class.')';
    }
    printf("%s %s\n", $ok ? 'OK' : 'FAIL', $name);
    $failures += (int) ! $ok;
};

$check('platform capabilities', static fn () => $request->supports($definition));
$pools = [];
foreach ([StageCode::Listing, StageCode::Detail] as $stage) {
    $check($stage->value.' adapter target, rules and active routes', static function () use ($definition, $launch, $stage, &$pools): bool {
        $pools[$stage->value] = ProcurementPreflightProfile::stagePool($definition, $launch, $stage);

        return true;
    });
}

$schemas = ['pgsql' => 'database/migrations'];
if (! $collection) {
    $schemas['intel'] = 'database/migrations/intel';
}
foreach ($schemas as $connection => $path) {
    $check($connection.' migrations', static function () use ($connection, $path): bool {
        $files = app('migrator')->getMigrationFiles(base_path($path));
        $applied = DB::connection($connection)->table('migrations')->pluck('migration')->all();

        return $files !== [] && array_diff(array_keys($files), $applied) === [];
    });
}
if (! $collection) {
    $check('separate intel database', static function (): bool {
        $main = DB::connection('pgsql');
        $intel = DB::connection('intel');

        return $main->getDatabaseName() !== $intel->getDatabaseName()
            && ! $main->getSchemaBuilder()->hasTable('intel_document_ir')
            && ! $intel->getSchemaBuilder()->hasTable('prc_procurements')
            && $intel->getSchemaBuilder()->hasTable('intel_document_ir')
            && $intel->getSchemaBuilder()->hasTable('intel_document_syntheses');
    });
}
$check('collection schema and write privileges', static fn () => DB::connection('pgsql')->scalar(<<<'SQL'
    SELECT NOT pg_is_in_recovery() AND current_setting('transaction_read_only')='off'
        AND EXISTS (SELECT FROM information_schema.columns WHERE table_schema='public'
            AND table_name='prc_items' AND column_name='classifier_evidence' AND data_type='jsonb')
        AND EXISTS (SELECT FROM information_schema.columns WHERE table_schema='public'
            AND table_name='prc_items' AND column_name='classifier_code' AND is_nullable='YES')
        AND bool_and(has_table_privilege(t, permission))
    FROM unnest(ARRAY['prc_items','prc_procurements','prc_documents','prc_document_versions','prc_process_work',
        'prc_revisions','prc_lots','prc_procurement_documents','prc_raw_artifacts','bh_tasks']) AS t
    CROSS JOIN unnest(ARRAY['SELECT','INSERT','UPDATE']) AS permission
    SQL, [], false) === true);
if ($eis) {
    $check('EIS detail privileges', static fn () => DB::scalar(<<<'SQL'
        SELECT bool_and(has_table_privilege('prc_eis_details', permission))
        FROM unnest(ARRAY['SELECT','INSERT','UPDATE']) AS permission
        SQL) === true);
}
if (! $collection) {
    $check('IR enabled', static fn () => config('intel.ir.enabled') === true);
    $check('IR writer', static fn () => app(DocumentIrRepository::class)->acceptsWrites());
    $check('IR compression', static fn () => extension_loaded('zstd'));
}
$check('Redis', static fn () => (bool) app('redis')->connection()->ping());
if (! $collection) {
    $check('storage domains synchronized', static function (): bool {
        $limits = config()->array('documents.storage');
        $keys = array_unique(array_map(static fn (string $key): string => config()->string('documents.'.$key),
            ['download.durable_domain', 'download.temporary_domain', 'prepare.durable_domain', 'prepare.temporary_domain']));
        foreach ($keys as $key) {
            $domain = DB::table('prc_storage_domains')->where('domain_key', $key)->first();
            if ($domain === null || $domain->capacity_bytes !== ($limits[$key]['capacity_bytes'] ?? null)
                || $domain->high_watermark_bytes !== ($limits[$key]['high_watermark_bytes'] ?? null)) {
                return false;
            }
        }

        return true;
    });
}
$check('listing and detail scopes enabled', static fn () => DB::table('prc_control_scopes')
    ->whereIn('scope_key', ['system', 'acquisition:platform:'.$platform, 'acquisition:stage:listing', 'acquisition:stage:detail'])
    ->where('desired_mode', 'enabled')->count() === 4);
$mode = $request->paused ? 'paused' : 'enabled';
$check('acquisition scope '.$mode, static fn () => DB::table('prc_control_scopes')
    ->where('scope_key', 'acquisition')->where('desired_mode', $mode)->exists());
$check('no handler holds', static fn () => ! DB::table('prc_process_handler_holds')->where('state', 'held')
    ->when($collection, static fn ($query) => $query->whereIn('stage', ['listing', 'detail', 'status_refresh']))
    ->exists());
$check('raw detail policy', static fn () => config('acquisition.raw_html_retention_enabled') === ! $annual);
if (! $collection) {
    foreach (['7z', 'bsdtar', 'lsar', 'unar'] as $tool) {
        $check('archive tool '.$tool, static fn () => (new ExecutableFinder)->find($tool) !== null);
    }
    $check('bounded download and prepare queues', static function (): bool {
        $settings = config()->array('documents.backpressure');

        return $settings['max_downloaded'] > 0 && $settings['max_prepared'] > 0
            && $settings['initial_source_buffer'] === 0 && $settings['download_bytes'] > 0
            && $settings['prepare_bytes'] > $settings['download_bytes'];
    });
}
$check('disk and inode guard', static function () use ($collection): bool {
    $settings = config()->array('documents.backpressure');
    if (! $settings['guard_disk'] || $settings['min_free_bytes'] < 1 || $settings['min_free_inodes'] < 1
        || $settings['resume_bytes'] < 1 || $settings['resume_inodes'] < 1) {
        return false;
    }

    // A deliberate stop of documents must not hide either disk margin.
    $guard = app(DocumentBackpressure::class);

    return $collection ? $guard->collectionStop() === null : $guard->diskReady();
});
if (! $annual) {
    $check('pilot GC disabled', static fn () => ! config()->boolean('documents.retention.enabled')
        && ! config()->boolean('documents.retention.representations_enabled'));
}
if ($annual && ! $collection) {
    $check('space to finish one archive', static function (): bool {
        $required = ResumeBudget::largestArchiveBytes();
        $limits = config()->array('documents.backpressure');

        return $required <= $limits['prepare_bytes'] - $limits['download_bytes']
            && $limits['resume_bytes'] >= $required;
    });
    $check('bounded quarantine', static function (): bool {
        $quarantine = config()->integer('documents.backpressure.quarantine_bytes');

        return $quarantine > 0 && $quarantine < config()->integer('documents.backpressure.download_bytes');
    });
    $check('download admission', static fn () => app(DocumentBackpressure::class)->snapshot(4)->downloadStop === null);
    $check('analysis consumers', static fn () => app(DocumentBackpressure::class)->consumersReady());
}
if ($annual || $request->operator !== null) {
    $check('operator can pause and resume', static function () use ($request): bool {
        $operators = $request->operator === null ? User::query()->lazyById() : [app(AdministratorRepository::class)->actor($request->operator)];
        foreach ($operators as $operator) {
            if ($operator?->hasPermission(ProcessControlPermission::PauseScope)
                && $operator->hasPermission(ProcessControlPermission::ResumeScope)) {
                return true;
            }
        }

        return false;
    });
}
$check('detail storage listing', static function (): bool {
    $disk = Storage::disk(config('acquisition.raw_html_disk'));
    // Iterate a narrow prefix so a large archive is never enumerated.
    $disk->files('preflight/'.bin2hex(random_bytes(16)));

    return true;
});
if (! $collection) {
    $check('document object storage', static function (): bool {
        $disk = config()->string('documents.disk');
        if (config('filesystems.disks.'.$disk.'.driver') !== 's3') {
            return false;
        }
        Storage::disk($disk)->files('preflight/'.bin2hex(random_bytes(16)));

        return true;
    });
}
// Preset constraints must never apply to another platform or to an arbitrary profile.
if ($request->eis2025) {
    $check('EIS archive profile 1 and all 365 daily windows', static function () use ($profile, $launch): bool {
        $filter = $profile->filter;
        if (! $filter instanceof EisSearchFilter || $profile->listing_kind !== AcquisitionKind::Archive
            || ! $filter->stageCompleted || $filter->stageApplications || $filter->stageCancelled || $filter->stageCommission
            || $filter->priceFrom !== 100_000 || $filter->priceTo !== null || $filter->searchString !== null
            || $filter->okpd2Codes !== ['41', '42', '43'] || $filter->publishedFrom?->toDateString() !== '2025-01-01'
            || $filter->publishedTo?->toDateString() !== '2025-12-31') {
            return false;
        }
        // Same plan as process:run --preview. Never allocate work.
        $day = new DateTimeImmutable('2025-01-01');
        if ($launch->registry !== 'fz44' || $profile->registry?->platform?->code !== 'eis'
            || count($launch->plan->windows) !== 365 || $launch->plan->continuation !== null) {
            return false;
        }
        foreach ($launch->plan->windows as $window) {
            if ($window->start !== $day->format('Y-m-d') || $window->end !== $window->start) {
                return false;
            }
            $day = $day->modify('+1 day');
        }

        return true;
    });
}
if ($eis) {
    $check('EIS listing and detail use BrowseHub without direct access', static function () use ($pools): bool {
        $policy = app(EisPolicy::class);

        return $policy->listingTransport === SourceTransport::DesktopBrowser->value
            && $policy->detailTransport === SourceTransport::DesktopBrowser->value
            && ! $policy->listingDesktopAllowDirect && ! $policy->detailDesktopAllowDirect
            && $policy->listingSourceMode === 'csv' && $policy->detailSourceMode === 'html'
            && ($pools['listing'] ?? null) === $policy->listingDesktopRouteProfile
            && ($pools['detail'] ?? null) === $policy->detailDesktopRouteProfile;
    });
}
if ($eis || $request->browsehubAcks !== null) {
    $check('BrowseHub station and distinct pool routes', static function () use ($request, $pools, $platform): bool {
        if (count($pools) !== 2) {
            return false;
        }
        $bindings = DB::selectOne(<<<'SQL'
        SELECT count(*) AS profiles, count(DISTINCT w.id) AS stations,
               count(DISTINCT r.id) FILTER (WHERE w.enabled AND r.enabled AND r.kind='proxy'
                 AND r.retired_at IS NULL AND p.retired_at IS NULL AND m.id IS NOT NULL
                 AND b.apply_status='applied' AND b.applied_generation=b.desired_generation
                 AND b.metadata->'desired_running' = 'true'::jsonb
                 AND b.metadata->>'driver_kind' IN ('chromium_cdp','yandex_mv3')
                 AND coalesce(b.metadata->'allow_direct','false'::jsonb) = 'false'::jsonb
                 AND NOT EXISTS (
                    SELECT FROM (VALUES (?::text), (?::text)) AS stage(pool)
                    WHERE NOT EXISTS (
                        SELECT FROM pxm_route_profiles sp JOIN pxm_route_profile_members sm ON sm.profile_id=sp.id
                        WHERE sp.tenant_key='system' AND sp.profile_key=stage.pool
                          AND sp.retired_at IS NULL AND sm.route_id=r.id
                    )
                 )) AS routes,
               count(*) FILTER (WHERE b.apply_status='applied' AND b.applied_generation=b.desired_generation
                 AND b.metadata->'desired_running' = 'true'::jsonb
                 AND b.last_seen_at >= clock_timestamp() - interval '5 minutes'
                 AND w.last_seen_at >= clock_timestamp() - interval '5 minutes') AS synced
        FROM bh_profile_bindings b
        JOIN bh_workstations w ON w.id=b.workstation_id
        LEFT JOIN pxm_routes r ON r.id::text=b.route_ref AND r.tenant_key='system'
        LEFT JOIN pxm_route_profiles p ON p.tenant_key='system' AND p.profile_key=w.route_pool_key
        LEFT JOIN pxm_route_profile_members m ON m.route_id=r.id AND m.profile_id=p.id
        WHERE b.namespace=?
        SQL, [$pools['listing'], $pools['detail'], $platform]);
        printf("INFO BrowseHub synced %d/%d\n", $bindings->synced, $bindings->profiles);

        $expected = $request->browsehubAcks ?? $bindings->profiles;

        $fresh = ! $request->paused && ($request->annual || (! $request->eis2025 && $request->browsehubAcks !== null));

        return $expected > 0 && (! $request->eis2025 || $bindings->stations === 1)
            && $bindings->profiles === $expected && $bindings->routes === $expected
            && (! $fresh || $bindings->synced === $expected);
    });
}
if ($collection) {
    $check('documents scope paused', static fn () => DB::table('prc_control_scopes')
        ->where('scope_key', 'documents')->where('desired_mode', 'paused')->exists());
    echo "INFO Collection data checks only. Analytics and document processing are not certified.\n";
}
if ($eis) {
    foreach (['okpd2', 'okved2', 'ktru', 'kbk', 'okei', 'oktmo', 'etp', 'eis_doc_kinds',
        'eis_requirements', 'pp615_work_types', 'budget_levels', 'okopf'] as $classifier) {
        $table = 'ref_'.$classifier;
        if ($collection) {
            $check($table.' readable', static function () use ($table): bool {
                if (! DB::connection('pgsql')->table($table)->exists()) {
                    echo "WARN $table empty, enrichment pending\n";
                }

                return true;
            });

            continue;
        }
        $check($table, static fn () => DB::connection('pgsql')->table($table)->exists());
        if ($annual && in_array($classifier, ['okpd2', 'okved2'], true)) {
            $check($table.' known validity', static fn () => DB::connection('pgsql')->table($table)->exists()
                && ! DB::connection('pgsql')->table($table)->whereNull('valid_from')->exists());
        }
    }
}
exit($failures === 0 ? 0 : 1);
