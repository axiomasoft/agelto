<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Process\Outcomes\ProviderOperationPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard;
use App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget;
use App\Services\Procurement\Extraction\Publication\AssembledRepairPlanner;
use App\Services\Procurement\Extraction\Publication\PublicationStageCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Errors\OperationDenied;

test('ключ отдельной работы зависит от покрытия, версии и цели, первичные входы неизменны', function (): void {
    $run = ProcessUuid::derived('assembly');
    $recipe = ContentHash::of('recipe');
    $base = new PublicationCompleted($run, $recipe, 1, ContentHash::of('all fragments'));
    $payload = ['attempt' => 1, 'targets' => [(new SectionRepairTarget('a', '1', ['2'], '100', '90', '10'))->toArray()]];
    $plan = AssembledRepairRepository::proposal($base, 'slice:0', 1, $payload);
    $key = ContentHash::of($plan);
    $updated = new PublicationCompleted($run, $recipe, 1, ContentHash::of('changed fragment'));
    expect($plan)->toBe(AssembledRepairRepository::proposal($base, 'slice:0', 1, $payload))
        ->not->toBe(AssembledRepairRepository::proposal($updated, 'slice:0', 1, $payload))
        ->not->toBe(AssembledRepairRepository::proposal($base, 'slice:1', 1, $payload));
    $codec = new ProcessPayloadCodec;
    $stage = new PublicationStageCodec;
    $review = new PublicationCompleted($run, $recipe, 1, $base->digest, $plan);
    expect($stage->encodeResult($base)->schemaVersion)->toBe(1)
        ->and($stage->decodeResult($stage->encodeResult($review)))->toEqual($review);
    foreach ([
        [new PublicationInput($run, $recipe, 1), new PublicationInput($run, $recipe, 1, $key)],
        [new ExtractionWindowInput($run, 'pages:0', $recipe), new ExtractionWindowInput($run, 'pages:0', $recipe, $key)],
        [new DocumentExtractionInput($run, $recipe, 0, 1, 20, 1, 20, 0), new DocumentExtractionInput($run, $recipe, 0, 1, 20, 1, 20, 0, repairKey: $key)],
    ] as [$primary, $repair]) {
        $encoded = $codec->encodeInput($repair);
        expect($codec->encodeInput($primary)->json)->not->toContain('repair_key')
            ->and($codec->decodeInput($encoded))->toEqual($repair)
            ->and((new WorkIdentity($repair))->key())->not->toEqual((new WorkIdentity($primary))->key())
            ->and((new WorkIdentity($codec->decodeInput($encoded)))->key())->toEqual((new WorkIdentity($repair))->key());
    }
});

test('выбор учитывает все цели и не разрешает неоднозначный фрагмент', function (): void {
    expect(AssembledRepairPlanner::singleOwner([['slice:0'], ['slice:0']], 2))->toBe('slice:0')
        ->and(AssembledRepairPlanner::singleOwner([['slice:0'], ['slice:1']], 2))->toBeNull()
        ->and(AssembledRepairPlanner::singleOwner([['slice:0', 'slice:1']], 1))->toBeNull()
        ->and(AssembledRepairPlanner::singleOwner([[]], 1))->toBeNull()
        ->and(AssembledRepairPlanner::singleOwner([['slice:0']], 2))->toBeNull();
});

test('ремонт меняет только заявленную страницу без изменения остального документа и итогов', function (): void {
    $payload = ['targets' => [['page_range' => '20']]];
    $source = ['rows' => [
        ['source_location' => 'page:19:line:3', 'value' => '1.0000001'],
        ['source_location' => 'page:20:line:3', 'value' => '2.00'],
    ], 'totals' => [['source_location' => 'page:21:line:5', 'value' => '3.00']]];
    $base = CanonicalJson::encode($source);
    $source['rows'][1]['value'] = '2.01';
    expect(AssembledRepairGuard::preservesOutsidePages($base, CanonicalJson::encode($source), $payload))->toBeTrue();
    $source['rows'][0]['value'] = '1.0000002';
    expect(AssembledRepairGuard::preservesOutsidePages($base, CanonicalJson::encode($source), $payload))->toBeFalse();
    $source['rows'][0]['value'] = '1.0000001';
    $source['totals'] = [];
    expect(AssembledRepairGuard::preservesOutsidePages($base, CanonicalJson::encode($source), $payload))->toBeFalse();
});

