<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Enums\Procurement\Process\Delivery\HorizonRole;
use App\Enums\Procurement\Process\Delivery\ProcessSupervisor;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

final readonly class HorizonRoleStatus
{
    public const array CORE_ENVIRONMENTS = ['production-core', 'staging-core', 'local-core', 'production', 'staging', 'local'];

    public const array PREPARE_ENVIRONMENTS = [HorizonRole::Prepare->value];

    public const int STATUS_RUNNING = 0;

    public const int STATUS_PAUSED = 1;

    public const int STATUS_INACTIVE = 2;

    /**
     * Evaluate a single Horizon role against the given master list.
     *
     * @param  array<array-key, mixed>  $masters
     * @param  non-empty-list<string>|null  $expectedEnvironments
     */
    public static function evaluateRole(array $masters, string $role, ?array $expectedEnvironments = null): int
    {
        if (HorizonRole::tryFrom($role) === null) {
            return self::STATUS_INACTIVE;
        }

        $expectedEnvironments ??= self::allowedEnvironmentsForRole($role);

        /** @var list<object{name?: mixed, environment?: mixed, pid?: mixed, status?: mixed, supervisors?: mixed}> $objects */
        $objects = array_values(array_filter(
            $masters,
            static fn (mixed $master): bool => is_object($master),
        ));

        $matching = array_values(array_filter(
            $objects,
            static fn (object $master): bool => is_string($master->environment ?? null)
                && in_array($master->environment, $expectedEnvironments, true),
        ));

        if ($matching === []) {
            return self::STATUS_INACTIVE;
        }

        foreach ($matching as $master) {
            if (($master->status ?? null) !== 'running') {
                continue;
            }

            if (self::hasValidSupervisorsForRole($master->supervisors ?? null, $role)) {
                return self::STATUS_RUNNING;
            }
        }

        foreach ($matching as $master) {
            if (($master->status ?? null) === 'paused') {
                return self::STATUS_PAUSED;
            }
        }

        return self::STATUS_INACTIVE;
    }

    /**
     * @return non-empty-list<string>
     */
    public static function allowedEnvironmentsForRole(string $role): array
    {
        return $role === HorizonRole::Prepare->value ? self::PREPARE_ENVIRONMENTS : self::CORE_ENVIRONMENTS;
    }

    public static function hasValidSupervisorsForRole(mixed $supervisors, string $role): bool
    {
        if (! is_array($supervisors) || $supervisors === []) {
            return false;
        }

        $names = array_values(array_filter($supervisors, static fn (mixed $item): bool => is_string($item) && $item !== ''));
        if ($names === []) {
            return false;
        }

        $hasPrepareSupervisor = false;
        foreach ($names as $name) {
            if ($name === ProcessSupervisor::Prepare->value || str_ends_with($name, ':'.ProcessSupervisor::Prepare->value)) {
                $hasPrepareSupervisor = true;
                break;
            }
        }

        if ($role === HorizonRole::Prepare->value) {
            return $hasPrepareSupervisor;
        }

        return ! $hasPrepareSupervisor;
    }

    public static function mastersAreReady(MasterSupervisorRepository $repository): bool
    {
        $masters = $repository->all();
        if ($masters === []) {
            return false;
        }

        $configuredEnv = config('horizon.env');
        if (is_string($configuredEnv) && in_array($configuredEnv, ['production', 'staging', 'local'], true)) {
            return self::monolithicMasterIsReady($masters, $configuredEnv);
        }

        return self::evaluateRole($masters, HorizonRole::Core->value) === self::STATUS_RUNNING
            && self::evaluateRole($masters, HorizonRole::Prepare->value) === self::STATUS_RUNNING;
    }

    /**
     * @param  array<array-key, mixed>  $masters
     */
    private static function monolithicMasterIsReady(array $masters, string $environment): bool
    {
        $matching = array_values(array_filter(
            $masters,
            static fn (mixed $master): bool => is_object($master)
                && ($master->environment ?? null) === $environment,
        ));

        if ($matching === []) {
            return false;
        }

        foreach ($matching as $master) {
            if (($master->status ?? null) !== 'running') {
                continue;
            }

            $supervisors = $master->supervisors ?? null;
            if (is_array($supervisors) && array_filter($supervisors, static fn (mixed $item): bool => is_string($item) && $item !== '') !== []) {
                return true;
            }
        }

        return false;
    }
}
