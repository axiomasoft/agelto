<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'desktop:workstation')]
final class DesktopWorkstationCommand extends Command
{
    protected $signature = 'desktop:workstation
        {action : register|bind|unbind|status|disable|enable|rotate-token|start-profiles|stop-profiles|release-profiles|set-driver}
        {--name= : Workstation name (for register)}
        {--route-profile= : Proxyma route profile key for dynamic auto-sync, e.g. stage-detail (for register)}
        {--workstation= : Workstation UUID (for bind/unbind/status/disable/enable/rotate-token/start-profiles/stop-profiles/release-profiles/set-driver)}
        {--profile= : Local browser profile name (for bind/unbind/start-profiles/stop-profiles/release-profiles/set-driver)}
        {--platform=default : Platform code for this binding (for bind)}
        {--metadata= : Optional JSON object with custom platform/profile metadata (for bind)}
        {--driver= : Browser driver kind: yandex_mv3|chromium_cdp (for bind/set-driver)}
        {--route= : Proxyma route UUID (for bind)}';

    protected $description = 'Manage desktop workstation registrations, Proxyma profile bindings, and sync status.';

    public function handle(DesktopWorkstationSyncService $sync): int
    {
        $action = (string) $this->argument('action');

        try {
            return match ($action) {
                'register' => $this->handleRegister($sync),
                'bind' => $this->handleBind($sync),
                'unbind' => $this->handleUnbind($sync),
                'status' => $this->handleStatus($sync),
                'disable' => $this->handleDisable($sync),
                'enable' => $this->handleEnable($sync),
                'rotate-token' => $this->handleRotateToken($sync),
                'start-profiles' => $this->handleDesiredRunning($sync, true, 'start-profiles'),
                'stop-profiles' => $this->handleDesiredRunning($sync, false, 'stop-profiles'),
                'release-profiles' => $this->handleDesiredRunning($sync, null, 'release-profiles'),
                'set-driver' => $this->handleSetDriver($sync),
                default => $this->failWith("Unsupported action: {$action}. Allowed: register, bind, unbind, status, disable, enable, rotate-token, start-profiles, stop-profiles, release-profiles, set-driver.", self::INVALID),
            };
        } catch (\InvalidArgumentException|\JsonException $e) {
            return $this->failWith($e->getMessage(), self::INVALID);
        } catch (\DomainException $e) {
            return $this->failWith($e->getMessage(), self::FAILURE);
        }
    }

