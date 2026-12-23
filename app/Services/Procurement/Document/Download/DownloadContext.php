<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Platform\Capabilities\SupportedDocumentAccessCapability;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\DownloadTransportMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Document\DownloadStorageRepository;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** @phpstan-import-type AcquisitionSettings from DownloadHandler */
final readonly class DownloadContext
{
    public function __construct(
        private DownloadStorageRepository $storage,
        private ProcessClock $clock,
        private ?PlatformChallengeResolver $challenges,
    ) {}

    public function sanitizeFilename(string $raw): ?string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($raw)) ?? '';
        $candidate = basename(str_replace('\\', '/', $cleaned));
        if ($candidate === '' || $candidate === '.' || $candidate === '..' || strlen($candidate) > 255 || ! mb_check_encoding($candidate, 'UTF-8')) {
            return null;
        }

        return $candidate;
    }

    public function defer(DeferralReason $reason): StageDeferred
    {
        return new StageDeferred($reason, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
    }

    public function challengeResolver(): PlatformChallengeResolver
    {
        return $this->challenges ?? app(PlatformChallengeResolver::class);
    }

    public function resolvePlanPlatform(DownloadInput $input, DocumentFetchPlan $plan): ?PlatformCode
    {
        if ($plan->platform !== null) {
            return $plan->platform;
        }
        $code = $this->storage->platformCode($input->documentId);

        return $code !== null && $code !== '' ? new PlatformCode($code) : null;
    }

    /** @return AcquisitionSettings */
    public static function acquisitionSettings(?PlatformDefinition $definition = null): array
    {
        $route = $definition?->stageRouteProfileKey(StageCode::Download)
            ?? config()->string('outbound.routing.default_profile', 'default');
        $fields = $definition?->documents instanceof SupportedDocumentAccessCapability
            ? $definition->documents->settingsFields : null;
        if ($fields !== null) {
            try {
                $settings = app(DocumentAcquisitionSettings::class);
                $mode = $settings->{$fields->mode};
                $profile = $settings->{$fields->route};
                $failures = $settings->{$fields->maxFailures};
                $immediate = $settings->{$fields->immediateFallback};
                if (! is_string($mode) || ! is_string($profile) || ! is_int($failures) || ! is_bool($immediate)) {
                    throw new \LogicException('Invalid platform download settings.');
                }

                return [
                    'transportMode' => DownloadTransportMode::from($mode),
                    'maxHttpFailures' => $failures,
                    'challengeImmediate' => $immediate,
                    'routeProfileKey' => trim($profile) !== '' ? trim($profile) : $route,
                ];
            } catch (MissingSettings|QueryException) {
                // The static stage route remains authoritative without panel overrides.
            }
        }

        return [
            'transportMode' => $definition !== null && $fields === null
                ? DownloadTransportMode::HttpOnly : DownloadTransportMode::HttpThenBrowserFallback,
            'maxHttpFailures' => 3,
            'challengeImmediate' => true,
            'routeProfileKey' => $route,
        ];
    }
}
