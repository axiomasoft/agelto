<?php

declare(strict_types=1);

use App\Dto\Llm\AgentHub\AsyncOperationAck;
use App\Enums\Llm\AsyncOperationStatus;

test('перечисление статусов совпадает с типом llm_async_status в БД', function (): void {
    $migration = (string) file_get_contents(base_path('database/migrations/2026_07_04_099999_create_domain_enum_types.php'));
    preg_match("~'llm_async_status' => \[([^\]]+)\]~", $migration, $match);
    preg_match_all("~'([a-z_]+)'~", $match[1] ?? '', $values);

    expect(array_map(static fn (AsyncOperationStatus $s): string => $s->value, AsyncOperationStatus::cases()))
        ->toBe($values[1]);
});

test('терминальны только итоговые статусы хаба, остальные покрыты индексом опроса', function (): void {
    $migration = (string) file_get_contents(base_path('database/migrations/2026_11_30_100000_create_llm_execution_targets_and_async.php'));
    preg_match("~WHERE remote_status IN \(([^)]+)\)~", $migration, $match);
    preg_match_all("~'([a-z_]+)'~", $match[1] ?? '', $polled);
    $active = array_values(array_map(static fn (AsyncOperationStatus $s): string => $s->value,
        array_filter(AsyncOperationStatus::cases(), static fn (AsyncOperationStatus $s): bool => ! $s->isTerminal()
            && $s !== AsyncOperationStatus::Uploading)));

    expect(AsyncOperationStatus::terminalValues())->toBe(['completed', 'failed', 'validation_failed', 'cancelled', 'unknown_outcome'])
        ->and($active)->toBe($polled[1]);
});

test('статус хаба читается без учёта регистра, локальные шаги отвергаются', function (): void {
    $job = '0193b8f2-6c1e-7a3b-9c4d-5e6f7a8b9c0d';

    expect(AsyncOperationAck::fromMetadata(['job_id' => $job, 'status' => 'VALIDATION_FAILED'])->status)
        ->toBe(AsyncOperationStatus::ValidationFailed)
        ->and(AsyncOperationStatus::fromHub(42))->toBeNull()
        ->and(AsyncOperationStatus::fromHub('done'))->toBeNull()
        ->and(fn () => AsyncOperationAck::fromMetadata(['job_id' => $job, 'status' => 'submitting']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => AsyncOperationAck::fromMetadata(['job_id' => 'not-a-uuid', 'status' => 'queued']))
        ->toThrow(InvalidArgumentException::class);
});
