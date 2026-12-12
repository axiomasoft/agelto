<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Execution;

use App\Dto\Procurement\Process\Authority\HandlerAuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\LanePolicy;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Repositories\Procurement\Process\Authority\HandlerAuthorityRepository;
use App\Repositories\Procurement\Process\Authority\LaneRepository;
use App\Repositories\Procurement\Process\Authority\LaneSettingsRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Process\Policy\ProcessLaneSettingsSynchronizer;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Идемпотентная boot/catalog материализация authority rows до первой работы:
 * control scopes и required lanes каждой schema-supported stage, handler-version rows при
 * registration. Каждая группа — отдельная короткая tx без admission, сети и work locks.
 * Чистый baseline install эти rows не создаёт: их создаёт вызов sync, не seed.
 */
final readonly class ProcessAuthoritySync
{
    public function __construct(
        private ProcessPolicy $policy,
        private ControlRepository $controls,
        private LaneRepository $lanes,
        private HandlerAuthorityRepository $handlers,
        private ProcessTransaction $transaction,
    ) {}

    public function ensureBaseline(): void
    {
        $scopes = [];
        $required = [];
        foreach (SchemaSupportedStages::stages() as $stage) {
            array_push($scopes, ...$this->policy->stageScopes($stage));
            array_push($required, ...$this->policy->requiredLanes($stage));
        }
        $this->transaction->run(fn () => $this->controls->ensureScopes($scopes));

        $baseLanes = array_values(array_filter($this->policy->lanes(), static fn (LanePolicy $lane): bool => in_array($lane->key, $required, true)));
        $this->transaction->run(function () use ($baseLanes): void {
            ProcessLaneSettingsSynchronizer::acquireTransactionLock();
            $lanes = $this->applyConcurrencySettings($baseLanes);
            $this->lanes->syncLanes(policies: $lanes, policyVersion: $this->policy->policyVersion);
        });
    }

    public function registerHandler(StageCode $stage, string $handlerVersion): HandlerAuthoritySnapshot
    {
        return $this->transaction->run(fn (): HandlerAuthoritySnapshot => $this->handlers->register(stage: $stage, handlerVersion: $handlerVersion));
    }

    /**
     * Applies persisted `PipelineConcurrencySettings` to managed lanes when running
     * with the configured policy version; falls back to `config/process.php` if settings
     * have not been migrated yet.
     *
     * @param  list<LanePolicy>  $lanes
     * @return list<LanePolicy>
     */
    private function applyConcurrencySettings(array $lanes): array
    {
        $configuredVersion = config('process.policy_version', 1);
        if (! is_int($configuredVersion) || $this->policy->policyVersion !== $configuredVersion) {
            return $lanes;
        }

        $targets = $this->loadLaneTargetsFromDatabase();
        if ($targets === null) {
            return $lanes;
        }

        return array_map(static function (LanePolicy $lane) use ($targets): LanePolicy {
            if (! isset($targets[$lane->key])) {
                return $lane;
            }

            $maxRunning = $targets[$lane->key]['running'];

            return new LanePolicy(
                key: $lane->key,
                parentKey: $lane->parentKey,
                maxOutstanding: $targets[$lane->key]['outstanding'],
                maxRunning: $maxRunning,
                lowWatermark: $targets[$lane->key]['low_watermark'],
                refillMax: $maxRunning,
            );
        }, $lanes);
    }

    /** @return array<string, array{running: int, outstanding: int, low_watermark: int}>|null */
    private function loadLaneTargetsFromDatabase(): ?array
    {
        try {
            return DB::transaction(static function (): array {
                // Instantiate directly rather than resolving through the container so
                // ensureBaseline() always bypasses Redis cache and reads committed DB rows
                // after acquiring the advisory lock, while eagerly triggering MissingSettings
                // inside the fallback try/catch.
                return ProcessLaneSettingsSynchronizer::laneTargets(new PipelineConcurrencySettings);
            });
        } catch (MissingSettings $missing) {
            // Only a completely absent group represents an installation before its settings migration.
            if (LaneSettingsRepository::hasSettingsGroup(PipelineConcurrencySettings::group())) {
                throw $missing;
            }

            return null;
        }
    }
}
