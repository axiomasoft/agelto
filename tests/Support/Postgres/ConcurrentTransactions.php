<?php

declare(strict_types=1);

namespace Tests\Support\Postgres;

use Illuminate\Support\Facades\ParallelTesting;
use LogicException;
use RuntimeException;
use Tests\Support\Barrier;
use Tests\Support\TestEnvironmentGuard;

/**
 * Запускает критические секции в отдельных PHP-процессах с реальными PostgreSQL-соединениями.
 *
 * Каждый worker загружает testing-приложение, сообщает readiness через stdout и ждёт общий
 * stdin-барьер. Это исключает недетерминированные sleep из race-regressions.
 */
final class ConcurrentTransactions
{
    /**
     * Runs a worker that must be killed by SIGKILL. A clean exit, a non-zero exit or a failed setup throws
     * LogicException with the worker's output, so a guard or bootstrap error can never pass for the kill.
     */
    public static function executeKilled(string $code): void
    {
        $process = self::open(code: $code, waitForBarrier: false);
        try {
            $stdout = stream_get_contents($process['pipes'][1]);
            $stderr = stream_get_contents($process['pipes'][2]);
            // EOF on the pipes does not guarantee the child is already reaped.
            $deadline = hrtime(true) + Barrier::nanoseconds();
            do {
                $status = proc_get_status($process['process']);
                if (! $status['running']) {
                    break;
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);
            proc_close($process['process']);
        } finally {
            self::cleanupScript($process['script']);
        }

        if ($status['running'] || ! $status['signaled'] || $status['termsig'] !== SIGKILL) {
            throw new LogicException(sprintf(
                'PostgreSQL worker was expected to die from SIGKILL, got %s. stdout: %s stderr: %s',
                $status['running'] ? 'a live process' : ($status['signaled'] ? "signal {$status['termsig']}" : "exit code {$status['exitcode']}"),
                $stdout,
                $stderr,
            ));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function execute(string $code): array
    {
        $process = self::open(code: $code, waitForBarrier: false);
        try {
            $stdout = stream_get_contents($process['pipes'][1]);
            $stderr = stream_get_contents($process['pipes'][2]);
            $exitCode = proc_close($process['process']);
        } finally {
            self::cleanupScript($process['script']);
        }

        return self::result(stdout: $stdout, stderr: $stderr, exitCode: $exitCode);
    }

    /**
     * @param  array<string, string>  $workers  Идентификатор worker → тело с `return`.
     * @param  (\Closure(): void)|null  $afterRelease  Parent-side deterministic lock barrier; workers are already running.
     * @return array<string, array<string, mixed>>
     */
    public static function concurrently(array $workers, ?\Closure $afterRelease = null): array
    {
        $processes = [];

        try {
            foreach ($workers as $name => $code) {
                $processes[$name] = self::open(code: $code, waitForBarrier: true);
            }

            foreach ($processes as $process) {
                $ready = fgets($process['pipes'][1]);

                if ($ready !== "ready\n") {
                    $stderr = stream_get_contents($process['pipes'][2]);
                    proc_close($process['process']);

                    throw new RuntimeException("PostgreSQL worker did not reach the barrier: {$stderr}");
                }
            }

            foreach ($processes as $process) {
                fwrite($process['pipes'][0], "go\n");
                fclose($process['pipes'][0]);
            }

            try {
                $afterRelease?->__invoke();
            } catch (\Throwable $failure) {
                foreach ($processes as $process) {
                    proc_terminate($process['process'], 9);
                    foreach ($process['pipes'] as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process['process']);
                }

                throw $failure;
            }

            $results = [];

            foreach ($processes as $name => $process) {
                $stdout = stream_get_contents($process['pipes'][1]);
                $stderr = stream_get_contents($process['pipes'][2]);
                $exitCode = proc_close($process['process']);
                $results[$name] = self::result(stdout: $stdout, stderr: $stderr, exitCode: $exitCode);
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                self::cleanupScript($process['script']);
            }
        }
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>, script: string}
     */
    private static function open(string $code, bool $waitForBarrier): array
    {
        $database = config('database.connections.pgsql.database');
        $token = ParallelTesting::token();
        if ($token === false) {
            TestEnvironmentGuard::assertBootstrapTestDatabase(app());
        } else {
            TestEnvironmentGuard::assertParallelTestDatabase(app(), $database, (string) $token);
        }
        $databaseExport = self::export($database);
        $tokenExport = self::export($token === false ? false : (string) $token);
        $bootstrap = base_path('bootstrap/app.php');
        $autoload = base_path('vendor/autoload.php');
        $payload = base64_encode($code);
        $bootstrapExport = self::export($bootstrap);
        $autoloadExport = self::export($autoload);
        $waitForBarrierExport = self::export($waitForBarrier);
        $workerCode = self::decode($payload);
        $launcher = <<<PHP
putenv('APP_ENV=testing');
putenv('DB_DATABASE=agelto_test');
\$_SERVER['APP_ENV'] = 'testing';
\$_SERVER['DB_DATABASE'] = 'agelto_test';
\$_ENV['APP_ENV'] = 'testing';
\$_ENV['DB_DATABASE'] = 'agelto_test';
require {$autoloadExport};
\$app = require {$bootstrapExport};
\$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\$app->instance(\App\Services\Procurement\Process\Execution\StageRegistry::class, new \App\Services\Procurement\Process\Execution\StageRegistry);
config(['database.connections.pgsql.database' => 'agelto_test']);
\Illuminate\Support\Facades\DB::purge('pgsql');
\Tests\Support\TestFilesystemIsolation::configure(\$app);
\Tests\Support\TestEnvironmentGuard::assertBootstrapTestDatabase(\$app);
\Tests\Support\TestEnvironmentGuard::assertIsolatedTestFilesystem(\$app);
if ({$tokenExport} !== false) {
    config([
        'database.connections.pgsql.database' => {$databaseExport},
        'database.connections.intel.database' => \Tests\Support\TestIdentity::forToken({$tokenExport})->intelDatabase(),
    ]);
    \Illuminate\Support\Facades\DB::purge('intel');
    \Tests\Support\TestEnvironmentGuard::assertActiveIntelDatabase(\$app);
    \Illuminate\Support\Facades\DB::purge('pgsql');
    \Tests\Support\TestEnvironmentGuard::assertParallelTestDatabase(\$app, {$databaseExport}, {$tokenExport});
}
// Services resolved during bootstrap must not retain the purged connection.
\$app->forgetScopedInstances();
if ({$waitForBarrierExport}) {
    fwrite(STDOUT, "ready\\n");
    fgets(STDIN);
}
try {
    \$result = (static function (): mixed {
        {$workerCode}
    })();
    fwrite(STDOUT, json_encode(\$result, JSON_THROW_ON_ERROR)."\\n");
} catch (\Throwable \$exception) {
    fwrite(STDERR, (string) \$exception);
    exit(1);
}
PHP;

        $scriptDir = sys_get_temp_dir().'/pg-tx-'.bin2hex(random_bytes(8));
        $scriptPath = $scriptDir.'/worker.php';
        $handle = null;
        $process = null;
        $pipes = [];
        $started = false;

        try {
            $oldUmask = umask(0077);
            try {
                if (! @mkdir($scriptDir, 0700) || ! @chmod($scriptDir, 0700)) {
                    throw new RuntimeException('Could not create private PostgreSQL concurrency directory.');
                }
                $handle = @fopen($scriptPath, 'xb');
            } finally {
                umask($oldUmask);
            }

            if (! is_resource($handle)) {
                throw new RuntimeException('Could not create temporary PostgreSQL concurrency script.');
            }
            if (! @chmod($scriptPath, 0600)) {
                throw new RuntimeException('Could not restrict permissions on temporary PostgreSQL concurrency script.');
            }

            $contents = "<?php\n".$launcher;
            $total = strlen($contents);
            $written = 0;
            while ($written < $total) {
                $chunk = fwrite($handle, substr($contents, $written));
                if ($chunk === false || $chunk === 0) {
                    throw new RuntimeException('Could not write temporary PostgreSQL concurrency script.');
                }
                $written += $chunk;
            }
            if (! fflush($handle)) {
                throw new RuntimeException('Could not flush temporary PostgreSQL concurrency script.');
            }
            $closing = $handle;
            $handle = null;
            if (! fclose($closing)) {
                throw new RuntimeException('Could not close temporary PostgreSQL concurrency script.');
            }

            $process = proc_open(
                command: [PHP_BINARY, $scriptPath],
                descriptor_spec: [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                pipes: $pipes,
                options: ['bypass_shell' => true],
            );

            if (! is_resource($process)) {
                throw new RuntimeException('Could not start PostgreSQL concurrency worker.');
            }

            $started = true;

            return ['process' => $process, 'pipes' => $pipes, 'script' => $scriptPath];
        } catch (\Throwable $failure) {
            if (is_resource($process)) {
                @proc_terminate($process, 9);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        @fclose($pipe);
                    }
                }
                @proc_close($process);
            }

            throw $failure;
        } finally {
            if (! $started) {
                if (is_resource($handle)) {
                    @fclose($handle);
                }
                self::cleanupScript($scriptPath);
            }
        }
    }

    private static function cleanupScript(string $scriptPath): void
    {
        @unlink($scriptPath);
        @rmdir(dirname($scriptPath));
    }

    private static function decode(string $payload): string
    {
        return base64_decode($payload, true) ?: throw new RuntimeException('Could not decode PostgreSQL worker payload.');
    }

    private static function export(string|bool $value): string
    {
        return var_export($value, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(string $stdout, string $stderr, int $exitCode): array
    {
        if ($exitCode !== 0) {
            throw new RuntimeException("PostgreSQL worker failed: {$stderr}");
        }

        try {
            $result = json_decode(trim($stdout), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException("PostgreSQL worker returned invalid JSON: {$stdout}", previous: $exception);
        }

        if (! is_array($result)) {
            throw new RuntimeException('PostgreSQL worker must return a JSON object.');
        }

        return $result;
    }
}