test('строковое окно не разрешает правки соседних индексов', function (): void {
    $payload = ['targets' => [['anomalous_row_indexes' => [0]]]];
    $json = static fn (int $a, int $b): string => CanonicalJson::encode([
        'rows' => [['row' => ['row_index' => 0, 'value' => $a]], ['row' => ['row_index' => 1, 'value' => $b]]],
        'totals' => [],
    ]);
    expect(AssembledRepairGuard::preservesOutsidePages($json(1, 2), $json(3, 2), $payload, byRow: true))->toBeTrue()
        ->and(AssembledRepairGuard::preservesOutsidePages($json(1, 2), $json(3, 4), $payload, byRow: true))->toBeFalse();
});

test('изменение лимита допускает первичный результат, неизвестный исход требует сверки', function (): void {
    $codec = new ExtractionStageCodec;
    $key = ContentHash::of('repair');
    $denied = new RepairDeclined($key, 'budget_cap_exceeded');
    expect($codec->decodeResult($codec->encodeResult($denied)))->toEqual($denied)
        ->and(fn () => new RepairDeclined($key, 'provider_result_unknown'))->toThrow(InvalidArgumentException::class);
});

test('отказ до отправки сохраняет первичный результат после контрольной точки лишь без ожидающего восстановления', function (): void {
    $key = ContentHash::of('repair');
    $failure = new OperationDenied('budget_cap_exceeded');
    $expected = new RepairDeclined($key, $failure->getMessage());
    $pending = new ProviderRecoveryPlan(ProviderRecoveryMode::BlockedUnknown, ProcessUuid::derived('logical'),
        ProcessUuid::derived('physical'), ProviderOperationPurpose::Generation, null, ContentHash::of('input'), ContentHash::of('recipe'), 1);
    $retryable = new ProviderRecoveryPlan(ProviderRecoveryMode::KnownRetryEligible, ProcessUuid::derived('logical'),
        ProcessUuid::derived('physical'), ProviderOperationPurpose::Generation, null, ContentHash::of('input'), ContentHash::of('recipe'), 1);
    expect(AssembledRepairGuard::declineBeforeSend($key, null, $failure))->toEqual($expected)
        ->and(AssembledRepairGuard::declineBeforeSend(null, null, $failure))->toBeNull();
    foreach ([new ExtractionProgress(repairAttempts: 1), new AttachedDocumentUpload(ProcessUuid::derived('file'), ContentHash::of('source'), reaskCount: 1)] as $progress) {
        $clear = new WorkCheckpointEnvelope($progress, new NoProviderRecovery);
        $recovery = new WorkCheckpointEnvelope($progress, $pending);
        $notSent = new WorkCheckpointEnvelope($progress, $retryable);
        expect(AssembledRepairGuard::declineBeforeSend($key, $clear, $failure))->toEqual($expected)
            ->and(AssembledRepairGuard::declineBeforeSend($key, $notSent, $failure))->toEqual($expected)
            ->and(AssembledRepairGuard::declineBeforeSend($key, $recovery, $failure))->toBeNull()
            ->and(AssembledRepairGuard::declineBeforeSend($key, $clear, new OperationDenied('provider_result_unknown')))->toBeNull()
            ->and(AssembledRepairGuard::declineBeforeSend($key, $clear, new RuntimeException($failure->getMessage())))->toBeNull();
    }
});

test('AttachedDocumentUpload отклоняет неполные поля среза без sliceIndex', function (): void {
    expect(fn () => new AttachedDocumentUpload(ProcessUuid::derived('file'), ContentHash::of('source'), sliceBytes: 128))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttachedDocumentUpload(ProcessUuid::derived('file'), ContentHash::of('source'), sliceIndex: 1))
        ->toThrow(InvalidArgumentException::class);
});

