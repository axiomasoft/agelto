<?php

declare(strict_types=1);

use App\Services\Storage\MinioLifecycleManager;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    config([
        'filesystems.disks.s3' => [
            'bucket' => 'agelto-test',
            'endpoint' => 'http://minio.internal:9000',
            'key' => 'minio-user',
            'secret' => 'minio-secret',
        ],
    ]);
});

test('MinioLifecycleManager распознаёт Filter.And.Prefix без лишних предикатов и игнорирует правила с тегами или размером', function (): void {
    config([
        'partitioning.minio_lifecycle' => [
            'llm_calls' => ['prefix' => 'ai/llm-calls/', 'expire_days' => 30],
            'tagged_same' => ['prefix' => 'exports/', 'expire_days' => 7],
            'sized_same' => ['prefix' => 'logs/', 'expire_days' => 14],
        ],
    ]);

    Process::fake([
        '*ilm*ls*' => Process::result(output: json_encode([
            'status' => 'success',
            'config' => [
                'Rules' => [
                    [
                        'ID' => 'and-prefix-only',
                        'Status' => 'Enabled',
                        'Filter' => ['And' => ['Prefix' => 'ai/llm-calls/', 'Tags' => []]],
                        'Expiration' => ['Days' => 30],
                    ],
                    [
                        'ID' => 'tagged-rule',
                        'Status' => 'Enabled',
                        'Filter' => ['And' => ['Prefix' => 'exports/', 'Tags' => [['Key' => 'keep', 'Value' => '1']]]],
                        'Expiration' => ['Days' => 3],
                    ],
                    [
                        'ID' => 'sized-rule',
                        'Status' => 'Enabled',
                        'Filter' => ['And' => ['Prefix' => 'logs/', 'ObjectSizeGreaterThan' => 1024]],
                        'Expiration' => ['Days' => 5],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)),
        '*ilm*add*' => Process::result(output: '{"status":"success"}'),
    ]);

    $report = app(MinioLifecycleManager::class)->apply();

    expect($report)->toBe([
        ['key' => 'llm_calls', 'prefix' => 'ai/llm-calls/', 'expire_days' => 30, 'applied' => false],
        ['key' => 'tagged_same', 'prefix' => 'exports/', 'expire_days' => 7, 'applied' => true],
        ['key' => 'sized_same', 'prefix' => 'logs/', 'expire_days' => 14, 'applied' => true],
    ]);

    Process::assertNotRan(fn ($process): bool => in_array('edit', $process->command, true) || in_array('remove', $process->command, true));
    Process::assertRan(fn ($process): bool => in_array('add', $process->command, true) && in_array('exports/', $process->command, true));
    Process::assertRan(fn ($process): bool => in_array('add', $process->command, true) && in_array('logs/', $process->command, true));
});

test('MinioLifecycleManager не считает правило без Expiration.Days совпавшим и обновляет устаревший expire_days через edit', function (): void {
    config([
        'partitioning.minio_lifecycle' => [
            'noncurrent_only' => ['prefix' => 'staging/', 'expire_days' => 1],
            'llm_calls' => ['prefix' => 'ai/llm-calls/', 'expire_days' => 90],
        ],
    ]);

    Process::fake([
        '*ilm*ls*' => Process::result(output: json_encode([
            'status' => 'success',
            'config' => [
                'Rules' => [
                    [
                        'ID' => 'noncurrent-rule',
                        'Status' => 'Enabled',
                        'Filter' => ['Prefix' => 'staging/'],
                        'NoncurrentVersionExpiration' => ['NoncurrentDays' => 1],
                    ],
                    [
                        'ID' => 'old-llm-rule',
                        'Status' => 'Enabled',
                        'Filter' => ['Prefix' => 'ai/llm-calls/'],
                        'Expiration' => ['Days' => 30],
                    ],
                    [
                        'ID' => 'foreign-rule',
                        'Status' => 'Enabled',
                        'Filter' => ['Prefix' => 'other/'],
                        'Expiration' => ['Days' => 365],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)),
        '*ilm*add*' => Process::result(output: '{"status":"success"}'),
        '*ilm*edit*' => Process::result(output: '{"status":"success"}'),
    ]);

    $report = app(MinioLifecycleManager::class)->apply();

    expect($report)->toBe([
        ['key' => 'noncurrent_only', 'prefix' => 'staging/', 'expire_days' => 1, 'applied' => true],
        ['key' => 'llm_calls', 'prefix' => 'ai/llm-calls/', 'expire_days' => 90, 'applied' => true],
    ]);

    Process::assertRan(fn ($process): bool => in_array('add', $process->command, true)
        && in_array('staging/', $process->command, true)
        && in_array('1', $process->command, true));
    Process::assertRan(fn ($process): bool => in_array('edit', $process->command, true)
        && in_array('old-llm-rule', $process->command, true)
        && in_array('ai/llm-calls/', $process->command, true)
        && in_array('90', $process->command, true));
    Process::assertNotRan(fn ($process): bool => in_array('foreign-rule', $process->command, true));
});
