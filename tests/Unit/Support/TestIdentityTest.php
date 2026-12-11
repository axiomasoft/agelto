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

/**
 * Runs `$assert` with exactly the given identity variables, hiding whatever the runner (a parallel
 * worker sets TEST_TOKEN, a runtime process PROCESS_CORE_PROCESS) exported in $_SERVER, $_ENV and
 * the process environment, and restores all three afterwards.
 *
 * @param  array<string, string>  $variables
 */
function withIdentityEnvironment(array $variables, Closure $assert): void
{
    $names = ['TEST_TOKEN', 'PROCESS_CORE_PROCESS', 'PEST_MUTATION_TESTING'];
    $saved = [];
    foreach ($names as $name) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
    }
    foreach ($variables as $name => $value) {
        $_SERVER[$name] = $value;
    }

    try {
        $assert();
    } finally {
        foreach ($saved as $name => [$server, $env, $process]) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }
    }
}

test('a spawned runtime process takes its own filesystem root but keeps the token resources', function (): void {
    withIdentityEnvironment(['TEST_TOKEN' => 'w7', 'PROCESS_CORE_PROCESS' => 'runtime-42'], function (): void {
        $runtime = TestIdentity::fromEnvironment();
        expect($runtime->filesystemProcess())->toBe('runtime-42')
            ->and($runtime->database())->toBe('agelto_test_test_w7');
    });

    withIdentityEnvironment(['TEST_TOKEN' => 'w7'], function (): void {
        expect(TestIdentity::fromEnvironment()->filesystemProcess())->toBe('w7');
    });
});

test('a pest --mutate child process takes its own runtime root, not the runner one', function (): void {
    withIdentityEnvironment(['PEST_MUTATION_TESTING' => '/var/www/html/app/Example.php'], function (): void {
        $child = TestIdentity::fromEnvironment();
        expect($child->filesystemProcess())->toBe('runtime-mutation-'.getmypid())
            ->and($child->database())->toBe(TestIdentity::SERIAL_DATABASE);
    });
});

test('a token that could escape a name is rejected', function (string $token): void {
    expect(fn () => TestIdentity::forToken($token))->toThrow(RuntimeException::class, 'token');
})->with(['../x', 'a b', 'a:b', "a'b", '']);
