<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Models\Procurement\Crawler\Crawler;
use Illuminate\Support\Facades\DB;

return static function (Closure $check, ProcurementPreflightProfile $request, Crawler $profile, AcquisitionLaunch $launch, array $pools): array {
    $check('EIS detail privileges', static fn () => DB::scalar(<<<'SQL'
        SELECT bool_and(has_table_privilege('prc_eis_details', permission))
        FROM unnest(ARRAY['SELECT','INSERT','UPDATE']) AS permission
        SQL) === true);
    $strict = $request->preset === 'eis-2025';
    if ($request->preset !== null && ! $strict) {
        throw new InvalidArgumentException('Unsupported EIS preset.');
    }
    if ($strict) {
        $check('EIS archive profile 1 and all 365 daily windows', static function () use ($request, $profile, $launch): bool {
            $filter = $profile->filter;
            if (! $filter instanceof EisSearchFilter || $profile->listing_kind !== AcquisitionKind::Archive
                || ! $filter->stageCompleted || $filter->stageApplications || $filter->stageCancelled || $filter->stageCommission
                || $filter->priceFrom !== 100_000 || $filter->priceTo !== null || $filter->searchString !== null
                || $filter->okpd2Codes !== ['41', '42', '43'] || $filter->publishedFrom?->toDateString() !== $request->from?->format('Y-m-d')
                || $filter->publishedTo?->toDateString() !== $request->to?->format('Y-m-d')) {
                return false;
            }
            // Same plan as process:run --preview. Never allocate work.
            $day = $request->from;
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
    $check('EIS listing and detail use BrowseHub without direct access', static function () use ($pools): bool {
        $policy = app(EisPolicy::class);

        return $policy->listingTransport === SourceTransport::DesktopBrowser->value
            && $policy->detailTransport === SourceTransport::DesktopBrowser->value
            && ! $policy->listingDesktopAllowDirect && ! $policy->detailDesktopAllowDirect
            && $policy->listingSourceMode === 'csv' && $policy->detailSourceMode === 'html'
            && ($pools['listing'] ?? null) === $policy->listingDesktopRouteProfile
            && ($pools['detail'] ?? null) === $policy->detailDesktopRouteProfile;
    });
    foreach (['okpd2', 'okved2', 'ktru', 'kbk', 'okei', 'oktmo', 'etp', 'eis_doc_kinds',
        'eis_requirements', 'pp615_work_types', 'budget_levels', 'okopf'] as $classifier) {
        $table = 'ref_'.$classifier;
        if ($request->collection) {
            $check($table.' readable', static function () use ($table): bool {
                if (! DB::connection('pgsql')->table($table)->exists()) {
                    echo "WARN $table empty, enrichment pending\n";
                }

                return true;
            });

            continue;
        }
        $check($table, static fn () => DB::connection('pgsql')->table($table)->exists());
        if ($request->annual && in_array($classifier, ['okpd2', 'okved2'], true)) {
            $check($table.' known validity', static fn () => DB::connection('pgsql')->table($table)->exists()
                && ! DB::connection('pgsql')->table($table)->whereNull('valid_from')->exists());
        }
    }

    return ['browsehub' => true, 'stations' => $strict ? 1 : null];
};