test('кодек сохраняет накопленный бюджет до первого ремонта и читает старые контрольные точки', function (): void {
    $codec = new ExtractionStageCodec;
    $file = ProcessUuid::derived('file');
    $hash = ContentHash::of('source');
    $payload = ['attempt' => 1, 'targets' => [['page_range' => '2']]];
    foreach ([
        [new ExtractionProgress, 1],
        [new AttachedDocumentUpload($file, $hash), 2],
        [new AttachedDocumentUpload($file, $hash, 1, 21, 22, 19, 22, 2, 128, $hash, 2), 2],
        [new AttachedDocumentUpload($file, $hash, primaryCostUsd: '1.00000001'), 3],
        [new AttachedDocumentUpload($file, $hash, reaskCount: 1, pendingCanonicalJson: '{}', pendingRepairPayload: []), 3],
        [new AttachedDocumentUpload($file, $hash, 1, 21, 22, 19, 22, 2, 128, $hash, 2, 1, '1.00000001', '0.00000001', 'previous', '{}', $payload), 3],
        [new ExtractionProgress(primaryCostUsd: '1.00000001'), 4],
        [new ExtractionProgress(cumulativeRepairCostUsd: '0.00000001'), 4],
        [new ExtractionProgress(
            checkpoint: new ExtractionCheckpoint([new RowRange(1, 2)], [new ChunkReference(ProcessUuid::derived('first'), $hash)], 1),
            repairAttempts: 1, repairPayload: [], pendingFallbackChunkJson: '{}',
        ), 4],
        [new ExtractionProgress(repairAttempts: 1, repairPayload: $payload, pendingFallbackChunkJson: '{}'), 4],
    ] as [$progress, $version]) {
        $encoded = $codec->encodeCheckpoint($progress);
        expect($encoded->schemaVersion)->toBe($version)
            ->and($codec->decodeCheckpoint($encoded))->toEqual($progress);
        $invalid = new VersionedPayload($encoded->json, match ($version) {
            1 => 4, 2 => 3, 3 => 2, 4 => 1,
        });
        expect(fn () => $codec->decodeCheckpoint($invalid))->toThrow(InvalidArgumentException::class);
        if ($version === 3 || $version === 4) {
            $stored = CanonicalJson::decodeObject($encoded->json);
            $field = $version === 3 ? 'pending_repair_payload' : 'repair_payload';
            $stored->{$field} = [['unexpected']];
            $corrupt = new VersionedPayload(CanonicalJson::encode($stored), $version);
            expect(fn () => $codec->decodeCheckpoint($corrupt))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload('[]', $version)))->toThrow(InvalidArgumentException::class);
        }
    }
});

test('бюджет сверяет квитанцию с журналом без двойного учёта и не принимает чужой ремонт за локальный', function (): void {
    $initial = new ExtractionProgress(primaryCostUsd: '0.70000000');
    $local = new RepairBudget($initial, '0.30000001', null, '0.00000000', 0);
    $settled = new RepairBudget($initial, '0.30000001', '1.10000000', '0.02000000', 1);
    $later = new RepairBudget(new ExtractionProgress(repairAttempts: 1, primaryCostUsd: '0.70000000'),
        '0.30000001', null, '0.02000000', 1);
    expect($local->primaryCostUsd)->toBe('1.00000001')
        ->and($settled->primaryCostUsd)->toBe('1.10000000')
        ->and($settled->attempts)->toBe(1)
        ->and($later->primaryCostUsd)->toBe('1.00000001')
        ->and($later->cumulativeCostUsd)->toBe('0.02000000');

    foreach ([
        new ExtractionProgress(repairAttempts: 1, primaryCostUsd: '1.00000000', cumulativeRepairCostUsd: '0.01000000', repairPayload: ['attempt' => 1]),
        new AttachedDocumentUpload(ProcessUuid::derived('file'), ContentHash::of('source'), reaskCount: 1, primaryCostUsd: '1.00000000', cumulativeReaskCostUsd: '0.01000000'),
    ] as $progress) {
        $budget = new RepairBudget($progress, '0.04000000', null, '0.03000000', 0);
        expect($budget->attempts)->toBe(1)
            ->and($budget->primaryCostUsd)->toBe('1.00000000')
            ->and($budget->cumulativeCostUsd)->toBe('0.05000000')
            ->and((new RepairBudget($progress, '0.04000000', null, '0.06000000', 1))->cumulativeCostUsd)->toBe('0.06000000');
    }
    expect((new RepairBudget(new ExtractionProgress, null, null, '0.00000000', 0))->primaryCostUsd)->toBeNull();
});
