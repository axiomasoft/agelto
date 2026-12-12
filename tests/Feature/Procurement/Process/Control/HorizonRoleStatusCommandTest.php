<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;

function fakeHorizonMasterRepository(array $masters): MasterSupervisorRepository
{
    return new class($masters) implements MasterSupervisorRepository
    {
        /** @param list<object> $masters */
        public function __construct(private array $masters) {}

        public function names(): array
        {
            return array_map(static fn (object $m): string => (string) ($m->name ?? ''), $this->masters);
        }

        public function all(): array
        {
            return $this->masters;
        }

        public function find($name): array
        {
            return [];
        }

        public function get(array $names): array
        {
            return $this->masters;
        }

        public function update(MasterSupervisor $master): void {}

        public function forget($name): void {}

        public function flushExpired(): void {}
    };
}

test('horizon:role-status --role=core проходит только при активном core-мастере и падает, если работает только prepare', function (): void {
    app()->instance(MasterSupervisorRepository::class, fakeHorizonMasterRepository([
        (object) [
            'name' => 'prepare-abcd',
            'environment' => 'prepare',
            'pid' => 101,
            'status' => 'running',
            'supervisors' => ['prepare-abcd:supervisor-process-prepare'],
        ],
    ]));

    expect(Artisan::call('horizon:role-status', ['--role' => 'prepare', '--environment' => 'prepare']))->toBe(0)
        ->and(Artisan::call('horizon:role-status', ['--role' => 'core', '--environment' => 'production-core']))->toBe(2);
});

test('horizon:role-status --role=prepare падает, если работает только core-мастер', function (): void {
    app()->instance(MasterSupervisorRepository::class, fakeHorizonMasterRepository([
        (object) [
            'name' => 'core-wxyz',
            'environment' => 'production-core',
            'pid' => 202,
            'status' => 'running',
            'supervisors' => ['core-wxyz:supervisor-1', 'core-wxyz:supervisor-process-ai'],
        ],
    ]));

    expect(Artisan::call('horizon:role-status', ['--role' => 'core', '--environment' => 'production-core']))->toBe(0)
        ->and(Artisan::call('horizon:role-status', ['--role' => 'prepare', '--environment' => 'prepare']))->toBe(2);
});

test('horizon:role-status отклоняет отсутствующий supervisor, paused-мастер и неверную роль', function (): void {
    app()->instance(MasterSupervisorRepository::class, fakeHorizonMasterRepository([
        (object) [
            'name' => 'prepare-empty',
            'environment' => 'prepare',
            'pid' => 303,
            'status' => 'running',
            'supervisors' => [],
        ],
    ]));

    expect(Artisan::call('horizon:role-status', ['--role' => 'prepare']))->toBe(2);

    app()->instance(MasterSupervisorRepository::class, fakeHorizonMasterRepository([
        (object) [
            'name' => 'core-paused',
            'environment' => 'local-core',
            'pid' => 304,
            'status' => 'paused',
            'supervisors' => ['core-paused:supervisor-1'],
        ],
    ]));

    expect(Artisan::call('horizon:role-status', ['--role' => 'core', '--environment' => 'local-core']))->toBe(1)
        ->and(Artisan::call('horizon:role-status', ['--role' => 'unknown']))->toBe(2)
        ->and(Artisan::call('horizon:role-status', ['--role' => 'prepare', '--environment' => 'production-core']))->toBe(2);
});
