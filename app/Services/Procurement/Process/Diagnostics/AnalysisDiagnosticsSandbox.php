<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Управление диагностическими папками запусков анализа (`<ANALYSIS_RUNTIME_DIR>/<YYYY-MM>/<analysis_run_id>`).
 * Хранит относительный путь `diagnostics_rel_path` в `prc_analysis_run_states`, удаляет папку при успехе
 * после коммита транзакции и очищает старые папки по `ANALYSIS_RUNTIME_RETENTION_DAYS`.
 */
final class AnalysisDiagnosticsSandbox
{
    public const string DEFAULT_DIR = 'analysis-runtime';

    public const int DEFAULT_RETENTION_DAYS = 30;

    public const string RUN_STATE_NAMESPACE = 'analysis_runtime_diagnostics';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const string MONTH_PATTERN = '/^\d{4}-\d{2}$/D';

    /** @var array<string, true> */
    private static array $pendingTestingCleanups = [];

    public function rootDirectory(): string
    {
        $configured = function_exists('app') && app()->bound('config')
            ? config('llm.analysis_runtime.dir')
            : null;
        $raw = is_string($configured) ? trim($configured) : '';
        $dir = $raw !== '' ? $raw : self::DEFAULT_DIR;

        if (str_contains($dir, "\0")) {
            if ($this->isTestingEnvironment()) {
                return $this->defaultTestingRootDirectory();
            }

            throw new \InvalidArgumentException('Analysis runtime directory contains null bytes.');
        }

        if ($this->isTestingEnvironment()) {
            return $this->resolveTestingRootDirectory($dir);
        }

        if (preg_match('/(?:^|[\\\\\/])\.\.(?:$|[\\\\\/])/', $dir) === 1) {
            throw new \InvalidArgumentException('Analysis runtime directory must not contain traversal segments.');
        }

        if (str_starts_with($dir, '/')) {
            return self::normalizeAbsolutePath($dir)
                ?? throw new \InvalidArgumentException('Invalid absolute analysis runtime directory.');
        }

        $trimmed = trim($dir, '/');
        if ($trimmed === '') {
            $trimmed = self::DEFAULT_DIR;
        }

        if (str_starts_with($trimmed, 'storage/')) {
            return function_exists('base_path')
                ? rtrim(base_path($trimmed), '/')
                : rtrim(sys_get_temp_dir(), '/').'/'.$trimmed;
        }

        if (function_exists('storage_path')) {
            return rtrim(storage_path('app/private/'.$trimmed), '/');
        }

        return rtrim(sys_get_temp_dir(), '/').'/'.$trimmed;
    }

    public function retentionDays(): int
    {
        $configured = function_exists('app') && app()->bound('config')
            ? config('llm.analysis_runtime.retention_days')
            : null;

        return is_int($configured) && $configured >= 1 ? $configured : self::DEFAULT_RETENTION_DAYS;
    }

    public function normalizeRunId(string $analysisRunId): string
    {
        $normalized = strtolower(trim($analysisRunId));
        if (preg_match(self::UUID_PATTERN, $normalized) !== 1) {
            throw new \InvalidArgumentException('Analysis run ID must be a valid UUID.');
        }

        return $normalized;
    }

    public function isValidRelativePath(string $relativePath, string $analysisRunId): bool
    {
        $runId = $this->normalizeRunId($analysisRunId);
        $trimmed = trim($relativePath, '/');
        if ($trimmed === '' || str_contains($trimmed, "\0") || str_contains($trimmed, '..')) {
            return false;
        }

        if ($trimmed === $runId) {
            return true;
        }

        return preg_match('/^\d{4}-\d{2}\/'.preg_quote($runId, '/').'$/D', $trimmed) === 1;
    }

