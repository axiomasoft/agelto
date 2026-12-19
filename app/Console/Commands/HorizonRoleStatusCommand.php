<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Procurement\Process\Delivery\HorizonRole;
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
            $this->components->error("Horizon environment does not match role [{$role->value}].");

            return self::INVALID;
        }

        $status = HorizonRoleStatus::evaluateRole(
            $masterSupervisorRepository->all(),
            $role->value,
            $expectedEnvironments,
        );

        if ($status === HorizonRoleStatus::STATUS_RUNNING) {
            $this->components->info("Horizon role [{$role->value}] is running.");

            return self::SUCCESS;
        }

        if ($status === HorizonRoleStatus::STATUS_PAUSED) {
            $this->components->warn("Horizon role [{$role->value}] is paused.");

            return HorizonRoleStatus::STATUS_PAUSED;
        }

        $this->components->error("Horizon role [{$role->value}] has no active running supervisor.");

        return HorizonRoleStatus::STATUS_INACTIVE;
    }

    private function resolveRole(): ?HorizonRole
    {
        $option = $this->option('role');
        if (is_string($option) && trim($option) !== '') {
            return HorizonRole::tryFrom(strtolower(trim($option)));
        }

        $envRole = config('horizon.role');
        if (is_string($envRole) && trim($envRole) !== '') {
            return HorizonRole::tryFrom(strtolower(trim($envRole)));
        }

        $horizonEnv = config('horizon.env');
        if ($horizonEnv === HorizonRole::Prepare->value) {
            return HorizonRole::Prepare;
        }
        if (is_string($horizonEnv) && in_array($horizonEnv, HorizonRoleStatus::CORE_ENVIRONMENTS, true)) {
            return HorizonRole::Core;
        }

        return null;
    }

    /** @return non-empty-list<string>|null */
    private function resolveExpectedEnvironments(HorizonRole $role): ?array
    {
        $allowedForRole = HorizonRoleStatus::allowedEnvironmentsForRole($role->value);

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
