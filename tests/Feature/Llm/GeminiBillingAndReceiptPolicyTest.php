<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\LlmSpendReporter;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\LlmCallReadRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Factories\Llm\ProviderFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProviderSendFixtures;
use Tests\Support\ProcessCore\StructuredChainFixtures;

pest()->group('provider-financial-ledger');

beforeEach(function (): void {
    $this->period = FinancialFixtures::reset();
    app(ReceiptPolicies::class)->register(provider: 'fixture-provider', policy: new GeminiAssetReceiptPolicy);
});

test('Gemini списывает использованные токены по сохранённому тарифу и освобождает остаток резерва', function (bool $sharedOutputRate, string $cost, int $micros): void {
    $base = FinancialFixtures::genericPlan('gemini-actual');
    $pricing = new PricingSnapshot(currency: 'USD', version: 'fixture-actual/1', purpose: OperationPurpose::Generate, inputMaxTokens: 1000,
        outputMaxTokens: 4096, thinkingMaxTokens: 1000, thinkingIncludedInOutput: $sharedOutputRate, inputPerMillion: 1_000_001,
        outputPerMillion: 2_000_000, thinkingPerMillion: 3_000_000, fixedCharge: 1000, cacheCreateCharge: 0,
        storageTokenHoursMax: 0, storagePerTokenHour: 0, boundEvidence: 'fixture maxima', validUntil: $base->pricing->validUntil);
    $plan = new ProviderOperationPlan(identity: $base->identity, context: $base->context, pricing: $pricing, consumerCorrelationId: $base->consumerCorrelationId);
    $requests = app(RequestRepository::class);
    $operation = DB::transaction(fn () => $requests->authorize(plan: $plan, attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period));
    expect(FinancialFixtures::claim($operation))->toBeTrue();

    $body = json_encode(['candidates' => [['finishReason' => 'STOP']], 'usageMetadata' => [
        'promptTokenCount' => 100, 'cachedContentTokenCount' => 20, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 10,
    ]], JSON_THROW_ON_ERROR);
    app(RequestLedger::class)->capture(call: $requests->get($operation->physicalCallId), status: 200, body: $body);

    $reader = app(LlmCallReadRepository::class);
    $call = $reader->query()->sole();
    $usage = $reader->usageByAxes(from: CarbonImmutable::now()->subDay(), to: CarbonImmutable::now()->addDay(), axes: []);
    expect($call->cost_actual)->toBe($cost)
        ->and($call->getAttribute('thinking_tokens'))->toBe(10)
        ->and($usage[0]['thinking_tokens'])->toBe(10)
        ->and($usage[0]['cached_tokens'])->toBe(20)
        ->and($usage[0]['cost_micros'])->toBe($micros)
        ->and(DB::table('llm_budget_reservations')->soleValue('settled_amount'))->toBe($cost)
        ->and(DB::table('llm_budget_periods')->soleValue('spent'))->toBe($cost)
        ->and(DB::table('llm_budget_periods')->soleValue('reserved'))->toBe('0.00000000');
})->with([
    'отдельный тариф размышлений' => [false, '0.00117100', 1171],
    'размышления по тарифу вывода' => [true, '0.00116100', 1161],
]);