    public function findRelativePathOnDisk(string $analysisRunId): ?string
    {
        $runId = $this->normalizeRunId($analysisRunId);
        $root = $this->rootDirectory();
        if (! is_dir($root) || is_link($root)) {
            return null;
        }

        $entries = @scandir($root);
        if (! is_array($entries)) {
            return null;
        }

        $months = [];
        foreach ($entries as $entry) {
            if (preg_match(self::MONTH_PATTERN, $entry) === 1) {
                $months[] = $entry;
            }
        }
        sort($months, SORT_STRING);

        foreach ($months as $month) {
            $candidate = $root.'/'.$month.'/'.$runId;
            if (is_dir($candidate) && ! is_link($candidate)) {
                return $month.'/'.$runId;
            }
        }

        $flat = $root.'/'.$runId;
        if (is_dir($flat) && ! is_link($flat)) {
            return $runId;
        }

        return null;
    }

    public function resolveRelativePath(
        string $analysisRunId,
        ?string $preferredRelPath = null,
        ?\DateTimeInterface $at = null,
    ): string {
        $runId = $this->normalizeRunId($analysisRunId);
        if (is_string($preferredRelPath) && $this->isValidRelativePath($preferredRelPath, $runId)) {
            return trim($preferredRelPath, '/');
        }

        $onDisk = $this->findRelativePathOnDisk($runId);
        if ($onDisk !== null) {
            return $onDisk;
        }

        $timestamp = $at !== null
            ? CarbonImmutable::instance($at)->utc()
            : CarbonImmutable::now('UTC');

        return $timestamp->format('Y-m').'/'.$runId;
    }

    public function absoluteDirectory(string $relativePath): string
    {
        $trimmed = trim($relativePath, '/');
        if ($trimmed === '' || str_contains($trimmed, "\0") || str_contains($trimmed, '..')) {
            throw new \InvalidArgumentException('Invalid analysis diagnostics relative path.');
        }

        if (preg_match('/^(?:\d{4}-\d{2}\/)?[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $trimmed) !== 1) {
            throw new \InvalidArgumentException('Diagnostics relative path must be <YYYY-MM>/<uuid> or <uuid>.');
        }

        return $this->rootDirectory().'/'.$trimmed;
    }

    /**
     * @return array{rel_path: string, abs_path: string}
     */
    public function ensureDirectory(
        string $analysisRunId,
        ?string $preferredRelPath = null,
        ?\DateTimeInterface $at = null,
    ): array {
        $runId = $this->normalizeRunId($analysisRunId);
        $relPath = $this->resolveRelativePath($runId, $preferredRelPath, $at);
        $absPath = $this->absoluteDirectory($relPath);
        $root = $this->rootDirectory();

        $this->ensureSafeDirectory($root);
        $this->ensureSafeDirectory($absPath, mustLiveUnder: $root);

        return [
            'rel_path' => $relPath,
            'abs_path' => $absPath,
        ];
    }

    public function hasDirectory(string $analysisRunId): bool
    {
        return $this->findRelativePathOnDisk($analysisRunId) !== null;
    }

    public function deleteForRun(string $analysisRunId): bool
    {
        $runId = $this->normalizeRunId($analysisRunId);
        $root = $this->rootDirectory();
        if (! is_dir($root) || is_link($root)) {
            return false;
        }

        $entries = @scandir($root);
        if (! is_array($entries)) {
            return false;
        }

        $deleted = false;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($entry === $runId) {
                $target = $root.'/'.$runId;
                if ($this->deleteRunDirectorySafely($target, $root)) {
                    $deleted = true;
                }

                continue;
            }
            if (preg_match(self::MONTH_PATTERN, $entry) !== 1) {
                continue;
            }
            $monthDir = $root.'/'.$entry;
            if (! is_dir($monthDir) || is_link($monthDir)) {
                continue;
            }
            $target = $monthDir.'/'.$runId;
            if (is_dir($target) && ! is_link($target) && $this->deleteRunDirectorySafely($target, $root)) {
                $deleted = true;
                $this->removeMonthDirIfEmpty($monthDir);
            }
        }

        return $deleted;
    }

