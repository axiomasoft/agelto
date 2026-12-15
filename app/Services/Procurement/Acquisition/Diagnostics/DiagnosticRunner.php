<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Diagnostics;

use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Health\CheckResult;
use App\Dto\Procurement\Health\HealthBaseline;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Diagnostics\DiagnosticInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Crawler\AdapterDiagnosticRepository;
use App\Services\Procurement\Acquisition\Listing\AcquisitionProfiles;
use App\Services\Procurement\Network\Contracts\DiagnosticCheck;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;

final readonly class DiagnosticRunner
{
    public function __construct(private AdapterDiagnosticRepository $diagnostics, private AcquisitionProfiles $profiles, private AcquisitionDiagnostic $diagnostic,
        private ProfileResolver $routes) {}

    public function run(DiagnosticCheck $check, PlatformDefinition $definition, int $platformId,
        HealthBaseline $baseline, \DateTimeImmutable $at): CheckResult
    {
        $from = $at->modify('-1 day')->setTime(0, 0);
        $through = $from->setTime(23, 59, 59);
        $profile = $this->diagnostics->firstFreshProfile($platformId);
        $pages = [];
        $requests = 0;
        $unavailable = null;
        if ($profile !== null) {
            $launch = $this->profiles->preparer($profile)->prepare($profile, AcquisitionKind::Archive, $from, $through);
            $plan = $check->plan($launch);
            $settings = AcquisitionConfiguration::decode($launch->configuration);
            $routes = $this->routes->profile($settings->routeProfileId);
            foreach ($plan->requests as $ordinal => $request) {
                $firstWindow = $launch->plan->windows[0] ?? throw new \LogicException('Diagnostic launch plan lacks a listing window.');
                try {
                    $result = $this->diagnostic->fetch($definition, $platformId, $request, $routes,
                        ContentHash::of($check->kind()->value.':'.$ordinal.':'.$launch->filter->payloadHash->hex
                            .':'.$firstWindow->cursor->payloadHash->hex));
                } catch (OutboundUnavailable $failure) {
                    $unavailable = $failure->outcome->reason;
                    break;
                }
                $requests += $result->requestsUsed;
                if ($result->value instanceof ListingFetched) {
                    $pages[] = $result->value->page;
                    if (! $result->value->page->assessment->usable()) {
                        break;
                    }
                } else {
                    if ($result->value instanceof FetchDeferred
                        || $result->value instanceof FetchBlocked) {
                        $unavailable = $result->value->reason;
                    }
                    break;
                }
            }
        }

        return $check->run(new DiagnosticInput($baseline, $pages, $requests, $profile?->id, $from, $through, $unavailable));
    }
}
