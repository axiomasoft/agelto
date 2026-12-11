<?php

declare(strict_types=1);

use Tests\Support\TestIdentity;

test('serial identity keeps the canonical rig resources', function (): void {
    $serial = TestIdentity::forToken(null);

    expect($serial->isParallel())->toBeFalse()
        ->and($serial->database())->toBe('agelto_test')
        ->and($serial->redisPrefix())->toBe('agelto_core_test:')
        ->and($serial->horizonPrefix())->toBe('agelto_core_test:horizon:');
});

test('a token owns its database and Redis namespace', function (): void {
    $worker = TestIdentity::forToken('opt2');

    expect($worker->isParallel())->toBeTrue()
        ->and($worker->database())->toBe('agelto_test_test_opt2')
        ->and($worker->redisPrefix())->toBe('agelto_core_test_topt2:')
        ->and($worker->horizonPrefix())->toBe('agelto_core_test_topt2:horizon:');
});

test('no worker prefix is a prefix of another worker or of the serial runner', function (): void {
    $prefixes = array_map(
        static fn (?string $token): string => TestIdentity::forToken($token)->redisPrefix(),
        [null, '1', '10', '11', 'opt', 'opt2'],
    );

    foreach ($prefixes as $one => $prefix) {
        foreach ($prefixes as $other => $candidate) {
            expect($one === $other || ! str_starts_with($candidate, $prefix))->toBeTrue("{$prefix} covers {$candidate}");
        }
    }
});

test('a spawned runtime process takes its own filesystem root but keeps the token resources', function (): void {
    $environment = [$_SERVER['TEST_TOKEN'] ?? null, $_SERVER['PROCESS_CORE_PROCESS'] ?? null];
    $_SERVER['TEST_TOKEN'] = 'w7';
    $_SERVER['PROCESS_CORE_PROCESS'] = 'runtime-42';

    try {
        $runtime = TestIdentity::fromEnvironment();
        expect($runtime->filesystemProcess())->toBe('runtime-42')
            ->and($runtime->database())->toBe('agelto_test_test_w7');

        unset($_SERVER['PROCESS_CORE_PROCESS']);
        expect(TestIdentity::fromEnvironment()->filesystemProcess())->toBe('w7');
    } finally {
        foreach (['TEST_TOKEN', 'PROCESS_CORE_PROCESS'] as $index => $name) {
            if ($environment[$index] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $environment[$index];
            }
        }
    }
});

test('a pest --mutate child process takes its own runtime root, not the runner one', function (): void {
    $environment = [$_SERVER['PEST_MUTATION_TESTING'] ?? null, $_SERVER['PROCESS_CORE_PROCESS'] ?? null];
    unset($_SERVER['PROCESS_CORE_PROCESS']);
    $_SERVER['PEST_MUTATION_TESTING'] = '/var/www/html/app/Example.php';

    try {
        $child = TestIdentity::fromEnvironment();
        expect($child->filesystemProcess())->toBe('runtime-mutation-'.getmypid())
            ->and($child->database())->toBe(TestIdentity::SERIAL_DATABASE);
    } finally {
        foreach (['PEST_MUTATION_TESTING', 'PROCESS_CORE_PROCESS'] as $index => $name) {
            if ($environment[$index] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $environment[$index];
            }
        }
    }
});

test('a token that could escape a name is rejected', function (string $token): void {
    expect(fn () => TestIdentity::forToken($token))->toThrow(RuntimeException::class, 'token');
})->with(['../x', 'a b', 'a:b', "a'b", '']);