test('доказанный бесплатный ответ освобождает резерв и допускает следующий вызов', function (OperationPurpose $purpose, int $status, string $body, ReceiptOutcome $outcome): void {
    $requests = app(RequestRepository::class);
    $operation = DB::transaction(fn () => $requests->authorize(plan: FinancialFixtures::genericPlan(seed: 'gemini-error', purpose: $purpose),
        attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period));
    expect(FinancialFixtures::claim($operation))->toBeTrue();
    $receipt = app(RequestLedger::class)->capture(call: $requests->get($operation->physicalCallId), status: $status, body: $body);
    $next = DB::transaction(fn () => $requests->authorize(plan: FinancialFixtures::genericPlan('gemini-after-error'),
        attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period));

    expect($receipt->assessment->outcome)->toBe($outcome)
        ->and($requests->get($operation->physicalCallId)->requestState)->toBe('failed_known')
        ->and($requests->get($operation->physicalCallId)->recordedAssessment?->cost)->toBe('0.00000000')
        ->and(DB::table('llm_budget_reservations')->where('id', $operation->reservationId)->soleValue('settled_amount'))->toBe('0.00000000')
        ->and(FinancialFixtures::claim($next))->toBeTrue();
})->with([
    '404 при поиске ресурса' => [OperationPurpose::Lookup, 404, '{}', ReceiptOutcome::NonbillableRetry],
    '404 для отсутствующего cachedContent' => [OperationPurpose::Generate, 404, '{"error":{"code":404,"message":"CachedContent not found"}}', ReceiptOutcome::NonbillableCacheMiss],
    '429 при ограничении частоты' => [OperationPurpose::Generate, 429, '{"error":{"code":429,"status":"RESOURCE_EXHAUSTED"}}', ReceiptOutcome::NonbillableRetry],
    '503 при недоступности' => [OperationPurpose::Generate, 503, '{"error":{"code":503,"status":"UNAVAILABLE"}}', ReceiptOutcome::NonbillableRetry],
    '400 при постоянной ошибке запроса освобождает резерв без повтора' => [OperationPurpose::Generate, 400, '{"error":{"code":400,"status":"INVALID_ARGUMENT"}}', ReceiptOutcome::BilledError],
    '401 при ошибке авторизации освобождает резерв без повтора' => [OperationPurpose::Generate, 401, '{"error":{"code":401,"status":"UNAUTHENTICATED"}}', ReceiptOutcome::BilledError],
]);

