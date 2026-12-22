<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Platform\Capabilities\SupportedDocumentAccessCapability;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Repositories\Procurement\BrowseHub\BrowseHubWorkRepository;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\ExecutorPlatformOutbound;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** Each operation gets its own transfer counters and the sole recorded physical-send gate. */
final readonly class RuntimeDownloadHandler implements StageHandler
{
    public function __construct(private ProfileResolver $routes, private PlatformRegistry $platforms, private DownloadPolicy $policy, private ?UrlPolicy $urls = null, private DocumentAccessReadRepository $reads = new DocumentAccessReadRepository) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DownloadInput) {
            throw new \InvalidArgumentException('Download input required.');
        }
        $lease = $execution->lease();
        $uploaded = BrowseHubWorkRepository::uploadedForLease($lease, null);
        if ((! $uploaded && app(DocumentBackpressure::class)->paused('download'))
            || ! $this->reads->permitsDownload($lease->workId->value->value, $input->documentId,
                $uploaded || app(AutomaticDownloadPolicy::class)->enabled(), $uploaded)) {
            return new StageDeferred(DeferralReason::DependencyUnavailable, new RetryAt($execution->dbNow()->value->modify('+60 seconds')));
        }
        $platform = $this->reads->platform($input->documentId);
        $platformCode = $platform->string('code');
        $profileKey = $this->resolveDownloadRouteProfileKey($platformCode);
        try {
            $routePolicy = $profileKey !== null && $profileKey !== '' && $this->routes->snapshot(key: $profileKey) !== null
                ? $this->routes->profileByKey($profileKey)
                : $this->routes->profile();
        } catch (OutboundUnavailable $unavailable) {
            $outcome = $unavailable->outcome;

            return app(FetchOutcomeBridge::class)->failure(
                $outcome instanceof TransportDeferred
                    ? new FetchDeferred($outcome->reason, $outcome->retryAt)
                    : new FetchBlocked($outcome->reason));
        }
        $definition = $this->platforms->get(new PlatformCode($platformCode));
        if (! $definition->documents instanceof SupportedDocumentAccessCapability) {
            return new StageBlocked(BlockedReason::HandlerNotActivated);
        }
        $access = app($definition->documents->implementation);
        if (! $access instanceof DocumentAccessResolver) {
            throw new \LogicException('Invalid registered document access resolver.');
        }
        $origins = [];
        foreach ($this->platforms->all() as $registered) {
            array_push($origins, ...$registered->sourceTargets->origins());
        }
        $outbound = new ExecutorPlatformOutbound(app(CallerOutbound::class),
            app()->makeWith(CallerGate::class, ['routes' => $this->routes->outboundRoutes($routePolicy)]),
            $this->urls ?? new UrlPolicy($origins), new TransferBudget($this->policy->maxBytes * 3, $this->policy->maxBytes * 3),
            $routePolicy, $platform->int('id'));

        return app()->makeWith(DownloadHandler::class, ['access' => $access, 'outbound' => $outbound])->execute($input, $execution);
    }

    private function resolveDownloadRouteProfileKey(string $platformCode): ?string
    {
        try {
            $definition = $this->platforms->get(new PlatformCode($platformCode));
        } catch (InvalidPlatformDefinition) {
            return null;
        }

        $stageProfile = $definition->stageRouteProfileKey(StageCode::Download);
        if ($stageProfile !== null) {
            try {
                $configured = trim(app(DocumentAcquisitionSettings::class)->eis_download_route_profile);
                if ($configured !== '') {
                    return $configured;
                }
            } catch (MissingSettings|QueryException) {
                // Fall back to static platform definition when settings are absent.
            }
        }

        return $stageProfile;
    }
}