    private function handleRegister(DesktopWorkstationSyncService $sync): int
    {
        $name = trim((string) $this->option('name'));
        if ($name === '') {
            return $this->failWith('--name is required for register.', self::INVALID);
        }

        $routeProfile = $this->option('route-profile');
        $profileKey = is_string($routeProfile) && trim($routeProfile) !== '' ? trim($routeProfile) : null;
        if ($profileKey !== null) {
            $exists = DB::table(PackageSchema::table('route_profiles'))
                ->where('tenant_key', TenantKey::SYSTEM)
                ->where('profile_key', $profileKey)
                ->whereNull('retired_at')
                ->exists();
            if (! $exists) {
                $this->getOutput()->getErrorStyle()->warning("Proxyma route profile '{$profileKey}' not found or retired; workstation will have 0 auto-managed profiles until it is created.");
            }
        }

        $created = $sync->registerWorkstation($name, $profileKey);
        $this->line(json_encode($created, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleBind(DesktopWorkstationSyncService $sync): int
    {
        $workstation = trim((string) $this->option('workstation'));
        $profile = trim((string) $this->option('profile'));
        $route = trim((string) $this->option('route'));
        if ($workstation === '' || $profile === '' || $route === '') {
            return $this->failWith('--workstation, --profile and --route are required for bind.', self::INVALID);
        }
        if (! Str::isUuid($workstation)) {
            return $this->failWith("--workstation must be a valid UUID (got: {$workstation}).", self::INVALID);
        }
        if (! Str::isUuid($route)) {
            return $this->failWith("--route must be a valid UUID (got: {$route}).", self::INVALID);
        }

        $platformOption = $this->option('platform');
        $platform = is_string($platformOption) && trim($platformOption) !== ''
            ? trim($platformOption)
            : DesktopWorkstationSyncService::DEFAULT_PLATFORM_CODE;
        $rawMeta = $this->option('metadata');
        $decodedMeta = is_string($rawMeta) && $rawMeta !== ''
            ? json_decode($rawMeta, true, 16, JSON_THROW_ON_ERROR)
            : null;
        if ($decodedMeta !== null && (! is_array($decodedMeta) || ($decodedMeta !== [] && array_is_list($decodedMeta)))) {
            return $this->failWith('--metadata must be a JSON object.', self::INVALID);
        }
        /** @var ?array<string, mixed> $metadata */
        $metadata = $decodedMeta;

        $driverOption = $this->option('driver');
        $driver = is_string($driverOption) && trim($driverOption) !== '' ? trim($driverOption) : null;
        if ($driver !== null) {
            $metadata ??= [];
            $metadata['driver_kind'] = $driver;
        }

        $bound = $sync->bindProfile($workstation, $profile, $route, $platform, $metadata);
        $this->line(json_encode($bound, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleUnbind(DesktopWorkstationSyncService $sync): int
    {
        $workstation = trim((string) $this->option('workstation'));
        $profile = trim((string) $this->option('profile'));
        if ($workstation === '' || $profile === '') {
            return $this->failWith('--workstation and --profile are required for unbind.', self::INVALID);
        }
        if (! Str::isUuid($workstation)) {
            return $this->failWith("--workstation must be a valid UUID (got: {$workstation}).", self::INVALID);
        }

        $unbound = $sync->bindProfile($workstation, $profile, null);
        $this->line(json_encode($unbound, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleStatus(DesktopWorkstationSyncService $sync): int
    {
        $rawWorkstation = $this->option('workstation');
        $workstationId = is_string($rawWorkstation) && trim($rawWorkstation) !== '' ? trim($rawWorkstation) : null;
        if ($workstationId !== null) {
            if (! Str::isUuid($workstationId)) {
                return $this->failWith("--workstation must be a valid UUID (got: {$workstationId}).", self::INVALID);
            }
            $ws = DB::table('prc_desktop_workstations')->where('id', $workstationId)->first(['id', 'name', 'enabled', 'route_profile_key', 'last_seen_at']);
            if ($ws === null) {
                return $this->failWith("Workstation not found: {$workstationId}", self::FAILURE);
            }
            $report = $sync->statusReport($workstationId);
            if ($report === []) {
                $wsName = is_string($ws->name ?? null) ? $ws->name : $workstationId;
                $wsRouteProfile = is_string($ws->route_profile_key ?? null) && $ws->route_profile_key !== '' ? $ws->route_profile_key : null;
                $reason = ! (bool) $ws->enabled
                    ? 'workstation is disabled (enabled=false)'
                    : ($ws->last_seen_at === null
                        ? 'agent has never polled /api/desktop/v1/config (last_seen_at=null)'
                        : ($wsRouteProfile !== null
                            ? "route_profile_key '{$wsRouteProfile}' has no active proxy members"
                            : 'no profiles bound yet (use desktop:workstation bind)'));
                $this->getOutput()->getErrorStyle()->warning("Workstation '{$wsName}' ({$workstationId}) has 0 profile bindings: {$reason}.");
            }
        } else {
            $report = $sync->statusReport(null);
        }

        $this->line(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleDisable(DesktopWorkstationSyncService $sync): int
    {
        $workstationId = $this->requireWorkstationUuid('disable');
        if ($workstationId === null) {
            return self::INVALID;
        }

        $sync->disableWorkstation($workstationId);
        $this->line(json_encode(['workstation_id' => $workstationId, 'enabled' => false], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleEnable(DesktopWorkstationSyncService $sync): int
    {
        $workstationId = $this->requireWorkstationUuid('enable');
        if ($workstationId === null) {
            return self::INVALID;
        }

        $sync->enableWorkstation($workstationId);
        $this->line(json_encode(['workstation_id' => $workstationId, 'enabled' => true], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleRotateToken(DesktopWorkstationSyncService $sync): int
    {
        $workstationId = $this->requireWorkstationUuid('rotate-token');
        if ($workstationId === null) {
            return self::INVALID;
        }

        $rotated = $sync->rotateWorkstationToken($workstationId);
        $this->line(json_encode($rotated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleDesiredRunning(DesktopWorkstationSyncService $sync, ?bool $desiredRunning, string $action): int
    {
        $workstationId = $this->requireWorkstationUuid($action);
        if ($workstationId === null) {
            return self::INVALID;
        }

        $profileOption = $this->option('profile');
        $profile = is_string($profileOption) && trim($profileOption) !== '' ? trim($profileOption) : null;
        $result = $sync->setProfilesDesiredRunning($workstationId, $desiredRunning, $profile);
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleSetDriver(DesktopWorkstationSyncService $sync): int
    {
        $workstationId = $this->requireWorkstationUuid('set-driver');
        if ($workstationId === null) {
            return self::INVALID;
        }

        $driver = trim((string) $this->option('driver'));
        if ($driver === '') {
            return $this->failWith('--driver is required for set-driver (yandex_mv3|chromium_cdp).', self::INVALID);
        }
        if (! in_array($driver, DesktopWorkstationSyncService::ALLOWED_DRIVER_KINDS, true)) {
            return $this->failWith(
                'Invalid --driver value: '.$driver.'. Allowed: '.implode(', ', DesktopWorkstationSyncService::ALLOWED_DRIVER_KINDS).'.',
                self::INVALID,
            );
        }

        $profileOption = $this->option('profile');
        $profile = is_string($profileOption) && trim($profileOption) !== '' ? trim($profileOption) : null;
        $result = $sync->setProfileDriverKind($workstationId, $driver, $profile);
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function requireWorkstationUuid(string $action): ?string
    {
        $workstation = trim((string) $this->option('workstation'));
        if ($workstation === '') {
            $this->error("--workstation is required for {$action}.");

            return null;
        }
        if (! Str::isUuid($workstation)) {
            $this->error("--workstation must be a valid UUID (got: {$workstation}).");

            return null;
        }

        return $workstation;
    }

    private function failWith(string $message, int $code = self::FAILURE): int
    {
        $this->error($message);

        return $code;
    }
}
