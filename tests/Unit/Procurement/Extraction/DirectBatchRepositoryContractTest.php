<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Batch\DirectBatchCompatibilityKey;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function contractCompatKey(): DirectBatchCompatibilityKey
{
    return new DirectBatchCompatibilityKey(
        provider: 'openai',
        accountId: 'acc-contract',
        catalogAccountId: null,
        model: 'gpt-4o-mini',
        apiVersion: 'v1',
        origin: 'https://api.openai.com',
        contextJson: '{"options":{"max_output_tokens":1024}}',
        promptFamily: 'rows:estimate.rows:v1:abc',
    );
}

test('DirectBatchRepository требует активную транзакцию для всех Locked-методов', function (): void {
    expect(DB::transactionLevel())->toBe(0);

    $repo = new DirectBatchRepository;
    $key = contractCompatKey();
    $uuid = (string) Str::uuid7();
    $hash = hash('sha256', 'contract');
    $now = CarbonImmutable::now('UTC');

    expect(fn () => $repo->findOrCreateCollectingLocked($key, 86400, 86400, 100800, 4))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->appendItemLocked($uuid, $uuid, $uuid, $uuid, $uuid, $uuid, $uuid, 1, 1, $hash, $hash, $hash, $hash, 'local', 'k', $hash, 128, '{}'))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markSealedLocked($uuid, $hash, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markUploadingLocked($uuid, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->saveUploadedFileLocked($uuid, 'file-1', 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markSubmittingLocked($uuid, $uuid, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markPollingLocked($uuid, 'batch_1', 'in_progress', $now, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markSubmitReconcilingLocked($uuid, $now, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markDownloadingLocked($uuid, 'completed', null, null, $now, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->saveArtifactMetadataLocked($uuid, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markSettlingLocked($uuid, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->markTerminalLocked($uuid, DirectBatchState::Completed, 1))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->updateItemFinancialStateLocked($uuid, DirectBatchItemFinancialState::Claimed))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction')
        ->and(fn () => $repo->updateItemConsumerStateLocked($uuid, DirectBatchItemConsumerState::Woken))
        ->toThrow(LogicException::class, 'must run inside the caller ledger transaction');
});

test('DirectBatchRepository валидирует UUID, хэши, лимиты и терминальность', function (): void {
    $repo = new DirectBatchRepository;
    $key = contractCompatKey();
    $uuid = (string) Str::uuid7();

    expect(fn () => $repo->findBatch('not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid DirectBatch UUID')
        ->and(fn () => $repo->itemsForBatch('not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid DirectBatch UUID')
        ->and(fn () => $repo->findItemByPhysicalCall('not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid DirectBatch UUID')
        ->and(fn () => $repo->findActiveItemForWork('not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid DirectBatch UUID')
        ->and(fn () => $repo->isBatchUnresolvedForReconcile('not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid DirectBatch UUID')
        ->and(fn () => $repo->claimProcessorLease($uuid, $uuid, 0))
        ->toThrow(InvalidArgumentException::class, 'lease must be positive')
        ->and(fn () => $repo->sealDueCollecting(0, 1000, 1000, 10))
        ->toThrow(InvalidArgumentException::class, 'thresholds are invalid')
        ->and(fn () => $repo->nextActionableBatchIds(0))
        ->toThrow(InvalidArgumentException::class, 'limit must be positive')
        ->and(fn () => DB::transaction(fn () => $repo->findOrCreateCollectingLocked($key, 0, 10, 10, 1)))
        ->toThrow(InvalidArgumentException::class, 'must be positive')
        ->and(fn () => DB::transaction(fn () => $repo->markSealedLocked($uuid, 'bad-hash', 1)))
        ->toThrow(InvalidArgumentException::class, 'SHA-256 hex')
        ->and(fn () => DB::transaction(fn () => $repo->markTerminalLocked($uuid, DirectBatchState::Polling, 1)))
        ->toThrow(InvalidArgumentException::class, 'is not terminal');
});
