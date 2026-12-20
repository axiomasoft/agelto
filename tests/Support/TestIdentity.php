<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The single rule that maps a test process to the resources it may touch.
 *
 * Laravel's parallel runner (and ParaTest) names a worker by TEST_TOKEN; a process the tests spawn
 * (Horizon, daemons) inherits that variable and so belongs to the same worker. Without a token the
 * process is the serial runner. Everything a worker owns derives from the token here, so the bootstrap,
 * the filesystem isolation, the database routing and the Redis cleanup cannot disagree:
 *
 *  - PostgreSQL: agelto_test (serial) or agelto_test_test_{token}, the name Laravel gives a worker database;
 *  - Redis: a key prefix that is never a prefix of another worker's;
 *  - filesystem: storage/framework/testing/{root}, where a spawned runtime process takes its own root.
 *
 * This file is loaded before the autoloader (tests/bootstrap.php), so it depends on nothing.
 */
final readonly class TestIdentity
{
    public const string SERIAL_DATABASE = 'agelto_test';

    public const string INTEL_SERIAL_DATABASE = 'agelto_intel_test';

    private const string REDIS_NAMESPACE = 'agelto_core_test';

    private function __construct(
        public ?string $token,
        private ?string $runtimeProcess,
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(
            self::validated(self::variable('TEST_TOKEN'), 'TEST_TOKEN'),
            self::validated(self::variable('PROCESS_CORE_PROCESS') ?: self::mutationProcess(), 'PROCESS_CORE_PROCESS'),
        );
    }

    public static function forToken(?string $token): self
    {
        return new self(self::validated($token, 'token'), null);
    }

    public function isParallel(): bool
    {
        return $this->token !== null;
    }

    public function database(): string
    {
        return $this->token === null ? self::SERIAL_DATABASE : self::SERIAL_DATABASE.'_test_'.$this->token;
    }

    public function intelDatabase(): string
    {
        return $this->token === null ? self::INTEL_SERIAL_DATABASE : self::INTEL_SERIAL_DATABASE.'_test_'.$this->token;
    }

    /**
     * Serial keeps the rig's own prefix. A worker prefix differs before the first colon, so no prefix
     * (and no scan pattern built from one) can match another worker's keys.
     */
    public function redisPrefix(): string
    {
        return $this->token === null ? self::REDIS_NAMESPACE.':' : self::REDIS_NAMESPACE.'_t'.$this->token.':';
    }

    public function horizonPrefix(): string
    {
        return $this->redisPrefix().'horizon:';
    }

    /** Directory name under storage/framework/testing. A spawned runtime process owns its own root. */
    public function filesystemProcess(): string
    {
        return $this->runtimeProcess ?? $this->token ?? 'serial';
    }

    /**
     * pest --mutate re-runs the suite once per mutant in child processes that inherit the runner's
     * environment. Sharing the runner's root, the first child's teardown deleted it and the runner's
     * own teardown then failed, so each child takes a runtime root of its own (same database: the
     * children run one at a time after the runner's tests).
     */
    private static function mutationProcess(): ?string
    {
        $mutated = self::variable('PEST_MUTATION_TESTING');

        return $mutated === null || $mutated === '' ? null : 'runtime-mutation-'.getmypid();
    }

    private static function variable(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }

    private static function validated(?string $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            throw new RuntimeException("ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА: {$name} содержит недопустимые символы.");
        }

        return $value;
    }
}