    public function purgeExpired(?int $retentionDays = null, ?int $maxDeletes = null, ?int $nowUnix = null): int
    {
        $days = max(1, $retentionDays ?? $this->retentionDays());
        $cutoff = ($nowUnix ?? time()) - ($days * 86400);
        $root = $this->rootDirectory();

        if (! is_dir($root) || is_link($root)) {
            return 0;
        }

        $entries = @scandir($root);
        if (! is_array($entries)) {
            return 0;
        }
        sort($entries, SORT_STRING);

        $deleted = 0;
        foreach ($entries as $entry) {
            if ($maxDeletes !== null && $deleted >= $maxDeletes) {
                break;
            }
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $entryPath = $root.'/'.$entry;
            if (is_link($entryPath) || ! is_dir($entryPath)) {
                continue;
            }

            if (preg_match(self::UUID_PATTERN, $entry) === 1) {
                if ($this->isDirectoryOlderThan($entryPath, $cutoff) && $this->deleteRunDirectorySafely($entryPath, $root)) {
                    $this->clearRunState($entry);
                    $deleted++;
                }

                continue;
            }

            if (preg_match(self::MONTH_PATTERN, $entry) !== 1) {
                continue;
            }

            $children = @scandir($entryPath);
            if (! is_array($children)) {
                continue;
            }
            sort($children, SORT_STRING);

            foreach ($children as $child) {
                if ($maxDeletes !== null && $deleted >= $maxDeletes) {
                    break;
                }
                if ($child === '.' || $child === '..' || preg_match(self::UUID_PATTERN, $child) !== 1) {
                    continue;
                }
                $runDir = $entryPath.'/'.$child;
                if (is_link($runDir) || ! is_dir($runDir)) {
                    continue;
                }
                if ($this->isDirectoryOlderThan($runDir, $cutoff) && $this->deleteRunDirectorySafely($runDir, $root)) {
                    $this->clearRunState($child);
                    $deleted++;
                }
            }

            $this->removeMonthDirIfEmpty($entryPath);
        }

        $this->purgeExpiredRunStates($cutoff);

        return $deleted;
    }

