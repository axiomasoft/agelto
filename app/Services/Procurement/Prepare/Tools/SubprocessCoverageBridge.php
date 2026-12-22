<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use JsonException;

/**
 * Сбор PCOV-покрытия из изолированных PHP-подпроцессов в тестовом режиме.
 *
 * В продакшене и обычных запусках полностью выключен. Включается только в CLI при загруженном
 * `pcov` и явно заданных `AGELTO_SUBPROCESS_COVERAGE_DIR` и `AGELTO_SUBPROCESS_COVERAGE_RUN_ID`.
 * Дочерний процесс пишет только в собственный `$workspaceDirectory` (без расширения Landlock),
 * а родитель атомарно переносит проверенный JSON до удаления рабочего каталога.
 */
final class SubprocessCoverageBridge
{
    public const string FORMAT = 'agelto-subprocess-coverage/v1';

    private const int MAX_FILE_BYTES = 8_388_608;

    /**
     * @return array{
     *     target_dir: string,
     *     workspace_file: string,
     *     run_id: string,
     *     shard: string,
     *     sha: string,
     *     test_id: string,
     *     php_args: list<string>,
     *     script: string
     * }|null
     */
    public static function prepare(string $workspaceDirectory, string $script): ?array
    {
        if (PHP_SAPI !== 'cli' || ! extension_loaded('pcov') || ! app()->runningUnitTests()) {
            return null;
        }

        $testId = config('testing.subprocess_coverage_test');
        if (! is_string($testId) || preg_match('/^[a-f0-9]{64}$/D', $testId) !== 1) {
            return null;
        }

        $targetDir = self::envString('AGELTO_SUBPROCESS_COVERAGE_DIR');
        $runId = self::envString('AGELTO_SUBPROCESS_COVERAGE_RUN_ID');
        if ($targetDir === null || $runId === null || ! self::isSafeIdentifier($runId)) {
            return null;
        }

        $resolvedTarget = self::resolveAllowedTargetDirectory($targetDir);
        if ($resolvedTarget === null) {
            return null;
        }

        $shard = self::envString('AGELTO_SUBPROCESS_COVERAGE_SHARD');
        if ($shard === null || ! self::isSafeIdentifier($shard)) {
            return null;
        }

        $sha = self::envString('AGELTO_SUBPROCESS_COVERAGE_SHA');
        if ($sha === null || preg_match('/^[a-f0-9]{40}$/D', $sha) !== 1) {
            return null;
        }

        $nonce = bin2hex(random_bytes(12));
        $workspaceFile = rtrim($workspaceDirectory, '/').'/.subproc-cov-'.$nonce.'.json';
        $appRoot = rtrim(base_path(), '/');
        $appDir = $appRoot.'/app/';

        $wrapper = self::buildChildScript(
            originalScript: $script,
            outputPath: $workspaceFile,
            appDir: $appDir,
            runId: $runId,
            shard: $shard,
            sha: $sha,
            testId: $testId,
        );

        return [
            'target_dir' => $resolvedTarget,
            'workspace_file' => $workspaceFile,
            'run_id' => $runId,
            'shard' => $shard,
            'sha' => $sha,
            'test_id' => $testId,
            'php_args' => [
                '-d', 'pcov.enabled=1',
                '-d', 'pcov.directory='.$appRoot,
                '-d', 'pcov.exclude=~(vendor|storage|node_modules)~',
            ],
            'script' => $wrapper,
        ];
    }