test('отказ Gemini сохраняет подтверждённый расход и не превращает неполную квитанцию в бесплатный повтор', function (): void {
    $requests = app(RequestRepository::class);
    $operation = DB::transaction(fn () => $requests->authorize(plan: FinancialFixtures::genericPlan('gemini-refusal'),
        attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period));
    expect(FinancialFixtures::claim($operation))->toBeTrue();

    $receipt = app(RequestLedger::class)->capture(call: $requests->get($operation->physicalCallId), status: 200,
        body: '{"promptFeedback":{"blockReason":"SAFETY"},"usageMetadata":{"promptTokenCount":100}}');
    $policy = new GeminiAssetReceiptPolicy;
    $missingOutput = $policy->assess(purpose: OperationPurpose::Generate, httpStatus: 200, body: '{"candidates":[],"usageMetadata":{"promptTokenCount":100}}');
    $generic404 = $policy->assess(purpose: OperationPurpose::Generate, httpStatus: 404, body: '{"error":{"code":404,"message":"Model not found"}}');
    $billedError = $policy->assess(purpose: OperationPurpose::Generate, httpStatus: 400,
        body: '{"error":{"code":400},"usageMetadata":{"promptTokenCount":100,"candidatesTokenCount":10}}');
    expect($receipt->assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($receipt->assessment->usage?->output)->toBe(0)
        ->and($requests->get($operation->physicalCallId)->recordedAssessment?->cost)->toBe('0.00110000')
        ->and($missingOutput->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($generic404->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($generic404->cost)->toBe('0.00000000')
        ->and($billedError->outcome)->toBe(ReceiptOutcome::BilledError);
});

test('квитанция с перерасходом сохраняется один раз и сокращает доступный бюджет периода', function (bool $conservative): void {
    DB::table('llm_budget_periods')->where('id', $this->period)->update(['cap' => '0.01500000']);
    $requests = app(RequestRepository::class);
    $operation = DB::transaction(fn () => $requests->authorize(plan: FinancialFixtures::genericPlan('gemini-overdraft'),
        attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period));
    expect(FinancialFixtures::claim($operation))->toBeTrue();
    $call = $requests->get($operation->physicalCallId);
    expect(fn () => DB::transaction(fn () => app(FinancialReservationRepository::class)->settleLocked(call: $call, amount: '0.00903000')))
        ->toThrow(OperationDenied::class, 'usage_exceeds_reserved_bound');
    if ($conservative) {
        DB::transaction(fn () => $requests->interruptLocked($call));
        $requests->abandon(expected: $call, actor: 'fixture', reason: 'учесть резерв до поздней квитанции', conservativelySettle: true);
    }

    $receipt = app(RequestLedger::class)->capture(call: $call, status: 200,
        body: '{"candidates":[],"usageMetadata":{"promptTokenCount":8000,"candidatesTokenCount":20,"thoughtsTokenCount":10}}');
    DB::transaction(fn () => $requests->acceptReceiptLocked($receipt));
    $recorded = $requests->get($operation->physicalCallId);
    $details = DB::table('llm_financial_actions')->where('action', 'receipt_reconciliation')->soleValue('details');
    expect($recorded->requestState)->toBe($conservative ? 'abandoned_unknown' : 'completed')
        ->and($recorded->receiptHash)->toBe($receipt->hash)
        ->and(app(ReceiptStore::class)->inspect($recorded)?->assessment->cost)->toBe('0.00903000')
        ->and(json_decode($details, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'receipt_sha256' => $receipt->hash, 'actual_amount' => '0.00903000', 'overdraft_amount' => '0.00193400',
        ])
        ->and(DB::table('llm_budget_periods')->soleValue('reserved'))->toBe('0.00000000')
        ->and(fn () => DB::transaction(fn () => $requests->authorize(plan: FinancialFixtures::genericPlan('gemini-after-overdraft'),
            attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period)))
        ->toThrow(OperationDenied::class, 'provider_budget');
})->with(['активный резерв' => false, 'консервативно закрытый резерв' => true]);

test('отложенный вызов сохраняет обязательство до консервативного списания и уточняется поздней квитанцией', function (): void {
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $authorize = fn (string $seed) => DB::transaction(fn () => $requests->authorize(plan: FinancialFixtures::genericPlan($seed),
        attempt: LedgerFixtures::uuid()->value, generation: 1, periodId: $this->period));
    $report = fn () => app(LlmSpendReporter::class)->report(from: CarbonImmutable::now()->subDay(), to: CarbonImmutable::now()->addDay());

    $operation = $authorize('gemini-abandoned');
    expect(FinancialFixtures::claim($operation))->toBeTrue();
    $call = $requests->get($operation->physicalCallId);
    DB::transaction(fn () => $requests->interruptLocked($call));
    $requests->abandon(expected: $call, actor: 'fixture', reason: 'отложить неизвестный вызов');
    $finance->configureAccount(account: 'fixture-account', currency: 'USD', threshold: 2, hardExposure: '0.008', actor: 'fixture', reason: 'проверить открытое обязательство');
    expect($report()->reservedMicros)->toBe(7096)
        ->and($report()->unknownCalls)->toBe(1)
        ->and(fn () => $authorize('gemini-abandoned-still-open'))->toThrow(OperationDenied::class, 'account_exposure_hold');

    $requests->abandon(expected: $call, actor: 'fixture', reason: 'списать резерв', conservativelySettle: true);
    $finance->configureAccount(account: 'fixture-account', currency: 'USD', threshold: 1, hardExposure: '0.008', actor: 'fixture', reason: 'проверить закрытое обязательство');
    expect($requests->get($operation->physicalCallId)->requestState)->toBe('abandoned_unknown')
        ->and($report()->totalCostMicros)->toBe(7096)
        ->and($report()->reservedMicros)->toBe(0)
        ->and($report()->unknownCalls)->toBe(1)
        ->and(FinancialFixtures::claim($authorize('gemini-abandoned-now-closed')))->toBeTrue();

    app(RequestLedger::class)->capture(call: $call, status: 200,
        body: '{"candidates":[],"usageMetadata":{"promptTokenCount":100,"candidatesTokenCount":20}}');
    expect($requests->get($operation->physicalCallId)->requestState)->toBe('abandoned_unknown')
        ->and($report()->totalCostMicros)->toBe(1120)
        ->and(DB::table('llm_budget_periods')->soleValue('spent'))->toBe('0.00112000');
});

test('повторная авторизация возвращает только ещё не захваченный вызов', function (): void {
    $requests = app(RequestRepository::class);
    $plan = FinancialFixtures::genericPlan('gemini-duplicate-authorization');
    $attempt = LedgerFixtures::uuid()->value;
    $authorize = fn () => DB::transaction(fn () => $requests->authorize(plan: $plan, attempt: $attempt, generation: 1, periodId: $this->period));
    $operation = $authorize();
    expect($authorize())->toEqual($operation)
        ->and(FinancialFixtures::claim($operation))->toBeTrue()
        ->and($authorize)->toThrow(OperationDenied::class, 'already_claimed')
        ->and(DB::table('llm_budget_reservations')->count())->toBe(1);
});

test('RequestRepository и ReceiptStore сохраняют Retry-After на 429 при захвате и recovery и проверяют модель при settlement', function (): void {
    ProviderFactory::new()->create(['code' => 'gemini', 'is_active' => true]);
    ProviderFactory::new()->create(['code' => 'openai', 'is_active' => true]);
    app(ReceiptPolicies::class)->register('gemini', new GeminiAssetReceiptPolicy);
    app(ReceiptPolicies::class)->register('openai', new OpenAiReceiptPolicy);

    $requests = app(RequestRepository::class);
    $ledger = app(RequestLedger::class);
    $store = app(ReceiptStore::class);

    // 1. Transient 429 preserves Retry-After across normal capture AND receipt recovery
    $oaiContext = new PinnedLlmContext('openai', 'fixture-account', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $oaiPricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 1000, 4096, 1000, true, 1_000_000, 5_000_000, 5_000_000, 0, 0, 0, 0, 'fixture', '2027-12-31T23:59:59Z');
    $ratePlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('1', 64), str_repeat('2', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $oaiContext,
        $oaiPricing,
        'corr-429',
    );
    $rateOp = DB::transaction(fn () => $requests->authorize($ratePlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($rateOp))->toBeTrue();

    $rateBody = '{"error":{"message":"Rate limit reached","type":"tokens","code":"rate_limit_exceeded"}}';
    $captured = $ledger->capture($requests->get($rateOp->physicalCallId), 429, $rateBody, ['Retry-After' => ['45']]);
    $recovered = $store->inspect($requests->get($rateOp->physicalCallId));

    expect($captured->assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($captured->assessment->retryAfterSeconds)->toBe(45)
        ->and($recovered?->assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($recovered?->assessment->retryAfterSeconds)->toBe(45);

    // 2. models/ prefix permitted on Gemini, dated snapshot suffix permitted on OpenAI
    $gemContext = new PinnedLlmContext('gemini', 'fixture-account', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 4096], ['level' => 'medium']);
    $gemPricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 1000, 4096, 1000, false, 1_500_000, 7_500_000, 7_500_000, 0, 0, 0, 0, 'fixture', '2027-12-31T23:59:59Z');

    $prefixedGemPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('7', 64), str_repeat('8', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $gemContext,
        $gemPricing,
        'corr-gem-prefix',
    );
    $prefixedGemOp = DB::transaction(fn () => $requests->authorize($prefixedGemPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($prefixedGemOp))->toBeTrue();
    $prefixedGemBody = json_encode([
        'modelVersion' => 'models/gemini-4-hydrogen',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20],
    ], JSON_THROW_ON_ERROR);
    $prefixedReceipt = $ledger->capture($requests->get($prefixedGemOp->physicalCallId), 200, $prefixedGemBody);
    expect($prefixedReceipt->assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($requests->get($prefixedGemOp->physicalCallId)->requestState)->toBe('completed');

    $datedOaiPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('9', 64), str_repeat('a', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $oaiContext,
        $oaiPricing,
        'corr-oai-dated',
    );
    $datedOaiOp = DB::transaction(fn () => $requests->authorize($datedOaiPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($datedOaiOp))->toBeTrue();
    $datedOaiBody = json_encode([
        'id' => 'resp_1',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'gpt-6.1-terra-2026-11-17',
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{}']]]],
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
    ], JSON_THROW_ON_ERROR);
    $datedReceipt = $ledger->capture($requests->get($datedOaiOp->physicalCallId), 200, $datedOaiBody);
    $datedRow = DB::table('llm_provider_calls')->where('physical_call_id', $datedOaiOp->physicalCallId)->sole();
    expect($datedReceipt->assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($requests->get($datedOaiOp->physicalCallId)->requestState)->toBe('completed')
        ->and($datedRow->usage_schema_version)->toBe(1)
        ->and(count(json_decode((string) $datedRow->usage, true, flags: JSON_THROW_ON_ERROR)))->toBe(6);

    // 2b. Cache-write > 0 serializes 8 v2 fields and stores usage_schema_version = 2
    $v2UsagePlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('b', 64), str_repeat('c', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $oaiContext,
        $oaiPricing,
        'corr-oai-v2-usage',
    );
    $v2UsageOp = DB::transaction(fn () => $requests->authorize($v2UsagePlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($v2UsageOp))->toBeTrue();
    $v2UsageBody = json_encode([
        'id' => 'resp_2',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'gpt-6.1-terra',
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => '{}']]]],
        'usage' => [
            'input_tokens' => 200,
            'input_tokens_details' => ['cached_tokens' => 0, 'cache_write_tokens' => ['ttl_30m_tokens' => 50]],
            'output_tokens' => 20,
        ],
    ], JSON_THROW_ON_ERROR);
    $ledger->capture($requests->get($v2UsageOp->physicalCallId), 200, $v2UsageBody);
    $v2Row = DB::table('llm_provider_calls')->where('physical_call_id', $v2UsageOp->physicalCallId)->sole();
    expect($v2Row->usage_schema_version)->toBe(2)
        ->and(count(json_decode((string) $v2Row->usage, true, flags: JSON_THROW_ON_ERROR)))->toBe(8);

    // 3. Receipt reporting wrong Gemini model throws OperationDenied('reported_model_mismatch') on settlement
    $wrongGemPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('5', 64), str_repeat('6', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $gemContext,
        $gemPricing,
        'corr-gem-wrong',
    );
    $wrongGemOp = DB::transaction(fn () => $requests->authorize($wrongGemPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($wrongGemOp))->toBeTrue();
    $wrongGemBody = json_encode([
        'modelVersion' => 'gemini-4-neon',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $ledger->capture($requests->get($wrongGemOp->physicalCallId), 200, $wrongGemBody))
        ->toThrow(OperationDenied::class, 'reported_model_mismatch');

    // 4. Receipt reporting banned gemini-4-argon is never settled as Success (placed last as unknown increments account unknown count)
    $gemMismatchPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('3', 64), str_repeat('4', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $gemContext,
        $gemPricing,
        'corr-gem-mismatch',
    );
    $gemMismatchOp = DB::transaction(fn () => $requests->authorize($gemMismatchPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($gemMismatchOp))->toBeTrue();

    $argonBody = json_encode([
        'modelVersion' => 'gemini-4-argon',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20],
    ], JSON_THROW_ON_ERROR);
    $argonReceipt = $ledger->capture($requests->get($gemMismatchOp->physicalCallId), 200, $argonBody);
    expect($argonReceipt->assessment->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($requests->get($gemMismatchOp->physicalCallId)->requestState)->toBe('unknown');
});

test('HTTP 400 BilledError с gemini-4-argon отклоняется при settlement, а InputTokenCount закрывается как $0 Success', function (): void {
    ProviderFactory::new()->create(['code' => 'gemini', 'is_active' => true]);
    ProviderFactory::new()->create(['code' => 'openai', 'is_active' => true]);
    app(ReceiptPolicies::class)->register('gemini', new GeminiAssetReceiptPolicy);
    app(ReceiptPolicies::class)->register('openai', new OpenAiReceiptPolicy);

    $requests = app(RequestRepository::class);
    $ledger = app(RequestLedger::class);

    // 1. HTTP 400 BilledError reporting banned gemini-4-argon with usageMetadata MUST reject settlement
    $gemContext = new PinnedLlmContext('gemini', 'fixture-account', 'v1', 'gemini-4-hydrogen', 'catalog/2', ['max_output_tokens' => 4096], ['level' => 'medium']);
    $gemPricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 1000, 4096, 1000, false, 1_500_000, 7_500_000, 7_500_000, 0, 0, 0, 0, 'fixture', '2027-12-31T23:59:59Z');
    $gemPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('c', 64), str_repeat('d', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
        $gemContext,
        $gemPricing,
        'corr-400-argon',
    );
    $gemOp = DB::transaction(fn () => $requests->authorize($gemPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($gemOp))->toBeTrue();

    $argon400Body = json_encode([
        'modelVersion' => 'gemini-4-argon',
        'error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Invalid'],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 0],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $ledger->capture($requests->get($gemOp->physicalCallId), 400, $argon400Body))
        ->toThrow(OperationDenied::class, 'reported_model_mismatch');

    // 2. OperationPurpose::InputTokenCount receipt settles cleanly as Success $0 (never Unknown)
    $oaiContext = new PinnedLlmContext('openai', 'fixture-account', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $oaiPricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::InputTokenCount, 1000, 4096, 1000, true, 1_000_000, 5_000_000, 5_000_000, 0, 0, 0, 0, 'fixture', '2027-12-31T23:59:59Z');
    $countPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('e', 64), str_repeat('f', 64), OperationPurpose::InputTokenCount, 0, LedgerFixtures::uuid()->value),
        $oaiContext,
        $oaiPricing,
        'corr-input-tokens',
    );
    $countOp = DB::transaction(fn () => $requests->authorize($countPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($countOp))->toBeTrue();

    $countBody = json_encode(['object' => 'response.input_tokens', 'input_tokens' => 2_500], JSON_THROW_ON_ERROR);
    $countReceipt = $ledger->capture($requests->get($countOp->physicalCallId), 200, $countBody);
    expect($countReceipt->assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($requests->get($countOp->physicalCallId)->requestState)->toBe('completed')
        ->and(DB::table('llm_provider_calls')->where('physical_call_id', $countOp->physicalCallId)->value('cost_actual'))->toBe('0.00000000');
});

test('AssetRepository delete надёжно хоронит файл: повторный replay квитанции upload не возвращает ACTIVE', function (): void {
    ProviderFactory::new()->create(['code' => 'openai', 'is_active' => true]);
    app(ReceiptPolicies::class)->register('openai', new OpenAiReceiptPolicy);

    $requests = app(RequestRepository::class);
    $ledger = app(RequestLedger::class);
    $assets = app(AssetRepository::class);

    $context = new PinnedLlmContext('openai', 'fixture-account', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $pricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::FileUpload, 0, 4096, 0, true, 0, 0, 0, 0, 0, 0, 0, 'free', '2027-12-31T23:59:59Z');
    $key = new FileAssetKey($context, hash('sha256', '%PDF-1.7 test'), 'application/pdf');

    $uploadPlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('1', 64), $key->hash, OperationPurpose::FileUpload, 0, LedgerFixtures::uuid()->value),
        $context,
        $pricing,
        'corr-file-upload',
    );
    $uploadOp = DB::transaction(fn () => $requests->authorize($uploadPlan, LedgerFixtures::uuid()->value, 1, $this->period));
    $uploadCall = $requests->get($uploadOp->physicalCallId);
    DB::transaction(fn () => $assets->claim($key, $uploadCall));
    expect(FinancialFixtures::claim($uploadOp))->toBeTrue();

    $uploadBody = json_encode([
        'id' => 'file-replay123',
        'object' => 'file',
        'bytes' => 1024,
        'created_at' => time(),
        'expires_at' => time() + 86400,
        'status' => 'processed',
    ], JSON_THROW_ON_ERROR);
    $uploadReceipt = $ledger->capture($requests->get($uploadOp->physicalCallId), 200, $uploadBody);
    $uploadedAsset = (new OpenAiReceiptPolicy)->assetMetadata($key, $uploadReceipt);
    DB::transaction(fn () => $assets->restore($uploadedAsset, $requests->get($uploadOp->physicalCallId)));
    expect($assets->findFile($key)?->usable())->toBeTrue();

    // Delete file durably (clears creation_token and marks state='deleted')
    $deletePricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Delete, 0, 4096, 0, true, 0, 0, 0, 0, 0, 0, 0, 'free', '2027-12-31T23:59:59Z');
    $deletePlan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('2', 64), $key->hash, OperationPurpose::Delete, 0, LedgerFixtures::uuid()->value),
        $context,
        $deletePricing,
        'corr-file-delete',
    );
    $deleteOp = DB::transaction(fn () => $requests->authorize($deletePlan, LedgerFixtures::uuid()->value, 1, $this->period));
    expect(FinancialFixtures::claim($deleteOp))->toBeTrue();
    $deleteBody = json_encode(['id' => 'file-replay123', 'object' => 'file', 'deleted' => true], JSON_THROW_ON_ERROR);
    $deleteReceipt = $ledger->capture($requests->get($deleteOp->physicalCallId), 200, $deleteBody);
    $deletedAsset = (new OpenAiReceiptPolicy)->assetMetadata($key, $deleteReceipt);
    DB::transaction(fn () => $assets->restore($deletedAsset, $requests->get($deleteOp->physicalCallId)));

    expect($assets->findFile($key))->toBeNull()
        ->and(DB::table('llm_file_assets')->soleValue('state'))->toBe('deleted')
        ->and(DB::table('llm_file_assets')->soleValue('creation_token'))->toBeNull();

    // Replay earlier upload receipt before pruning -> MUST fail and NEVER reactivate to ACTIVE
    expect(fn () => DB::transaction(fn () => $assets->restore($uploadedAsset, $requests->get($uploadOp->physicalCallId))))
        ->toThrow(OperationDenied::class)
        ->and($assets->findFile($key))->toBeNull()
        ->and(DB::table('llm_file_assets')->soleValue('state'))->toBe('deleted');
});

test('AnalysisProviderSendGate передаёт фактический api_surface (interactions / responses) в assertContext', function (): void {
    $server = new WireFixture;
    try {
        app()->instance(StageRegistry::class, new StageRegistry);
        $f = new ProviderSendFixtures($server);
        $gate = ProviderSendFixtures::gateFor($f->lease, $f->run, $f->target, $f->route, $f->profile, $server);
        $assertConsumer = new ReflectionMethod($gate, 'assertConsumer');
        $schema = (new ProviderSchemaCompiler)->compile(new CanonicalSchema((new JsonSchemaGenerator)->generate(ScreeningResult::class, canonical: true)));

        foreach ([
            ['gemini', 'https://generativelanguage.googleapis.com/v1/interactions', 'interactions', ['max_output_tokens' => 4096, 'api_surface' => 'interactions']],
            ['openai', 'https://api.openai.com/v1/responses', 'responses', ['max_output_tokens' => 4096]],
        ] as [$provider, $endpoint, $surface, $options]) {
            $ctx = new PinnedLlmContext($provider, 'acc-1', 'v1', $provider === 'gemini' ? 'gemini-4-hydrogen' : 'gpt-6.1-terra', 'catalog/2', $options, []);
            $caps = new ProviderCapabilities($ctx, $surface, 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 1024, 52_428_800, 3600, 'surface test');
            $pricing = new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 1000, 4096, 1000, true, 1000, 5000, 5000, 0, 0, 0, 0, 'test', '2027-12-31T23:59:59Z');
            $plan = new ProviderOperationPlan(
                new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, LedgerFixtures::uuid()->value),
                $ctx,
                $pricing,
                'corr-surface',
                generation: new ProviderGenerationInput(new PromptSnapshot('sys', 1), 'usr', $schema, capabilities: $caps),
            );
            $wire = new ProviderWireRequest($plan, 'POST', $endpoint, parse_url($endpoint, PHP_URL_SCHEME).'://'.parse_url($endpoint, PHP_URL_HOST), '{}', capabilities: $caps);

            // assertConsumer MUST pass capabilities check (only fail later on consumer run/recipe mismatch if any, NEVER capability_configuration_hold!)
            $thrown = null;
            try {
                $assertConsumer->invoke($gate, $f->operation, $wire);
            } catch (OperationDenied $e) {
                $thrown = $e->getMessage();
            }
            expect($thrown)->toBe('consumer_operation_drift');

            // Mismatched capability surface MUST still throw capability_configuration_hold
            $wrongCaps = new ProviderCapabilities($ctx, $surface === 'interactions' ? 'generateContent' : 'interactions', 'catalog/2', '2027-12-31T23:59:59Z', true, false, true, 1024, 52_428_800, 3600, 'wrong');
            $wrongWire = new ProviderWireRequest($plan, 'POST', $endpoint, parse_url($endpoint, PHP_URL_SCHEME).'://'.parse_url($endpoint, PHP_URL_HOST), '{}', capabilities: $wrongCaps);
            expect(fn () => $assertConsumer->invoke($gate, $f->operation, $wrongWire))
                ->toThrow(OperationDenied::class, 'capability_configuration_hold');
        }
    } finally {
        $server->stop();
    }
});

