<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** @return list<string> */
function agentHubReceiptRawTerminalStatuses(): array
{
    $schema = json_decode(
        (string) file_get_contents(base_path('tests/Fixtures/Llm/agenthub_terminal_receipt.v1.schema.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    return $schema['properties']['status']['enum'];
}

/** @return list<string> */
function agentHubReceiptTerminalStatuses(): array
{
    return array_map('strtolower', agentHubReceiptRawTerminalStatuses());
}

function asyncOperationsMigrationSource(): string
{
    return (string) file_get_contents(base_path('database/migrations/2026_11_30_100000_create_llm_execution_targets_and_async.php'));
}

test('перечисление статусов соответствует контракту AgentHub и колонке text в БД', function (): void {
    $migration = asyncOperationsMigrationSource();
    preg_match("~remote_status\s+text\s+NOT NULL\s+DEFAULT\s+'([a-z_]+)'~", $migration, $defaultMatch);
    preg_match("~WHERE remote_status IN \(([^)]+)\)~", $migration, $pollMatch);
    preg_match_all("~'([a-z_]+)'~", $pollMatch[1] ?? '', $polled);

    $terminal = agentHubReceiptTerminalStatuses();
    $nonTerminal = array_values(array_map(
        static fn (AsyncOperationStatus $s): string => $s->value,
        array_filter(AsyncOperationStatus::cases(), static fn (AsyncOperationStatus $s): bool => ! $s->isTerminal()),
    ));
    $localOnly = array_values(array_map(
        static fn (AsyncOperationStatus $s): string => $s->value,
        array_filter(AsyncOperationStatus::cases(), static fn (AsyncOperationStatus $s): bool => ! $s->isReportedByHub()),
    ));
    $caseValues = array_map(static fn (AsyncOperationStatus $s): string => $s->value, AsyncOperationStatus::cases());

    expect($defaultMatch[1] ?? null)->not->toBeNull()
        ->and(AsyncOperationStatus::terminalValues())->toBe($terminal)
        ->and($localOnly)->toBe([AsyncOperationStatus::Uploading->value, $defaultMatch[1]])
        ->and($nonTerminal)->toBe([AsyncOperationStatus::Uploading->value, ...$polled[1]])
        ->and($caseValues)->toBe([...$nonTerminal, ...$terminal])
        ->and(fn () => AsyncOperationStatus::from('invalid_status'))->toThrow(ValueError::class);
});

test('терминальны только итоговые статусы хаба, остальные покрыты индексом опроса', function (): void {
    $migration = asyncOperationsMigrationSource();
    preg_match("~WHERE remote_status IN \(([^)]+)\)~", $migration, $match);
    preg_match_all("~'([a-z_]+)'~", $match[1] ?? '', $polled);
    $terminal = agentHubReceiptTerminalStatuses();
    $active = array_values(array_map(static fn (AsyncOperationStatus $s): string => $s->value,
        array_filter(AsyncOperationStatus::cases(), static fn (AsyncOperationStatus $s): bool => ! $s->isTerminal()
            && $s !== AsyncOperationStatus::Uploading)));

    expect(AsyncOperationStatus::terminalValues())->toBe($terminal)
        ->and($active)->toBe($polled[1]);

    foreach (AsyncOperationStatus::cases() as $status) {
        expect($status->isTerminal())->toBe(in_array($status->value, $terminal, true));
    }
});

test('статус хаба читается без учёта регистра, локальные шаги отвергаются', function (): void {
    $job = '0193b8f2-6c1e-7a3b-9c4d-5e6f7a8b9c0d';

    foreach (agentHubReceiptRawTerminalStatuses() as $rawStatus) {
        $ack = AsyncOperationAck::fromMetadata(['job_id' => $job, 'status' => $rawStatus]);
        expect($ack->status->value)->toBe(strtolower($rawStatus))
            ->and($ack->status->isTerminal())->toBeTrue();
    }

    expect(AsyncOperationStatus::fromHub(42))->toBeNull()
        ->and(AsyncOperationStatus::fromHub('done'))->toBeNull()
        ->and(fn () => AsyncOperationAck::fromMetadata(['job_id' => $job, 'status' => 'submitting']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => AsyncOperationAck::fromMetadata(['job_id' => 'not-a-uuid', 'status' => 'queued']))
        ->toThrow(InvalidArgumentException::class);
});

test('репозиторий различает активные и терминальные статусы при восстановлении и опросе', function (): void {
    $job = '0193b8f2-6c1e-7a3b-9c4d-5e6f7a8b9c0d';
    $physical = '0193b8f2-6c1e-7a3b-9c4d-5e6f7a8b9c0e';
    $repository = new AsyncOperationRepository;

    $makeRow = static function (string $status, bool $expired, bool $evidenceExpired, ?string $receipt): object {
        return (object) [
            'connection_id' => 'conn-fixture',
            'remote_status' => $status,
            'expired' => $expired,
            'evidence_expired' => $evidenceExpired,
            'terminal_receipt_body' => $receipt,
        ];
    };

    $connection = Mockery::mock(Connection::class);
    DB::shouldReceive('connection')->andReturn($connection);

    $connection->shouldReceive('selectOne')
        ->times(5)
        ->withArgs(static fn (string $sql): bool => str_contains($sql, "encode(request_sha256,'hex')"))
        ->andReturn(
            $makeRow('queued', false, true, null),
            $makeRow('queued', true, false, '{"status":"COMPLETED"}'),
            $makeRow('completed', true, false, null),
            $makeRow('completed', true, true, null),
            $makeRow('completed', true, true, '{"status":"COMPLETED"}'),
        );

    $activeNotExpired = $repository->get($physical);
    $activeExpired = $repository->get($physical);
    $terminalEvidenceOpen = $repository->get($physical);
    $terminalEvidenceExpired = $repository->get($physical);
    $terminalWithReceipt = $repository->get($physical);

    expect($activeNotExpired)->not->toBeNull()
        ->and($repository->canRecoverInWork($activeNotExpired))->toBeTrue()
        ->and($repository->canRecoverInWork($activeExpired))->toBeFalse()
        ->and($repository->canRecoverInWork($terminalEvidenceOpen))->toBeTrue()
        ->and($repository->canRecoverInWork($terminalEvidenceExpired))->toBeFalse()
        ->and($repository->canRecoverInWork($terminalWithReceipt))->toBeTrue();

    $expectedTerminalPgArray = '{'.implode(',', agentHubReceiptTerminalStatuses()).'}';
    $ack = AsyncOperationAck::fromMetadata(['job_id' => $job, 'status' => 'COMPLETED']);

    $connection->shouldReceive('update')
        ->once()
        ->withArgs(static function (string $sql, array $bindings) use ($job, $physical, $expectedTerminalPgArray): bool {
            return str_contains($sql, 'NOT (remote_status::text = ANY(?::text[]))')
                && $bindings[0] === $job
                && $bindings[1] === $expectedTerminalPgArray
                && $bindings[2] === 'completed'
                && $bindings[3] === $expectedTerminalPgArray
                && $bindings[4] === false
                && $bindings[5] === 10
                && $bindings[6] === 200
                && $bindings[8] === $physical
                && $bindings[9] === $job
                && $bindings[10] === $job
                && $bindings[11] === $expectedTerminalPgArray
                && $bindings[12] === 'completed'
                && $bindings[13] === false;
        })
        ->andReturn(1);

    $repository->observe($physical, $ack, 200, 10);
});
