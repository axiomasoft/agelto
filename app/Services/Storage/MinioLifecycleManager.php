<?php

declare(strict_types=1);

namespace App\Services\Storage;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Применяет MinIO lifecycle rules из `partitioning.minio_lifecycle` для S3 disk.
 * Префикс ai/llm-calls/ содержит request/response blobs вызовов LLM и истекает по возрасту.
 *
 * Использует mc CLI. Перед mc ilm rule add читает существующие правила через
 * mc ilm rule ls --json, пропускает уже совпадающее правило и обновляет устаревшее
 * правило того же префикса по его ID через mc ilm rule edit.
 */
final readonly class MinioLifecycleManager
{
    private const string ALIAS = 'agelto-storage-lifecycle';

    /**
     * @return list<array{key: string, prefix: string, expire_days: int, applied: bool}>
     */
    public function apply(): array
    {
        $disk = $this->s3Disk();
        $target = self::ALIAS.'/'.$disk['bucket'];

        $existingRules = $this->existingRules($target);
        $report = [];

        foreach ($this->lifecycleRules() as $ruleKey => $rule) {
            $prefix = $rule['prefix'];
            $expireDays = $rule['expire_days'];
            $hasMatch = $this->hasMatchingRule($existingRules, $prefix, $expireDays);
            $staleRules = $this->staleExpirationRules($existingRules, $prefix, $expireDays);

            if ($hasMatch && $staleRules === []) {
                $report[] = ['key' => (string) $ruleKey, 'prefix' => $prefix, 'expire_days' => $expireDays, 'applied' => false];

                continue;
            }

            if ($hasMatch) {
                foreach ($staleRules as $stale) {
                    $this->mc(['ilm', 'rule', 'remove', '--id', $stale['id'], $target]);
                }
            } elseif ($staleRules !== []) {
                $primary = $staleRules[0];
                $this->mc([
                    'ilm', 'rule', 'edit',
                    '--id', $primary['id'],
                    '--prefix', $prefix,
                    '--expire-days', (string) $expireDays,
                    $target,
                ]);
                foreach (array_slice($staleRules, 1) as $extra) {
                    $this->mc(['ilm', 'rule', 'remove', '--id', $extra['id'], $target]);
                }
            } else {
                $this->mc([
                    'ilm', 'rule', 'add', $target,
                    '--prefix', $prefix,
                    '--expire-days', (string) $expireDays,
                ]);
            }

            $report[] = ['key' => (string) $ruleKey, 'prefix' => $prefix, 'expire_days' => $expireDays, 'applied' => true];
        }

        return $report;
    }

    /**
     * @return list<array{id: ?string, prefix: string, expire_days: ?int}>
     */
    private function existingRules(string $target): array
    {
        $result = Process::env([
            'MC_HOST_'.self::ALIAS => $this->aliasUrl(),
        ])->run(['mc', 'ilm', 'rule', 'ls', $target, '--json']);
        $payload = json_decode($result->output(), true);

        if (! is_array($payload)) {
            if ($result->failed()) {
                throw new RuntimeException('mc ilm rule ls failed: '.trim($result->errorOutput() ?: $result->output()));
            }

            throw new RuntimeException('mc ilm rule ls returned invalid JSON.');
        }

        if (($payload['status'] ?? null) === 'success') {
            $config = is_array($payload['config'] ?? null) ? $payload['config'] : [];
            $rules = $config['Rules'] ?? [];

            if (! is_array($rules)) {
                throw new RuntimeException('mc ilm rule ls returned an invalid Rules list.');
            }

            $existing = [];

            foreach ($rules as $rule) {
                if (! is_array($rule) || ! is_array($rule['Filter'] ?? null)) {
                    continue;
                }

                $status = $rule['Status'] ?? null;
                if (is_string($status) && strcasecmp($status, 'Enabled') !== 0) {
                    continue;
                }

                $prefix = $this->extractPurePrefix($rule['Filter']);
                if ($prefix === null) {
                    continue;
                }

                $idRaw = $rule['ID'] ?? null;
                $id = is_string($idRaw) && $idRaw !== '' ? $idRaw : null;

                $expiration = is_array($rule['Expiration'] ?? null) ? $rule['Expiration'] : null;
                $daysRaw = $expiration['Days'] ?? null;
                $days = is_int($daysRaw)
                    ? $daysRaw
                    : (is_string($daysRaw) && ctype_digit($daysRaw) ? (int) $daysRaw : null);

                $existing[] = ['id' => $id, 'prefix' => $prefix, 'expire_days' => $days];
            }

            return $existing;
        }

        // Бакет без ЛЮБОЙ lifecycle-конфигурации (первый запуск на свежем бакете) —
        // легитимный старт, не ошибка; любой другой код ошибки — реальная проблема (bucket
        // не существует, авторизация не прошла и т.п.), её нужно видеть.
        $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
        $cause = is_array($error['cause'] ?? null) ? $error['cause'] : [];
        $nestedError = is_array($cause['error'] ?? null) ? $cause['error'] : [];
        $code = $nestedError['Code'] ?? null;

        if ($code === 'NoSuchLifecycleConfiguration') {
            return [];
        }

        throw new RuntimeException(
            'mc ilm rule ls: '.(is_string($error['message'] ?? null) ? $error['message'] : trim($result->errorOutput())),
        );
    }

    /** @param array<mixed, mixed> $filter */
    private function extractPurePrefix(array $filter): ?string
    {
        $prefix = $filter['Prefix'] ?? null;
        if (is_string($prefix)) {
            if (isset($filter['Tag']) || isset($filter['Tags']) || isset($filter['ObjectSizeGreaterThan']) || isset($filter['ObjectSizeLessThan'])) {
                return null;
            }

            return $prefix;
        }

        $and = $filter['And'] ?? null;
        if (! is_array($and)) {
            return null;
        }

        $andPrefix = $and['Prefix'] ?? null;
        if (! is_string($andPrefix)) {
            return null;
        }

        if (
            ! empty($and['Tags'])
            || isset($and['Tag'])
            || isset($and['ObjectSizeGreaterThan'])
            || isset($and['ObjectSizeLessThan'])
        ) {
            return null;
        }

        return $andPrefix;
    }

    /**
     * @param  list<string>  $args
     */
    private function mc(array $args): void
    {
        $result = Process::env([
            'MC_HOST_'.self::ALIAS => $this->aliasUrl(),
        ])->run(array_merge(['mc'], $args));

        if ($result->failed()) {
            throw new RuntimeException('mc '.implode(' ', $args).': '.trim($result->errorOutput() ?: $result->output()));
        }
    }

    private function aliasUrl(): string
    {
        $disk = $this->s3Disk();
        $endpoint = rtrim($disk['endpoint'], '/');

        if ($endpoint === '') {
            throw new RuntimeException('S3 endpoint is required for MinIO lifecycle management.');
        }

        $parts = parse_url($endpoint);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('S3 endpoint must be an absolute URL for MinIO lifecycle management.');
        }

        $port = isset($parts['port']) ? ':'.$this->intValue($parts['port'], 'endpoint port') : '';
        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '';
        $key = rawurlencode($disk['key']);
        $secret = rawurlencode($disk['secret']);

        return "{$parts['scheme']}://{$key}:{$secret}@{$parts['host']}{$port}{$path}";
    }

    /** @return array{bucket: string, endpoint: string, key: string, secret: string} */
    private function s3Disk(): array
    {
        $disk = config('filesystems.disks.s3');

        if (! is_array($disk)) {
            throw new RuntimeException('S3 disk configuration is required for MinIO lifecycle management.');
        }

        return [
            'bucket' => $this->stringValue($disk['bucket'] ?? null, 'S3 bucket'),
            'endpoint' => $this->stringValue($disk['endpoint'] ?? null, 'S3 endpoint'),
            'key' => $this->stringValue($disk['key'] ?? null, 'S3 access key'),
            'secret' => $this->stringValue($disk['secret'] ?? null, 'S3 secret key'),
        ];
    }

    /** @return array<string, array{prefix: string, expire_days: int}> */
    private function lifecycleRules(): array
    {
        $rules = config('partitioning.minio_lifecycle');

        if (! is_array($rules)) {
            throw new RuntimeException('MinIO lifecycle configuration must be an object.');
        }

        $result = [];

        foreach ($rules as $key => $rule) {
            if (! is_string($key) || ! is_array($rule)) {
                throw new RuntimeException('MinIO lifecycle rule must have a string key and object value.');
            }

            $expireDays = $this->intValue($rule['expire_days'] ?? null, "MinIO lifecycle rule {$key}.expire_days");
            if ($expireDays <= 0) {
                throw new RuntimeException("MinIO lifecycle rule {$key}.expire_days must be positive.");
            }

            $result[$key] = [
                'prefix' => $this->stringValue($rule['prefix'] ?? null, "MinIO lifecycle rule {$key}.prefix"),
                'expire_days' => $expireDays,
            ];
        }

        return $result;
    }

    private function stringValue(mixed $value, string $context): string
    {
        if (! is_string($value) || $value === '') {
            throw new RuntimeException("{$context} must be a non-empty string.");
        }

        return $value;
    }

    private function intValue(mixed $value, string $context): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new RuntimeException("{$context} must be an integer.");
    }

    /**
     * @param  list<array{id: ?string, prefix: string, expire_days: ?int}>  $existingRules
     */
    private function hasMatchingRule(array $existingRules, string $prefix, int $expireDays): bool
    {
        foreach ($existingRules as $existing) {
            if ($existing['prefix'] === $prefix && $existing['expire_days'] === $expireDays) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{id: ?string, prefix: string, expire_days: ?int}>  $existingRules
     * @return list<array{id: string, prefix: string, expire_days: int}>
     */
    private function staleExpirationRules(array $existingRules, string $prefix, int $expireDays): array
    {
        $stale = [];
        foreach ($existingRules as $existing) {
            if (
                $existing['prefix'] === $prefix
                && $existing['id'] !== null
                && $existing['expire_days'] !== null
                && $existing['expire_days'] !== $expireDays
            ) {
                $stale[] = [
                    'id' => $existing['id'],
                    'prefix' => $existing['prefix'],
                    'expire_days' => $existing['expire_days'],
                ];
            }
        }

        return $stale;
    }
}