test('AnalysisGeneration и AnalysisSendPolicy сохраняют Retry-After: 120 при 429 в отложенном retry >= 120s', function (): void {
    $server = new WireFixture;
    try {
        app()->instance(StageRegistry::class, new StageRegistry);
        $f = new StructuredChainFixtures($server);
        $server->respond('/v1beta/models/fixture-model:generateContent', json_encode([
            'error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Rate limited'],
        ], JSON_THROW_ON_ERROR), 429, ['Content-Type' => 'application/json', 'Retry-After' => '120'], method: 'POST', replace: true);

        $before = app(ProcessClock::class)->dbNow()->value;
        $range = $f->window->range;
        $task = WindowExtractionTask::for($f->window, $range);
        try {
            app(AnalysisGeneration::class)->receipt(
                $f->window,
                $range,
                0,
                $task,
                app(ExecutionContextFactory::class)->open($f->lease),
            );
            $caught = null;
        } catch (OperationDenied $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(OperationDenied::class)
            ->and($caught?->getMessage())->toBe('provider_send_not_sent')
            ->and($caught?->retryAfterSeconds)->toBe(120);

        $outcome = app(AnalysisSendPolicy::class)->deniedOutcome($caught, new ExtractionProgress);

        expect($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->retryAt->value->getTimestamp() - $before->getTimestamp())->toBeGreaterThanOrEqual(120);
    } finally {
        $server->stop();
    }
});