    public function persistRunState(
        string $analysisRunId,
        string $relPath,
        string $status,
        ?string $lastOutcome = null,
        ?string $lastErrorCode = null,
    ): void {
        if (! $this->canUseDatabase()) {
            return;
        }

        try {
            if (! DB::table('prc_analysis_runs')->where('id', $analysisRunId)->exists()) {
                return;
            }

            $now = now('UTC');
            $expiresAt = $now->copy()->addDays($this->retentionDays());
            $payload = json_encode(array_filter([
                'diagnostics_rel_path' => $relPath,
                'status' => $status,
                'last_outcome' => $lastOutcome,
                'last_error_code' => $lastErrorCode,
                'updated_at' => $now->toIso8601String(),
            ], static fn (mixed $v): bool => $v !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            DB::table('prc_analysis_run_states')->updateOrInsert(
                [
                    'analysis_run_id' => $analysisRunId,
                    'namespace' => self::RUN_STATE_NAMESPACE,
                    'state_key' => '',
                ],
                [
                    'locked' => false,
                    'payload' => $payload,
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        } catch (\Throwable $failure) {
            $this->warnSafe('analysis_diagnostics_state_persist_failed', $analysisRunId, $failure);
        }
    }

    public function clearRunState(string $analysisRunId): void
    {
        if (! $this->canUseDatabase()) {
            return;
        }

        try {
            DB::table('prc_analysis_run_states')
                ->where('analysis_run_id', $analysisRunId)
                ->where('namespace', self::RUN_STATE_NAMESPACE)
                ->delete();
        } catch (\Throwable $failure) {
            $this->warnSafe('analysis_diagnostics_state_clear_failed', $analysisRunId, $failure);
        }
    }

    public function persistedRelativePath(string $analysisRunId): ?string
    {
        $runId = $this->normalizeRunId($analysisRunId);
        if ($this->canUseDatabase()) {
            try {
                $raw = DB::table('prc_analysis_run_states')
                    ->where('analysis_run_id', $runId)
                    ->where('namespace', self::RUN_STATE_NAMESPACE)
                    ->where('state_key', '')
                    ->value('payload');
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    $relPath = is_array($decoded) ? ($decoded['diagnostics_rel_path'] ?? null) : null;
                    if (is_string($relPath) && $this->isValidRelativePath($relPath, $runId)) {
                        return trim($relPath, '/');
                    }
                }
            } catch (\Throwable) {
                // Fall back to disk discovery.
            }
        }

        return $this->findRelativePathOnDisk($runId);
    }

    /**
     * Удаляет `prc_analysis_run_states` в текущей транзакции и ставит удаление папки
     * строго после внешнего commit (а в testing `RefreshDatabase` — через flush в WorkFinalizer).
     */
    public function scheduleCleanupAfterCommit(string $analysisRunId): void
    {
        $runId = $this->normalizeRunId($analysisRunId);
        $this->clearRunState($runId);

        if (! $this->canUseDatabase() || DB::transactionLevel() === 0) {
            $this->deleteForRunSafely($runId);

            return;
        }

        if ($this->isTestingEnvironment()) {
            self::$pendingTestingCleanups[$runId] = true;
        }

        DB::afterCommit(function () use ($runId): void {
            unset(self::$pendingTestingCleanups[$runId]);
            $this->deleteForRunSafely($runId);
        });
    }

    public function flushTestingPendingCleanups(): void
    {
        if (self::$pendingTestingCleanups === []) {
            return;
        }

        $pending = array_keys(self::$pendingTestingCleanups);
        self::$pendingTestingCleanups = [];

        if (! $this->isTestingEnvironment()) {
            return;
        }

        foreach ($pending as $runId) {
            $this->deleteForRunSafely($runId);
        }
    }

    public function discardPendingCleanups(): void
    {
        self::$pendingTestingCleanups = [];
    }

    private function deleteForRunSafely(string $analysisRunId): void
    {
        try {
            $this->deleteForRun($analysisRunId);
        } catch (\Throwable $failure) {
            $this->warnSafe('analysis_diagnostics_cleanup_failed', $analysisRunId, $failure);
        }
    }

    private function isDirectoryOlderThan(string $directory, int $cutoff): bool
    {
        clearstatcache(true, $directory);
        $mtime = @filemtime($directory);

        return is_int($mtime) && $mtime < $cutoff;
    }

    private function deleteRunDirectorySafely(string $target, string $root): bool
    {
        $normalizedRoot = self::normalizeAbsolutePath($root);
        $normalizedTarget = self::normalizeAbsolutePath($target);
        if ($normalizedRoot === null
            || $normalizedTarget === null
            || ! str_starts_with($normalizedTarget, $normalizedRoot.'/')
            || is_link($normalizedTarget)
            || ! is_dir($normalizedTarget)) {
            return false;
        }

        $realRoot = realpath($normalizedRoot);
        $realTarget = realpath($normalizedTarget);
        if ($realRoot === false || $realTarget === false || ! str_starts_with($realTarget, $realRoot.'/')) {
            return false;
        }

        (new Filesystem)->remove($realTarget);

        return ! file_exists($normalizedTarget);
    }

    private function purgeExpiredRunStates(int $cutoffUnix): void
    {
        if (! $this->canUseDatabase()) {
            return;
        }

        try {
            $cutoffAt = CarbonImmutable::createFromTimestampUTC($cutoffUnix);
            DB::table('prc_analysis_run_states')
                ->where('namespace', self::RUN_STATE_NAMESPACE)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', $cutoffAt)
                ->delete();
        } catch (\Throwable $failure) {
            $this->warnSafe('analysis_diagnostics_state_purge_failed', 'retention', $failure);
        }
    }

    private function removeMonthDirIfEmpty(string $monthDir): void
    {
        if (! is_dir($monthDir) || is_link($monthDir)) {
            return;
        }
        $entries = @scandir($monthDir);
        if (is_array($entries) && count($entries) <= 2) {
            @rmdir($monthDir);
        }
    }

    private function ensureSafeDirectory(string $path, ?string $mustLiveUnder = null): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing symlink in analysis diagnostics path: '.$path);
        }

        if ($mustLiveUnder !== null) {
            $normalizedRoot = self::normalizeAbsolutePath($mustLiveUnder);
            $normalizedPath = self::normalizeAbsolutePath($path);
            if ($normalizedRoot === null || $normalizedPath === null || ! str_starts_with($normalizedPath, $normalizedRoot.'/')) {
                throw new RuntimeException('Analysis diagnostics path escapes configured root.');
            }
        }

        if (! is_dir($path) && ! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException('Unable to create analysis diagnostics directory: '.$path);
        }

        if ($mustLiveUnder !== null) {
            $realRoot = realpath($mustLiveUnder);
            $realPath = realpath($path);
            if ($realRoot === false || $realPath === false || ! str_starts_with($realPath, $realRoot.'/')) {
                throw new RuntimeException('Analysis diagnostics directory resolved outside configured root.');
            }
        }
    }

    private function isTestingEnvironment(): bool
    {
        return function_exists('app') && app()->bound('config') && app()->environment('testing');
    }

    private function canUseDatabase(): bool
    {
        return function_exists('app') && app()->bound('db');
    }

    private function defaultTestingRootDirectory(): string
    {
        if (function_exists('app') && app()->bound('filesystem')) {
            try {
                return rtrim(Storage::disk('local')->path(self::DEFAULT_DIR), '/');
            } catch (\Throwable) {
                // Fall back to testing temp root.
            }
        }

        return $this->testingTempBase().'/'.self::DEFAULT_DIR;
    }

    private function resolveTestingRootDirectory(string $dir): string
    {
        if (preg_match('/(?:^|[\\\\\/])\.\.(?:$|[\\\\\/])/', $dir) === 1) {
            return $this->defaultTestingRootDirectory();
        }

        if (str_starts_with($dir, '/')) {
            $confined = $this->confineToTestingRoots($dir);

            return $confined ?? $this->defaultTestingRootDirectory();
        }

        $trimmed = trim($dir, '/');
        if (str_starts_with($trimmed, 'storage/app/private/')) {
            $trimmed = substr($trimmed, strlen('storage/app/private/'));
        }
        $trimmed = trim($trimmed, '/');
        if ($trimmed === '') {
            $trimmed = self::DEFAULT_DIR;
        }

        if (function_exists('app') && app()->bound('filesystem')) {
            try {
                return rtrim(Storage::disk('local')->path($trimmed), '/');
            } catch (\Throwable) {
                // Fall back to testing temp root.
            }
        }

        return $this->testingTempBase().'/'.$trimmed;
    }

    private function testingTempBase(): string
    {
        $configured = function_exists('app') && app()->bound('config')
            ? config('testing.temp_root')
            : null;
        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        return rtrim(sys_get_temp_dir(), '/');
    }

    private function confineToTestingRoots(string $candidate): ?string
    {
        $normalizedCandidate = self::normalizeAbsolutePath($candidate);
        if ($normalizedCandidate === null) {
            return null;
        }

        $roots = [];
        $fsRoot = config('testing.filesystem_root');
        if (is_string($fsRoot) && $fsRoot !== '') {
            $roots[] = $fsRoot;
        }
        $roots[] = $this->testingTempBase();

        foreach ($roots as $root) {
            $normalizedRoot = self::normalizeAbsolutePath($root);
            if ($normalizedRoot === null) {
                continue;
            }
            if ($normalizedCandidate !== $normalizedRoot && ! str_starts_with($normalizedCandidate, $normalizedRoot.'/')) {
                continue;
            }
            $realRoot = realpath($normalizedRoot);
            if ($realRoot === false) {
                continue;
            }
            $probe = $normalizedCandidate;
            while ($probe !== '/' && ! file_exists($probe)) {
                $parent = dirname($probe);
                if ($parent === $probe) {
                    break;
                }
                $probe = $parent;
            }
            $realProbe = realpath($probe);
            if ($realProbe !== false && ($realProbe === $realRoot || str_starts_with($realProbe, $realRoot.'/'))) {
                return $normalizedCandidate;
            }
        }

        return null;
    }

    private static function normalizeAbsolutePath(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || ! str_starts_with($trimmed, '/')) {
            return null;
        }

        $parts = [];
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }

        return '/'.implode('/', $parts);
    }

    private function warnSafe(string $code, string $runId, \Throwable $failure): void
    {
        try {
            if (function_exists('app') && app()->bound('log')) {
                ProcessLog::deliveryWarning($code, [
                    'analysis_run_id' => $runId,
                    'exception' => $failure::class,
                ]);
            }
        } catch (\Throwable) {
            // Diagnostics failure must never propagate.
        }
    }
}
