<?php

declare(strict_types=1);

use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('provider-financial-ledger', 'analysis-execution');

beforeEach(function (): void {
    $this->period = FinancialFixtures::reset();
    $this->versionId = DocumentVersion::factory()->create()->id;
});

test('бюджет различает отсутствие платежа, оплаченный ноль, фактическое списание и резерв ремонта', function (): void {
    [, , $window, , $operation] = FinancialFixtures::authorized($this->period);
    $version = $window->run->documentVersionId;
    $repo = app(AnalysisRequestRepository::class);
    expect($repo->settledPrimaryCostUsd($version))->toBeNull();

    DB::table('llm_budget_reservations')->where('operation_id', $operation->physicalCallId)
        ->update(['state' => 'settled', 'settled_amount' => '0.001']);
    expect($repo->settledPrimaryCostUsd($version))->toBe('0.00100000');
    $call = DB::table('llm_provider_calls')->where('physical_call_id', $operation->physicalCallId);
    $call->update(['cost_actual' => '0']);
    expect($repo->settledPrimaryCostUsd($version))->toBe('0.00000000');
    $call->update(['cost_actual' => '0.00000001']);
    expect($repo->settledPrimaryCostUsd($version))->toBe('0.00000001')
        ->and($repo->settledPrimaryCostUsd($this->versionId))->toBeNull();

    expect($repo->authorizeAndReserveRepair($version, 'bound', '1', '0.00000002', physicalCallId: $operation->physicalCallId)['allowed'])->toBeTrue();
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $budget = $repo->documentRepairBudget($version);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($budget)->toBe(['attempts' => 1, 'primary_cost_usd' => null, 'cumulative_cost_usd' => '0.00000002'])
        ->and(array_filter($queries, static fn (array $query): bool => str_contains($query['query'], 'prc_document_version_runtime_states')))->toHaveCount(1)
        ->and($repo->settledPrimaryCostUsd($version))->toBeNull()
        ->and($repo->cumulativeRepairCostUsd($version))->toBe($budget['cumulative_cost_usd']);
    $call->update(['cost_actual' => '0.00000003']);
    expect($repo->cumulativeRepairCostUsd($version))->toBe('0.00000003');
});

test('до получения цены ремонта действует верхняя граница, для неизвестного вызова сохраняется резерв', function (): void {
    [, , $window, , $operation] = FinancialFixtures::authorized($this->period);
    $version = $window->run->documentVersionId;
    $repo = app(AnalysisRequestRepository::class);
    $upper = DB::table('llm_budget_reservations')->where('operation_id', $operation->physicalCallId)->soleValue('upper_bound');
    expect($repo->authorizeAndReserveRepair($version, 'bound', '1', '0.00000001', physicalCallId: $operation->physicalCallId)['allowed'])->toBeTrue()
        ->and($repo->cumulativeRepairCostUsd($version))->toBe($upper)
        ->and($repo->authorizeAndReserveRepair($this->versionId, 'absent', '1', '0.1', physicalCallId: 'legacy-id')['allowed'])->toBeTrue()
        ->and($repo->cumulativeRepairCostUsd($this->versionId))->toBe('0.10000000');
});

test('параллельное завершение двух частей допускает один резерв ремонта на версию', function (): void {
    $reserve = fn (string $key): string => 'return app('.AnalysisRequestRepository::class.'::class)->authorizeAndReserveRepair('
        .$this->versionId.', '.var_export($key, true).', "1.00", "0.35");';
    $results = ConcurrentTransactions::concurrently([
        'winner' => 'return \\Tests\\Support\\ProcessCore\\FinalizeFixtures::holdUntilWaiter(function () { '.$reserve('first').' });',
        'waiter' => 'return \\Tests\\Support\\ProcessCore\\FinalizeFixtures::afterHolder(function () { '.$reserve('second').' });',
    ]);

    expect($results['winner']['allowed'])->toBeTrue()
        ->and($results['waiter']['reason'])->toBe('reask_exhausted')
        ->and(app(AnalysisRequestRepository::class)->documentRepairAttempts($this->versionId))->toBe(1)
        ->and(DB::table('prc_document_version_runtime_states')->where('document_version_id', $this->versionId)
            ->where('namespace', 'llm_doc_repair_state')->whereNull('expires_at')->count())->toBe(1);
});

test('повтор того же ключа не увеличивает резерв и не разрешает второе неизвестное списание', function (): void {
    $repo = app(AnalysisRequestRepository::class);
    $call = LedgerFixtures::uuid()->value;
    $reserve = fn (string $id, string $price = '0.30', int $limit = 1): array => $repo->authorizeAndReserveRepair(
        $this->versionId, 'same', '1.00', $price, $limit, $id,
    );
    expect($reserve($call)['allowed'])->toBeTrue()
        ->and($reserve($call)['attempts'])->toBe(1)
        ->and($reserve($call, '0.31')['allowed'])->toBeFalse()
        ->and($repo->authorizeAndReserveRepair($this->versionId, 'same', '1.00', '0.30', budgetFraction: '0.20')['allowed'])->toBeFalse()
        ->and($reserve($call, '0.30', 0)['allowed'])->toBeFalse()
        ->and(fn () => $reserve(LedgerFixtures::uuid()->value))->toThrow(OperationDenied::class, 'reask_exhausted')
        ->and($repo->cumulativeRepairCostUsd($this->versionId))->toBe('0.30000000');
});

test('неизвестная, нулевая или недопустимая цена не резервирует ремонт', function (?string $cost): void {
    $repo = app(AnalysisRequestRepository::class);
    expect($repo->authorizeAndReserveRepair($this->versionId, 'repair', '1.0', $cost)['allowed'])->toBeFalse()
        ->and($repo->documentRepairAttempts($this->versionId))->toBe(0);
})->with([[null], ['0'], ['-1'], ['1e-2'], ['0.35000001'], ['0.350000001']]);