    /**
     * Переносит проверенный файл покрытия из `$workspaceDirectory` в целевой каталог запуска.
     * Неполные записи, symlink, чужие идентификаторы и пути вне `app/` молча отбрасываются
     * и удаляются вместе с рабочим каталогом.
     *
     * @param  array{
     *     target_dir: string,
     *     workspace_file: string,
     *     run_id: string,
     *     shard: string,
     *     sha: string,
     *     test_id: string,
     *     php_args: list<string>,
     *     script: string
     * }  $context
     */
    public static function collect(array $context): void
    {
        if (! app()->runningUnitTests() || config('testing.subprocess_coverage_test') !== $context['test_id']) {
            return;
        }

        clearstatcache(true);
        $source = $context['workspace_file'];
        if (realpath($source) !== $source || ! is_file($source)) {
            return;
        }

        $size = @filesize($source);
        if (! is_int($size) || $size <= 0 || $size > self::MAX_FILE_BYTES) {
            @unlink($source);

            return;
        }

        $raw = @file_get_contents($source, length: self::MAX_FILE_BYTES + 1);
        @unlink($source);
        if (! is_string($raw) || strlen($raw) !== $size) {
            return;
        }

        try {
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        if (! is_array($decoded)
            || ($decoded['format'] ?? null) !== self::FORMAT
            || ($decoded['run_id'] ?? null) !== $context['run_id']
            || ($decoded['shard'] ?? null) !== $context['shard']
            || ($decoded['sha'] ?? null) !== $context['sha']
            || ($decoded['test_id'] ?? null) !== $context['test_id']
            || ! is_int($decoded['pid'] ?? null) || $decoded['pid'] <= 0
            || ! is_array($decoded['files'] ?? null)) {
            return;
        }

        $appDir = rtrim((string) realpath(base_path('app')), '/').'/';
        foreach ($decoded['files'] as $path => $lines) {
            if (! is_string($path) || ! str_starts_with($path, $appDir) || ! str_ends_with($path, '.php')
                || str_contains($path, "\0") || realpath($path) !== $path || ! is_file($path) || ! is_array($lines)) {
                return;
            }
        }

        if (self::resolveAllowedTargetDirectory($context['target_dir']) === null) {
            return;
        }
        $pid = $decoded['pid'];
        $filename = sprintf(
            '%s-%s-%d-%s.json',
            $context['run_id'],
            $context['shard'],
            $pid,
            bin2hex(random_bytes(8)),
        );
        $destination = $context['target_dir'].'/'.$filename;
        $temp = $destination.'.tmp';

        if (@file_put_contents($temp, $raw) !== strlen($raw)) {
            @unlink($temp);

            return;
        }

        if (! @rename($temp, $destination)) {
            @unlink($temp);
        }
    }

    private static function buildChildScript(
        string $originalScript,
        string $outputPath,
        string $appDir,
        string $runId,
        string $shard,
        string $sha,
        string $testId,
    ): string {
        $exportedOut = var_export($outputPath, true);
        $exportedApp = var_export($appDir, true);
        $exportedRunId = var_export($runId, true);
        $exportedShard = var_export($shard, true);
        $exportedTest = var_export($testId, true);
        $exportedSha = var_export($sha, true);
        $exportedFormat = var_export(self::FORMAT, true);

        return <<<PHP
if (function_exists('\\pcov\\start')) {
    \\register_shutdown_function(static function (): void {
        \\pcov\\stop();
        \$waiting = \\pcov\\waiting();
        \$collected = \\pcov\\collect(\\pcov\\inclusive, \$waiting);
        \$prefix = {$exportedApp};
        \$files = [];
        foreach (\$collected as \$file => \$lines) {
            if (! \\is_string(\$file) || ! \\is_array(\$lines)) {
                continue;
            }
            \$real = \\realpath(\$file);
            if (\$real === false || ! \\str_starts_with(\$real, \$prefix)) {
                continue;
            }
            \$filtered = [];
            foreach (\$lines as \$line => \$hit) {
                if (\\is_int(\$line) && \$line > 0 && \\is_int(\$hit) && (\$hit > 0 || \$hit === -1)) {
                    \$filtered[(string) \$line] = \$hit > 0 ? 1 : -1;
                }
            }
            if (\$filtered !== []) {
                \$files[\$real] = \$filtered;
            }
        }
        \$payload = \\json_encode([
            'format' => {$exportedFormat},
            'run_id' => {$exportedRunId},
            'shard' => {$exportedShard},
            'sha' => {$exportedSha},
            'test_id' => {$exportedTest},
            'pid' => \\getmypid(),
            'files' => \$files,
        ], \\JSON_UNESCAPED_SLASHES);
        if (\\is_string(\$payload)) {
            \$target = {$exportedOut};
            \$tmp = \$target.'.tmp';
            if (@\\file_put_contents(\$tmp, \$payload) !== \\strlen(\$payload) || ! @\\rename(\$tmp, \$target)) {
                @\\unlink(\$tmp);
            }
        }
    });
    \\pcov\\clear();
    \\pcov\\start();
}
{$originalScript}
PHP;
    }

    private static function resolveAllowedTargetDirectory(string $rawPath): ?string
    {
        if (realpath($rawPath) !== $rawPath || ! is_dir($rawPath) || ! is_writable($rawPath)) {
            return null;
        }

        if (dirname($rawPath) !== storage_path('app/release-quality')
            || preg_match('/^subproc-cov-[a-zA-Z0-9_-]{1,64}$/D', basename($rawPath)) !== 1) {
            return null;
        }

        return $rawPath;
    }

    private static function isSafeIdentifier(string $value): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/D', $value) === 1;
    }

    private static function envString(string $name): ?string
    {
        $value = getenv($name);
        if (! is_string($value)) {
            return null;
        }

        return $value !== '' ? $value : null;
    }
}
