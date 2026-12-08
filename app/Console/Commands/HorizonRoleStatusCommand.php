<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\HorizonRoleStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Check that a specific Horizon role master supervisor is running in Redis')]
#[AsCommand(name: 'horizon:role-status')]
#[Signature('horizon:role-status {--role= : Horizon role (core or prepare)} {--environment= : Explicit Horizon environment name}')]
final class HorizonRoleStatusCommand extends Command
{
    public function handle(MasterSupervisorRepository $masterSupervisorRepository): int
    {
        $role = $this->resolveRole();
        if ($role === null) {
            $this->components->error('Horizon role must be "core" or "prepare".');

            return self::INVALID;
        }

        $expectedEnvironments = $this->resolveExpectedEnvironments($role);
        if ($expectedEnvironments === null) {
            $this->components->error("Horizon environment does not match role [{$role}].");

            return self::INVALID;
        }

        $status = HorizonRoleStatus::evaluateRole(
            $masterSupervisorRepository->all(),
            $role,
            $expectedEnvironments,
        );

        if ($status === HorizonRoleStatus::STATUS_RUNNING) {
            $this->components->info("Horizon role [{$role}] is running.");

            return self::SUCCESS;
        }

        if ($status === HorizonRoleStatus::STATUS_PAUSED) {
            $this->components->warn("Horizon role [{$role}] is paused.");

            return HorizonRoleStatus::STATUS_PAUSED;
        }

        $this->components->error("Horizon role [{$role}] has no active running supervisor.");

        return HorizonRoleStatus::STATUS_INACTIVE;
    }

    private function resolveRole(): ?string
    {
        $option = $this->option('role');
        if (is_string($option) && trim($option) !== '') {
            $normalized = strtolower(trim($option));

            return in_array($normalized, ['core', 'prepare'], true) ? $normalized : null;
        }

        $envRole = config('horizon.role');
        if (is_string($envRole) && trim($envRole) !== '') {
            $normalized = strtolower(trim($envRole));

            return in_array($normalized, ['core', 'prepare'], true) ? $normalized : null;
        }

        $horizonEnv = config('horizon.env');
        if ($horizonEnv === 'prepare') {
            return 'prepare';
        }
        if (is_string($horizonEnv) && in_array($horizonEnv, HorizonRoleStatus::CORE_ENVIRONMENTS, true)) {
            return 'core';
        }

        return null;
    }

    /** @return non-empty-list<string>|null */
    private function resolveExpectedEnvironments(string $role): ?array
    {
        $allowedForRole = HorizonRoleStatus::allowedEnvironmentsForRole($role);

        $explicitEnv = $this->option('environment');
        if (is_string($explicitEnv) && trim($explicitEnv) !== '') {
            $trimmed = trim($explicitEnv);

            return in_array($trimmed, $allowedForRole, true) ? [$trimmed] : null;
        }

        $configuredEnv = config('horizon.env');
        if (is_string($configuredEnv) && in_array($configuredEnv, $allowedForRole, true)) {
            return [$configuredEnv];
        }

        return $allowedForRole;
    }
}
