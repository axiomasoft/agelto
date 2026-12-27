<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\FinalHttpResponseEvidence;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Dto\Procurement\Process\Provider\ReceiptRef;
use App\Enums\Procurement\Ai\CoreLlmPurpose;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ProviderOperationPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Pulse\Cards\LlmSpendCard;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Projection\RecoveryQueryRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\Providers\AgeltoProviderNetworkCatalog;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationReceiptRecovery;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderRecoveryResolver;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubPolling;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Settings\BudgetAndLimitsSettings;
use Carbon\CarbonImmutable;
use ControLlm\Application\Actions\RecordAccountTopUpAction;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BillingExportCsvReader;
use ControLlm\Application\Billing\LlmSpendReporter;
use ControLlm\Application\Billing\OpenAiCostsClient;
use ControLlm\Application\Billing\ProviderBillingSyncService;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Providers\GeminiAssetClient;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Providers\OpenAiChatCompletionsClient;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Cache\CachePrefix;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\BillingExportUnreadable;
use ControLlm\Errors\OperationDenied;
use ControLlm\Errors\UnknownProviderDriver;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\HttpResponseHead;
use Proxyma\Domain\Execution\TransportFailure as PackageTransportFailure;
use Proxyma\Domain\Execution\TransportMetrics;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\NetworkFixtures;
use Tests\Support\ProcessCore\ProviderReportFixtures;
use Tests\Support\ProcessCore\ProviderSendFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

beforeEach(function (): void {
    $this->defaultPeriod = FinancialFixtures::reset();
    app(ReceiptPolicies::class)->register('gemini', new GeminiAssetReceiptPolicy);
    app(ReceiptPolicies::class)->register('fixture-provider', new GeminiAssetReceiptPolicy);
});

function wave3EnsureProvider(string $code = 'gemini', string $driver = 'gemini', string $baseUrl = 'https://generativelanguage.googleapis.com'): Provider
{
    return Provider::query()->firstOrCreate(
        ['code' => $code],
        [
            'driver' => $driver,
            'transport_kind' => $driver === 'agenthub' ? 'agenthub' : 'direct_api',
            'base_url' => $baseUrl,
            'connection_config' => [],
            'is_active' => true,
        ],
    );
}

function wave3Plan(
    string $seed,
    string $account = 'fixture-account',
    string $provider = 'gemini',
    OperationPurpose $purpose = OperationPurpose::Generate,
): ProviderOperationPlan {
    wave3EnsureProvider($provider, $provider === 'agenthub' ? 'agenthub' : 'gemini');

    return new ProviderOperationPlan(
        new RequestIdentity(
            hash('sha256', 'wave3-recipe'),
            hash('sha256', $seed),
            $purpose,
            0,
            '11111111-1111-4111-8111-111111111111',
        ),
        new PinnedLlmContext($provider, $account, 'v1', 'gemini-4-neon', 'policy/1', [], []),
        FinancialFixtures::pricing($purpose),
        'wave3:'.$seed,
    );
}

function wave3DummyCall(string $provider, OperationPurpose $purpose): ProviderCall
{
    $context = new PinnedLlmContext($provider, 'dummy-acc', 'v1', $provider === 'openai' ? 'gpt-6.1-terra' : 'gemini-4-neon', 'policy/1', [], []);
    $auth = new AuthorizedProviderOperation(
        logicalRequestId: (string) Str::uuid7(),
        physicalCallId: (string) Str::uuid7(),
        requestEpoch: 0,
        sendAuthorizationToken: (string) Str::uuid7(),
        ownerAttemptId: (string) Str::uuid7(),
        ownerWorkGeneration: 1,
        reservationId: (string) Str::uuid7(),
    );

    return new ProviderCall(
        authorization: $auth,
        purpose: $purpose,
        recipeHash: hash('sha256', 'dummy-recipe'),
        inputHash: hash('sha256', 'dummy-input'),
        context: $context,
        currency: 'USD',
        periodId: (string) Str::uuid7(),
        upperBound: '0.01000000',
        requestState: 'pending',
        claimed: true,
        receiptId: (string) Str::uuid7(),
        receiptDisk: 'local',
        receiptUploadKey: 'dummy/receipt.json',
        receiptHash: null,
        outcome: null,
        recordedAssessment: null,
    );
}

// =========================================================================
// Pre-send proof (`StructuredCallExecutor` + `interruptLocked`)
// =========================================================================
test('доказанный pre-send failure списывает резерв в 0 и ставит failed_known/not_sent, а post-send оставляет unknown', function (): void {
    $server = new WireFixture;
    try {
        // Case A: DNS/Connect pre-send failure (CURLE_COULDNT_RESOLVE_HOST, wireBytes = 0, head = null) -> provedNotSent = true.
        app()->instance(StageRegistry::class, new StageRegistry);
        $fA = new ProviderSendFixtures($server);
        $dnsFailure = AttemptResult::failed(PackageTransportFailure::Connect, curlErrorCode: CURLE_COULDNT_RESOLVE_HOST);
        app()->bind(PhysicalTransport::class, fn () => new class($dnsFailure) implements PhysicalTransport
        {
            public function __construct(private AttemptResult $result) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                return $this->result;
            }
        });
        $outcomeA = app(StructuredCallExecutor::class)->execute($fA->operation, $fA->wire, $fA->gate());

        $requests = app(RequestRepository::class);
        $callA = $requests->get($fA->operation->physicalCallId);
        $callRowA = DB::table('llm_provider_calls')->where('physical_call_id', $fA->operation->physicalCallId)->sole();
        $resRowA = DB::table('llm_budget_reservations')->where('id', $fA->operation->reservationId)->sole();

        expect($outcomeA->failure)->toBe(ProviderTransportFailure::Connection)
            ->and($outcomeA->isPreSendFailure())->toBeTrue()
            ->and($callA->requestState)->toBe('failed_known')
            ->and($callRowA->outcome)->toBe('not_sent')
            ->and($callRowA->receipt_state)->toBe('pre_send_not_sent')
            ->and($callRowA->usage_status)->toBe('known')
            ->and($resRowA->state)->toBe('settled')
            ->and($resRowA->settled_amount)->toBe('0.00000000');

        // Case B: Timeout (not pre-send!) -> stays unknown + reserved!
        app()->instance(StageRegistry::class, new StageRegistry);
        $fB = new ProviderSendFixtures($server);
        $timeoutFailure = AttemptResult::failed(PackageTransportFailure::Timeout, curlErrorCode: CURLE_OPERATION_TIMEDOUT);
        app()->bind(PhysicalTransport::class, fn () => new class($timeoutFailure) implements PhysicalTransport
        {
            public function __construct(private AttemptResult $result) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                return $this->result;
            }
        });
        $outcomeB = app(StructuredCallExecutor::class)->execute($fB->operation, $fB->wire, $fB->gate());

        expect($outcomeB->failure)->toBe(ProviderTransportFailure::Timeout)
            ->and($outcomeB->isPreSendFailure())->toBeFalse()
            ->and($requests->get($fB->operation->physicalCallId)->requestState)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $fB->operation->reservationId)->soleValue('state'))->toBe('reserved');

        // Case C: ProxyAuth WITH partial HTTP response head -> NOT provedNotSent -> stays unknown + reserved!
        app()->instance(StageRegistry::class, new StageRegistry);
        $fC = new ProviderSendFixtures($server);
        $partialHeadFailure = AttemptResult::failed(
            PackageTransportFailure::ProxyAuth,
            curlErrorCode: 56,
            partialHead: new HttpResponseHead(407, []),
        );
        app()->bind(PhysicalTransport::class, fn () => new class($partialHeadFailure) implements PhysicalTransport
        {
            public function __construct(private AttemptResult $result) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                return $this->result;
            }
        });
        $outcomeC = app(StructuredCallExecutor::class)->execute($fC->operation, $fC->wire, $fC->gate());

        expect($outcomeC->isPreSendFailure())->toBeFalse()
            ->and($requests->get($fC->operation->physicalCallId)->requestState)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $fC->operation->reservationId)->soleValue('state'))->toBe('reserved');
    } finally {
        $server->stop();
    }
});

// =========================================================================
// Stateless `AnalysisProviderRecoveryResolver` + `CancelWork`
// =========================================================================
test('AnalysisProviderRecoveryResolver не имеет mutable $verified и CancelWork финализирует существующий receipt без interruptLocked', function (): void {
    $reflection = new ReflectionClass(AnalysisProviderRecoveryResolver::class);
    expect($reflection->isReadOnly())->toBeTrue()
        ->and($reflection->hasProperty('verified'))->toBeFalse();

    [$work, , , , $operation] = FinancialFixtures::authorized($this->defaultPeriod);
    $requests = app(RequestRepository::class);
    expect(FinancialFixtures::claim($operation))->toBeTrue();

    // Put durable receipt in ReceiptStore WITHOUT calling acceptReceiptLocked (simulates crash right after receipt write).
    $call = $requests->get($operation->physicalCallId);
    $verified = app(ReceiptStore::class)->put(
        call: $call,
        status: 200,
        body: '{"candidates":[{"content":{"parts":[{"text":"{}"}]},"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":100,"candidatesTokenCount":20}}',
    );
    expect($requests->get($operation->physicalCallId)->receiptHash)->toBeNull();

    // CancelWork executes out-of-transaction inspect(), then settles verified receipt inside transaction without interruptLocked.
    $resolver = app(AnalysisProviderRecoveryResolver::class);
    app(CancelWork::class)->execute($work, 'Wave-3 #2 cancel test', ExecutionFixtures::work($work)->transition_seq);

    $settledCall = $requests->get($operation->physicalCallId);
    $reservation = DB::table('llm_budget_reservations')->where('id', $operation->reservationId)->sole();
    expect($settledCall->receiptHash)->toBe($verified->hash)
        ->and($settledCall->requestState)->toBe('completed')
        ->and($reservation->state)->toBe('settled');

    // Reusing the same resolver instance on a second unrelated work NEVER leaks the previous VerifiedReceipt.
    $otherWork = ExecutionFixtures::listingWork();
    expect($resolver->inspect($otherWork, null))->toBeNull();

    [$workB, , , , $opB] = FinancialFixtures::authorized($this->defaultPeriod);
    expect(FinancialFixtures::claim($opB))->toBeTrue();
    $planB = $resolver->inspect($workB, null);
    expect($planB)->not->toBeNull()
        ->and($planB->mode)->toBe(ProviderRecoveryMode::BlockedUnknown)
        ->and($planB->verifiedReceipt)->toBeNull();
});

// =========================================================================
// Unblock `replay()` on Unknown receipts + protect `abandoned_unknown`
// =========================================================================
test('replay() разблокирован для Unknown-чеков, запрещён для Success, а abandoned_unknown защищён от отката', function (): void {
    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $ledger = app(RequestLedger::class);
    $finance->configureAccount('w3-replay-acc', 'USD', 1, null, 'test', 'wave3 #3/#4');
    $period = $finance->openPeriod('w3-replay-acc', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '5.00');

    // #3: HTTP 502 produces ReceiptOutcome::Unknown AND stores receiptHash.
    $plan = wave3Plan('w3-replay-502', account: 'w3-replay-acc');
    $op = DB::transaction(fn () => $requests->authorize($plan, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($op))->toBeTrue();
    $call = $requests->get($op->physicalCallId);

    $unknownReceipt = $ledger->capture(call: $call, status: 502, body: '<html>502 Bad Gateway</html>');
    $after502 = $requests->get($op->physicalCallId);
    expect($unknownReceipt->assessment->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($after502->requestState)->toBe('unknown')
        ->and($after502->receiptHash)->toBe($unknownReceipt->hash);

    // Replay MUST succeed on Unknown receipt (unblocks deadlock!) and return a new RequestIdentity.
    $replayIdentity = $ledger->replay(
        original: $after502,
        commandId: (string) Str::uuid7(),
        actor: 'operator',
        reason: 'Wave-3 #3 replay after HTTP 502 Unknown receipt',
    );
    expect($replayIdentity->logicalKey)->not->toBe($plan->identity->logicalKey)
        ->and($requests->approvedReplay($replayIdentity))->toBeTrue();

    // Completed (Success) call MUST still deny replay()!
    $planOk = wave3Plan('w3-replay-success', account: 'w3-replay-acc');
    $opOk = DB::transaction(fn () => $requests->authorize($planOk, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($opOk))->toBeTrue();
    $ledger->capture(
        call: $requests->get($opOk->physicalCallId),
        status: 200,
        body: '{"candidates":[{"content":{"parts":[{"text":"{}"}]},"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":100,"candidatesTokenCount":20}}',
    );
    expect(fn () => $ledger->replay($requests->get($opOk->physicalCallId), (string) Str::uuid7(), 'operator', 'must deny'))
        ->toThrow(OperationDenied::class, 'replay_requires_missing_receipt');

    // #4: After abandon() -> abandoned_unknown, late acceptReceiptLocked() settles reservation/call WITHOUT rolling back request state!
    $planAbandoned = wave3Plan('w3-abandoned-late', account: 'w3-replay-acc');
    $opAbandoned = DB::transaction(fn () => $requests->authorize($planAbandoned, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($opAbandoned))->toBeTrue();
    DB::transaction(fn () => $requests->interruptLocked($requests->get($opAbandoned->physicalCallId)));
    $requests->abandon(expected: $requests->get($opAbandoned->physicalCallId), actor: 'test', reason: 'operator abandon');
    expect($requests->get($opAbandoned->physicalCallId)->requestState)->toBe('abandoned_unknown');

    // Also verify replay() works when requestState === 'abandoned_unknown' and receipt is missing.
    $abandonedReplay = $ledger->replay($requests->get($opAbandoned->physicalCallId), (string) Str::uuid7(), 'operator', 'replay abandoned');
    expect($requests->approvedReplay($abandonedReplay))->toBeTrue();

    // Late HTTP 200 receipt arrives after abandon(): settles reservation & call while keeping requestState === 'abandoned_unknown'!
    $late = $ledger->capture(
        call: $requests->get($opAbandoned->physicalCallId),
        status: 200,
        body: '{"candidates":[{"content":{"parts":[{"text":"{}"}]},"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":50,"candidatesTokenCount":10}}',
    );
    $finalAbandoned = $requests->get($opAbandoned->physicalCallId);
    expect($late->assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($finalAbandoned->requestState)->toBe('abandoned_unknown')
        ->and($finalAbandoned->receiptHash)->toBe($late->hash)
        ->and(DB::table('llm_budget_reservations')->where('id', $opAbandoned->reservationId)->soleValue('state'))->toBe('settled');
});

// =========================================================================
// Scoped `unknown_exposure_cap_usd`
// =========================================================================
test('unknown_exposure_cap_usd скоупирован по (account_id, currency) и не блокирует при сумме ниже порога', function (): void {
    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('w3-scope-a', 'USD', 1, null, 'test', 'wave3 #5');
    $finance->configureAccount('w3-scope-b', 'USD', 1, null, 'test', 'wave3 #5');
    $periodA = $finance->openPeriod('w3-scope-a', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');
    $periodB = $finance->openPeriod('w3-scope-b', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

    // Ensure default cap ($5.00) at start of test.
    $settings = app(BudgetAndLimitsSettings::class);
    $settings->unknown_exposure_cap_usd = '5.00';
    $settings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    // Put one unknown call (~$0.00709600) on account A under default $5.00 cap.
    $op1 = DB::transaction(fn () => $requests->authorize(wave3Plan('w3-scope-1', account: 'w3-scope-a'), LedgerFixtures::uuid()->value, 1, $periodA));
    expect(FinancialFixtures::claim($op1))->toBeTrue();
    DB::transaction(fn () => $requests->interruptLocked($requests->get($op1->physicalCallId)));

    // Under default $5.00 cap, account A is NOT blocked!
    $op2 = DB::transaction(fn () => $requests->authorize(wave3Plan('w3-scope-2', account: 'w3-scope-a'), LedgerFixtures::uuid()->value, 1, $periodA));
    expect($op2->physicalCallId)->not->toBe('');

    // Lower unknown_exposure_cap_usd to $0.0050 via BudgetAndLimitsSettings (BCMath comparison):
    // Account A ($0.00709600 >= $0.0050) IS blocked with account_unknown_hold,
    // while Account B ($0.0000 < $0.0050) remains completely unblocked!
    $settings = app(BudgetAndLimitsSettings::class);
    $settings->unknown_exposure_cap_usd = '0.0050';
    $settings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    try {
        expect(fn () => DB::transaction(fn () => $requests->authorize(
            wave3Plan('w3-scope-blocked', account: 'w3-scope-a'),
            LedgerFixtures::uuid()->value,
            1,
            $periodA,
        )))->toThrow(OperationDenied::class, 'account_unknown_hold');

        $opB = DB::transaction(fn () => $requests->authorize(
            wave3Plan('w3-scope-b-ok', account: 'w3-scope-b'),
            LedgerFixtures::uuid()->value,
            1,
            $periodB,
        ));
        expect($opB->physicalCallId)->not->toBe('');
    } finally {
        $settings = app(BudgetAndLimitsSettings::class);
        $settings->unknown_exposure_cap_usd = '5.00';
        $settings->save();
        app()->forgetInstance(BudgetAndLimitsSettings::class);
    }
});

// =========================================================================
// OpenAiReceiptPolicy, GeminiAssetReceiptPolicy, AgentHubReceiptPolicy
// =========================================================================
test('OpenAiReceiptPolicy, GeminiAssetReceiptPolicy и AgentHubReceiptPolicy закрывают все пограничные кейсы', function (): void {
    // 1. OpenAiReceiptPolicy
    $openai = new OpenAiReceiptPolicy;
    expect($openai->assess(OperationPurpose::Generate, 502, 'Bad Gateway')->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($openai->assess(OperationPurpose::Generate, 504, 'Gateway Timeout')->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($openai->assess(OperationPurpose::Generate, 402, '{"error":{"message":"No credit"}}')->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($openai->assess(OperationPurpose::Generate, 429, '{"error":{"code":"credit_balance_exhausted"}}')->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($openai->assess(OperationPurpose::Generate, 429, '{"error":{"code":"project_spend_limit_exceeded"}}')->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($openai->assess(OperationPurpose::Generate, 429, '{"error":{"code":"rate_limit_exceeded"}}')->outcome)->toBe(ReceiptOutcome::NonbillableRetry);

    // Responses API envelope with explicit "error": null + cache_write_tokens + reasoning_tokens.
    $responsesBody = json_encode([
        'id' => 'resp_123',
        'status' => 'completed',
        'error' => null,
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}']]]],
        'usage' => [
            'input_tokens' => 1000,
            'input_tokens_details' => [
                'cached_tokens' => 200,
                'cache_write_tokens' => [
                    'ttl_30m_tokens' => 300,
                    'ttl_12h_tokens' => 100,
                ],
            ],
            'output_tokens' => 450,
            'output_tokens_details' => [
                'reasoning_tokens' => 150,
            ],
        ],
    ], JSON_THROW_ON_ERROR);
    $respAssessment = $openai->assess(OperationPurpose::Generate, 200, $responsesBody);
    expect($respAssessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($respAssessment->usage?->uncachedInput)->toBe(400)
        ->and($respAssessment->usage?->cachedInput)->toBe(200)
        ->and($respAssessment->usage?->cacheWrite30m)->toBe(300)
        ->and($respAssessment->usage?->cacheWrite12h)->toBe(100)
        ->and($respAssessment->usage?->output)->toBe(300)
        ->and($respAssessment->usage?->thinking)->toBe(150);

    // OpenAI /v1/files/ upload assessment & assetMetadata.
    $openaiFileBody = '{"object":"file","id":"file-abc123","bytes":4096,"status":"processed","purpose":"user_data"}';
    $openaiFile = $openai->assess(OperationPurpose::FileUpload, 200, $openaiFileBody);
    $openaiContext = new PinnedLlmContext('openai', 'acc', 'v1', 'gpt-6.1-terra', 'policy/1', [], []);
    $openaiFileKey = new FileAssetKey($openaiContext, hash('sha256', 'pdf'), 'application/pdf');
    $openaiVerified = new VerifiedReceipt(
        call: wave3DummyCall('openai', OperationPurpose::FileUpload),
        hash: hash('sha256', $openaiFileBody),
        status: 200,
        body: $openaiFileBody,
        assessment: $openaiFile,
    );
    $openaiAsset = $openai->assetMetadata($openaiFileKey, $openaiVerified);
    expect($openaiFile->outcome)->toBe(ReceiptOutcome::Success)
        ->and($openaiAsset->uri)->toBe('openai://files/file-abc123')
        ->and($openaiAsset->state)->toBe('ACTIVE');

    // 2. GeminiAssetReceiptPolicy
    $provider = wave3EnsureProvider('gemini-w3-policy');
    $acc1 = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'label' => 'Gemini Group A1',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'gemini-bg-a1-'.Str::random(6),
        'billing_group_id' => 'gemini-bg-w3',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_tier_1',
        'status' => 'active',
        'max_concurrency' => 4,
        'locally_enabled' => true,
        'is_available_remote' => true,
    ]);
    $acc2 = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'label' => 'Gemini Group A2',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'gemini-bg-a2-'.Str::random(6),
        'billing_group_id' => 'gemini-bg-w3',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_tier_1',
        'status' => 'active',
        'max_concurrency' => 4,
        'locally_enabled' => true,
        'is_available_remote' => true,
    ]);

    $gemini = new GeminiAssetReceiptPolicy;
    expect($gemini->assess(OperationPurpose::Generate, 502, 'Bad Gateway')->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($gemini->assess(OperationPurpose::Generate, 504, 'Gateway Timeout')->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($gemini->assess(OperationPurpose::Generate, 404, '{"error":{"code":404,"message":"Model not found"}}')->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($gemini->assess(OperationPurpose::Generate, 404, '{"error":{"code":404,"message":"CachedContent not found"}}')->outcome)->toBe(ReceiptOutcome::NonbillableCacheMiss)
        ->and($gemini->assess(OperationPurpose::Generate, 429, '{"error":{"code":429,"details":[{"@type":"type.googleapis.com/google.rpc.QuotaFailure","violations":[{"quotaId":"GenerateRequestsPerDayPerProjectPerModel"}]}]}}')->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($gemini->assess(OperationPurpose::Generate, 429, '{"error":{"code":429,"status":"RESOURCE_EXHAUSTED"}}')->outcome)->toBe(ReceiptOutcome::NonbillableRetry);

    // 402 pauses entire billing_group_id!
    $gemini402Body = '{"error":{"code":402,"message":"Prepay balance exhausted"}}';
    $gemini402 = $gemini->assess(OperationPurpose::Generate, 402, $gemini402Body);
    $gemini402Class = $gemini->classifyHttpError(402, $gemini402Body);
    expect($gemini402->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($gemini402Class->kind)->toBe(ProviderErrorKind::BalanceExhausted)
        ->and($gemini402Class->pauseBillingGroup)->toBeTrue();
    app(SmartTargetResolver::class)->handleProviderFailure($acc1, 'gemini', 402, $gemini402Body);
    expect($acc1->fresh()->status)->toBe('balance_exhausted')
        ->and($acc2->fresh()->status)->toBe('balance_exhausted');

    // toolUsePromptTokenCount + usage mismatch warning + both /v1/files/ & /v1beta/files/.
    Log::spy();
    $geminiUsage = $gemini->assess(
        OperationPurpose::Generate,
        200,
        '{"candidates":[{"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":100,"toolUsePromptTokenCount":25,"candidatesTokenCount":40,"thoughtsTokenCount":10,"totalTokenCount":999}}',
    );
    expect($geminiUsage->outcome)->toBe(ReceiptOutcome::Success)
        ->and($geminiUsage->usage?->uncachedInput)->toBe(125)
        ->and($geminiUsage->usage?->output)->toBe(40)
        ->and($geminiUsage->usage?->thinking)->toBe(10);

    $v1Body = '{"file":{"name":"files/abc123","uri":"https://generativelanguage.googleapis.com/v1/files/abc123","state":"ACTIVE","mimeType":"application/pdf","sizeBytes":"1024","expirationTime":"2099-01-01T00:00:00Z"}}';
    $v1betaBody = '{"file":{"name":"files/xyz789","uri":"https://generativelanguage.googleapis.com/v1beta/files/xyz789","state":"ACTIVE","mimeType":"application/pdf","sizeBytes":"1024","expirationTime":"2099-01-01T00:00:00Z"}}';
    $geminiContext = new PinnedLlmContext('gemini', 'acc', 'v1', 'gemini-4-neon', 'policy/1', [], []);
    $geminiFileKey = new FileAssetKey($geminiContext, hash('sha256', 'pdf'), 'application/pdf');
    $v1Assessment = $gemini->assess(OperationPurpose::FileUpload, 200, $v1Body);
    $v1betaAssessment = $gemini->assess(OperationPurpose::FileUpload, 200, $v1betaBody);
    $v1Asset = $gemini->assetMetadata($geminiFileKey, new VerifiedReceipt(wave3DummyCall('gemini', OperationPurpose::FileUpload), hash('sha256', $v1Body), 200, $v1Body, $v1Assessment));
    $v1betaAsset = $gemini->assetMetadata($geminiFileKey, new VerifiedReceipt(wave3DummyCall('gemini', OperationPurpose::FileUpload), hash('sha256', $v1betaBody), 200, $v1betaBody, $v1betaAssessment));
    expect($v1Assessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($v1Asset->uri)->toBe('https://generativelanguage.googleapis.com/v1/files/abc123')
        ->and($v1betaAssessment->outcome)->toBe(ReceiptOutcome::Success)
        ->and($v1betaAsset->uri)->toBe('https://generativelanguage.googleapis.com/v1beta/files/xyz789');

    // 3. AgentHubReceiptPolicy respects thinking_included_in_output from llm_models.pricing!
    LlmModel::query()->firstOrCreate(
        ['model_key' => 'gemini-4-neon'],
        [
            'vendor' => 'gemini',
            'display_name' => 'Gemini 4 Neon',
            'complexity_tier' => 'high',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
            'capabilities' => ['explicit_context_cache' => false, 'allows_free_tier_commercial' => false],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 2_500_000, 'output_per_1m' => 15_000_000, 'thinking_per_1m' => 15_000_000, 'thinking_included_in_output' => false],
            'is_active' => true,
            'sort_order' => 1,
        ],
    );
    LlmModel::query()->firstOrCreate(
        ['model_key' => 'gpt-6.1-terra'],
        [
            'vendor' => 'openai',
            'display_name' => 'GPT-6.1 Terra',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 400_000,
            'max_output_tokens' => 32_768,
            'allowed_efforts' => ['none', 'low', 'medium', 'high'],
            'capabilities' => ['explicit_context_cache' => false, 'allows_free_tier_commercial' => false],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1_000_000, 'output_per_1m' => 8_000_000, 'thinking_per_1m' => 8_000_000, 'thinking_included_in_output' => true],
            'is_active' => true,
            'sort_order' => 2,
        ],
    );

    LlmModel::query()->firstOrCreate(
        ['model_key' => 'custom-separate-thinking'],
        [
            'vendor' => 'openai_compatible',
            'display_name' => 'Custom Separate Thinking',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 200_000,
            'max_output_tokens' => 32_768,
            'allowed_efforts' => ['low', 'high'],
            'capabilities' => ['explicit_context_cache' => false, 'allows_free_tier_commercial' => false],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1_000_000, 'output_per_1m' => 5_000_000, 'thinking_per_1m' => 5_000_000, 'thinking_included_in_output' => false],
            'is_active' => true,
            'sort_order' => 3,
        ],
    );

    $ahPolicy = new AgentHubReceiptPolicy;
    $makeAhEnvelope = static function (string $model, string $provider): string {
        $result = '{"ok":true}';
        $receiptJson = json_encode([
            'status' => 'COMPLETED',
            'requested_model' => $model,
            'reported_model' => $model,
            'provider' => $provider,
            'actual_account_id' => 'ah-acc-1',
            'billing_mode' => 'metered_api',
            'cost_confirmed' => true,
            'total_cost_usd' => '0.12000000',
            'result_sha256' => hash('sha256', $result),
            'attempts' => [[
                'attempt_id' => 'att-1',
                'account_id' => 'ah-acc-1',
                'status' => 'SUCCEEDED',
                'cost_usd' => '0.12000000',
            ]],
            'usage' => [
                'input_tokens' => 1000,
                'cached_read_tokens' => 200,
                'output_tokens' => 500,
                'reasoning_tokens' => 300,
            ],
        ], JSON_THROW_ON_ERROR);

        return json_encode([
            'failover_policy' => 'none',
            'receipt' => $receiptJson,
            'result' => $result,
        ], JSON_THROW_ON_ERROR);
    };

    $ahGemini = $ahPolicy->assess(OperationPurpose::Generate, 200, $makeAhEnvelope('gemini-4-neon', 'gemini'));
    // Gemini 4: thinking_included_in_output = false -> output stays 500 (NOT 500 - 300 = 200!).
    expect($ahGemini->outcome)->toBe(ReceiptOutcome::Success)
        ->and($ahGemini->usage?->uncachedInput)->toBe(800)
        ->and($ahGemini->usage?->cachedInput)->toBe(200)
        ->and($ahGemini->usage?->output)->toBe(500)
        ->and($ahGemini->usage?->thinking)->toBe(300);

    $ahOpenAi = $ahPolicy->assess(OperationPurpose::Generate, 200, $makeAhEnvelope('gpt-6.1-terra', 'openai'));
    // OpenAI: thinking_included_in_output = true -> output is 500 - 300 = 200.
    expect($ahOpenAi->outcome)->toBe(ReceiptOutcome::Success)
        ->and($ahOpenAi->usage?->output)->toBe(200)
        ->and($ahOpenAi->usage?->thinking)->toBe(300);

    $ahCustom = $ahPolicy->assess(OperationPurpose::Generate, 200, $makeAhEnvelope('custom-separate-thinking', 'openai_compatible'));
    // Non-Gemini model configured with thinking_included_in_output = false in llm_models -> DB pricing wins!
    expect($ahCustom->outcome)->toBe(ReceiptOutcome::Success)
        ->and($ahCustom->usage?->output)->toBe(500)
        ->and($ahCustom->usage?->thinking)->toBe(300);
});

// =========================================================================
// AgentHubConnection, AgeltoAgentHubClient streaming, AgentHubNetwork::httpEvidence, recovery_expired
// =========================================================================
test('AgentHubConnection без :443/:80, streaming uploadFileStream с $safeFilename, httpEvidence на TransportBlocked и recovery_expired выше $raw === null', function (): void {
    // 1. AgentHubConnection does not force :443 or :80.
    config()->set('llm.agenthub.enabled', true);
    config()->set('llm.credentials.w3_ah_token', 'secret-token');
    config()->set('llm.agenthub.connections.w3_https', [
        'origin' => 'https://hub.example.test',
        'credential_key' => 'w3_ah_token',
        'budget_account' => 'w3-ah-exp',
    ]);
    config()->set('llm.agenthub.connections.w3_http', [
        'origin' => 'http://hub.example.test',
        'credential_key' => 'w3_ah_token',
        'budget_account' => 'w3-ah-exp',
    ]);
    config()->set('llm.agenthub.connections.w3_custom', [
        'origin' => 'https://hub.example.test:8443',
        'credential_key' => 'w3_ah_token',
        'budget_account' => 'w3-ah-exp',
    ]);
    expect(AgeltoAgentHubConnection::configured('w3_https')->origin)->toBe('https://hub.example.test')
        ->and(AgeltoAgentHubConnection::configured('w3_http')->origin)->toBe('http://hub.example.test')
        ->and(AgeltoAgentHubConnection::configured('w3_custom')->origin)->toBe('https://hub.example.test:8443');

    // 2. AgeltoAgentHubClient::uploadFileStream() streams O(1) resource & matches $safeFilename.
    $payload = str_repeat('%PDF-1.7-DATA-', 2048);
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $payload);
    rewind($stream);
    $capturedIsResource = false;
    $capturedLength = null;
    $capturedSha = null;
    try {
        $client = new AgeltoAgentHubClient;
        $uploadedFileId = $client->uploadFileStream(
            exchange: function (string $method, string $path, mixed $body = null, ?string $contentType = null, ?string $bodySha256 = null, ?int $bodyLength = null) use ($payload, &$capturedIsResource, &$capturedLength, &$capturedSha): Response {
                $capturedIsResource = is_resource($body);
                $capturedLength = $bodyLength;
                $capturedSha = $bodySha256;

                return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
                    'id' => '11111111-1111-4111-8111-111111111111',
                    'bytes' => strlen($payload),
                    'filename' => AgeltoAgentHubClient::sanitizeFilename('Смета №1 (итог).pdf'),
                ], JSON_THROW_ON_ERROR)));
            },
            name: 'Смета №1 (итог).pdf',
            stream: $stream,
            expectedBytes: strlen($payload),
            expectedSha256: hash('sha256', $payload),
        );
    } finally {
        fclose($stream);
    }
    expect($capturedIsResource)->toBeTrue()
        ->and($capturedLength)->toBeGreaterThan(28_000)
        ->and($capturedSha)->toMatch('/^[a-f0-9]{64}$/')
        ->and($uploadedFileId)->toBe('11111111-1111-4111-8111-111111111111');

    // 3. AgentHubNetwork::httpEvidence() reads FinalHttpResponseEvidence from TransportBlocked.
    $network = app(AgentHubNetwork::class);
    $method = new ReflectionMethod($network, 'httpEvidence');
    $evidence = new FinalHttpResponseEvidence(
        requestId: ProcessUuid::random(),
        status: 410,
        body: new DecodedTextBody('{"error":"gone"}', 'utf-8', false),
    );
    $blocked = new TransportBlocked(NetworkBlockedReason::PolicyReview, finalResponse: $evidence);
    /** @var Response $response */
    $response = $method->invoke($network, new OutboundUnavailable($blocked));
    expect($response->status())->toBe(410)
        ->and($response->body())->toBe('{"error":"gone"}');

    // 4. AgentHubAsyncGeneration: recovery_expired checked ABOVE if ($raw === null) even when terminal_receipt_body is already saved!
    wave3EnsureProvider('agenthub', 'agenthub', 'https://hub.example.test');
    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('w3-ah-exp', 'USD', 1, null, 'test', 'wave3 #7');
    $period = $finance->openPeriod('w3-ah-exp', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '5.00');
    $plan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'w3-ah-rec'), hash('sha256', 'w3-ah-in'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        new PinnedLlmContext('agenthub', 'w3-ah-exp', 'v1', 'gemini-4-neon', 'policy/1', ['connection_id' => 'w3_https', 'failover_policy' => 'none', 'billing_mode' => 'subscription_quota'], []),
        FinancialFixtures::zeroPricing(),
        'w3-ah-corr',
    );
    $op = DB::transaction(fn () => $requests->authorize($plan, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($op))->toBeTrue();
    $call = $requests->get($op->physicalCallId);
    DB::insert(
        "INSERT INTO llm_async_operations (physical_call_id, connection_id, operation_kind, idempotency_key, request_sha256, remote_job_id, remote_status, poll_attempts, next_poll_at, deadline_at, terminal_receipt_body, created_at, updated_at)
         VALUES (?, 'w3_https', 'agenthub_job', ?, decode(?, 'hex'), 'job-exp-1', 'completed', 5, clock_timestamp() - interval '1 minute', clock_timestamp() - interval '30 hours', ?, clock_timestamp() - interval '30 hours', clock_timestamp() - interval '30 hours')",
        [$op->physicalCallId, $op->physicalCallId, hash('sha256', 'req'), '{"status":"COMPLETED"}'],
    );
    $opRow = app(AsyncOperationRepository::class)->get($op->physicalCallId);
    expect($opRow)->not->toBeNull()
        ->and($opRow->bool('recovery_expired'))->toBeTrue()
        ->and($opRow->nullableString('terminal_receipt_body'))->not->toBeNull();

    // Must return null WITHOUT making any HTTP call and record last_error_code = 'recovery_ttl_expired'.
    $recovered = app(AgentHubAsyncGeneration::class)->recoverRemoteReceipt($call, $opRow, recoverResult: true);
    expect($recovered)->toBeNull()
        ->and(DB::table('llm_async_operations')->where('physical_call_id', $op->physicalCallId)->soleValue('last_error_code'))->toBe('recovery_ttl_expired');
});

// =========================================================================
// AnalysisCallCoordinator & AnalysisSendPolicy pause/hold/lease alignment
// =========================================================================
test('пауза, handler hold, потеря lease и AgentHubPending/OutboundUnavailable не дают InvalidRecipeConfiguration', function (): void {
    $policy = app(AnalysisSendPolicy::class);
    $checkpoint = new class implements StageCheckpoint
    {
        public function stage(): StageCode
        {
            return StageCode::Extraction;
        }
    };

    $paused = $policy->fromFailure(new OperationDenied('paused'), $checkpoint);
    $handlerHold = $policy->fromFailure(new OperationDenied('handler_hold'), $checkpoint);
    $rateLimit = $policy->fromFailure(new OperationDenied('rate_limit', retryAfterSeconds: 45), $checkpoint);
    $pending = $policy->fromFailure(
        new AgentHubPending(new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+30 seconds')))),
        $checkpoint,
    );
    $networkPaused = $policy->fromFailure(new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::Paused)), $checkpoint);

    expect($paused)->toBeInstanceOf(StageBlocked::class)
        ->and($paused->reason)->toBe(BlockedReason::Paused)
        ->and($handlerHold)->toBeInstanceOf(StageBlocked::class)
        ->and($handlerHold->reason)->toBe(BlockedReason::HandlerHold)
        ->and($rateLimit)->toBeInstanceOf(StageDeferred::class)
        ->and($rateLimit->reason)->toBe(DeferralReason::RateLimit)
        ->and($pending)->toBeInstanceOf(StageDeferred::class)
        ->and($pending->reason)->toBe(DeferralReason::WaitingRemoteJob)
        ->and($networkPaused)->toBeInstanceOf(StageBlocked::class)
        ->and($networkPaused->reason)->toBe(BlockedReason::Paused);

    expect(fn () => $policy->fromFailure(new OperationDenied('consumer_send_authority_revoked'), $checkpoint))
        ->toThrow(LeaseLost::class);
    expect(fn () => $policy->fromFailure(new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::OwnerLost)), $checkpoint))
        ->toThrow(LeaseLost::class);

    // Live AnalysisCallCoordinator::authorize() returns OperationDenied('paused') when control scope is paused!
    [$work, $lease, $window, $plan] = FinancialFixtures::authorized($this->defaultPeriod);

    DB::table('prc_control_scopes')->where('scope_key', 'system')->update(['desired_mode' => 'paused']);
    try {
        expect(fn () => app(AnalysisCallCoordinator::class)->authorize($lease, $window->run->id, $plan, $this->defaultPeriod))
            ->toThrow(OperationDenied::class, 'paused');
    } finally {
        DB::table('prc_control_scopes')->where('scope_key', 'system')->update(['desired_mode' => 'enabled']);
    }

    // Expire lease -> LeaseLost!
    FinalizeFixtures::expire($work);
    expect(fn () => app(AnalysisCallCoordinator::class)->authorize($lease, $window->run->id, $plan, $this->defaultPeriod))
        ->toThrow(LeaseLost::class);
});

// =========================================================================
// 51 MiB FileUpload, Gemini 4 XHIGH without temperature, OpenAI,
// AgeltoProviderNetworkCatalog::networkOrigins(), thinking_tokens in reports, BillingExportCsvReader
// =========================================================================
test('ProviderWireRequest 51 MiB, Gemini 4 XHIGH без temperature, OpenAI ChatCompletions, networkOrigins, thinking_tokens в отчётах и BillingExportCsvReader BOM/тысячи', function (): void {
    // 1. ProviderWireRequest: 51 MiB ceiling (53_477_376) + ?api-version= + multipart/form-data.
    $uploadPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'w3-up-r'), hash('sha256', 'w3-up-i'), OperationPurpose::FileUpload, 0, (string) Str::uuid7()),
        new PinnedLlmContext('openai', 'acc', 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
        FinancialFixtures::pricing(OperationPurpose::FileUpload),
        'w3-up-c',
    );
    $wireOptions = app(WireOptions::class);
    $boundary = 'agelto-'.str_repeat('a', 64);
    $wire51 = new ProviderWireRequest(
        operation: $uploadPlan,
        method: 'POST',
        endpoint: 'https://api.openai.com/v1/files?api-version=2026-01-01',
        allowedOrigin: 'https://api.openai.com',
        body: str_repeat('x', 9_000_000),
        contentType: "multipart/form-data; boundary={$boundary}",
        authScheme: AuthHeaderScheme::Bearer,
        wireOptions: $wireOptions,
    );
    expect(strlen($wire51->body))->toBe(9_000_000);

    // 53_477_377 bytes exceeds 51 MiB cap -> rejected!
    expect(fn () => new ProviderWireRequest(
        operation: $uploadPlan,
        method: 'POST',
        endpoint: 'https://api.openai.com/v1/files',
        allowedOrigin: 'https://api.openai.com',
        body: str_repeat('x', 53_477_377),
        contentType: "multipart/form-data; boundary={$boundary}",
        authScheme: AuthHeaderScheme::Bearer,
        wireOptions: $wireOptions,
    ))->toThrow(InvalidArgumentException::class, 'Invalid sealed wire origin/method/body.');

    // 2. GeminiGenerateContentClient: xhigh -> XHIGH, omits temperature on gemini-4-*, forbids thinkingBudget, supports mediaResolution & /v1/files/.
    $geminiContext = new PinnedLlmContext('gemini', 'acc', 'v1', 'gemini-4-neon', 'policy/1', ['max_output_tokens' => 4096, 'temperature' => '0.2', 'media_resolution' => 'MEDIA_RESOLUTION_HIGH'], ['level' => 'xhigh']);
    $caps = new ProviderCapabilities(
        context: $geminiContext,
        apiSurface: 'generateContent',
        version: 'v2',
        validUntil: '2099-01-01T00:00:00Z',
        files: true,
        explicitCache: false,
        implicitCache: true,
        minimumCacheTokens: 4096,
        maximumFileBytes: 52_428_800,
        maximumTtlSeconds: 3600,
        evidence: 'w3-test',
    );
    $schema = new ProviderSchema(
        ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'], 'additionalProperties' => false],
        [],
        hash('sha256', 'w3-schema'),
    );
    $systemPrompt = new PromptSnapshot('System rules', 1);
    $fileAsset = new ProviderFileAsset(
        key: new FileAssetKey($geminiContext, hash('sha256', 'pdf-bytes'), 'application/pdf'),
        uri: 'https://generativelanguage.googleapis.com/v1/files/abc123',
        state: 'ACTIVE',
        expiresAt: '2099-01-01T00:00:00Z',
        fileSizeBytes: 1024,
    );
    $geminiGenInput = new ProviderGenerationInput(
        system: $systemPrompt,
        user: 'Parse estimate',
        schema: $schema,
        files: [$fileAsset],
        capabilities: $caps,
        purpose: TaskPurpose::Rows,
    );
    $geminiPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'w3-g4-r'), hash('sha256', 'w3-g4-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $geminiContext,
        FinancialFixtures::pricing(),
        'w3-g4-c',
        generation: $geminiGenInput,
    );
    $geminiClient = new GeminiGenerateContentClient;
    $geminiWire = $geminiClient->compile($geminiPlan);
    $geminiPayload = json_decode($geminiWire->body, true, flags: JSON_THROW_ON_ERROR);
    expect($geminiPayload['generationConfig']['thinkingConfig']['thinkingLevel'])->toBe('XHIGH')
        ->and($geminiPayload['generationConfig']['mediaResolution'])->toBe('MEDIA_RESOLUTION_HIGH')
        ->and(array_key_exists('temperature', $geminiPayload['generationConfig']))->toBeFalse()
        ->and(array_key_exists('topP', $geminiPayload['generationConfig']))->toBeFalse()
        ->and(array_key_exists('topK', $geminiPayload['generationConfig']))->toBeFalse();

    // Gemini 4 XHIGH also compiles cleanly when temperature is not provided in options at all.
    $geminiNoTempContext = new PinnedLlmContext('gemini', 'acc', 'v1', 'gemini-4-neon', 'policy/1', ['max_output_tokens' => 4096], ['level' => 'XHIGH']);
    $geminiNoTempPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'w3-g4-notemp-r'), hash('sha256', 'w3-g4-notemp-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $geminiNoTempContext,
        FinancialFixtures::pricing(),
        'w3-g4-notemp-c',
        generation: new ProviderGenerationInput($systemPrompt, 'Parse estimate', $schema, [], purpose: TaskPurpose::Rows),
    );
    $geminiNoTempPayload = json_decode($geminiClient->compile($geminiNoTempPlan)->body, true, flags: JSON_THROW_ON_ERROR);
    expect($geminiNoTempPayload['generationConfig']['thinkingConfig']['thinkingLevel'])->toBe('XHIGH')
        ->and(array_key_exists('temperature', $geminiNoTempPayload['generationConfig']))->toBeFalse();

    // Gemini 4 with thinkingBudget MUST be rejected!
    $geminiBudgetContext = new PinnedLlmContext('gemini', 'acc', 'v1', 'gemini-4-neon', 'policy/1', ['max_output_tokens' => 4096], ['budget' => 1024]);
    $geminiWithBudget = new ProviderOperationPlan(
        $geminiPlan->identity,
        $geminiBudgetContext,
        $geminiPlan->pricing,
        'w3-g4-budget',
        generation: new ProviderGenerationInput(
            system: $systemPrompt,
            user: 'Parse estimate',
            schema: $schema,
            capabilities: new ProviderCapabilities($geminiBudgetContext, 'generateContent', 'v2', '2099-01-01T00:00:00Z', true, false, true, 4096, 52_428_800, 3600, 'w3-test'),
            purpose: TaskPurpose::Rows,
        ),
    );
    expect(fn () => $geminiClient->compile($geminiWithBudget))->toThrow(InvalidArgumentException::class);

    // 3. GeminiAssetClient::createCache() returns null when explicitCache is false (Gemini 4).
    $assetClient = new GeminiAssetClient;
    $cacheKey = new ContextCacheKey(
        $geminiContext,
        $systemPrompt->hash,
        hash('sha256', 'tools'),
        hash('sha256', 'repr'),
        CachePrefix::orderingHash([$fileAsset]),
    );
    $cachePlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'w3-g4-r'), $cacheKey->hash, OperationPurpose::CacheCreate, 0, (string) Str::uuid7()),
        $geminiContext,
        FinancialFixtures::pricing(OperationPurpose::CacheCreate),
        'w3-g4-cache',
    );
    $cacheWire = $assetClient->createCache(
        $cachePlan,
        $caps,
        new CachePrefix($cacheKey, $systemPrompt, [$fileAsset]),
        10_000,
        10,
        50_000,
        3600,
    );
    expect($cacheWire)->toBeNull();

    // 4. OpenAiChatCompletionsClient: none/max effort, omits temperature when effort != none, no unexpectedContent on length/content_filter with null content.
    $oaiClient = new OpenAiChatCompletionsClient;
    $oaiContext = new PinnedLlmContext('openai', 'acc', 'v1', 'gpt-6.1-terra', 'policy/1', ['max_output_tokens' => 4096, 'temperature' => '0.5'], ['effort' => 'max']);
    $oaiPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'w3-oai-r'), hash('sha256', 'w3-oai-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $oaiContext,
        FinancialFixtures::pricing(),
        'w3-oai-c',
        generation: new ProviderGenerationInput($systemPrompt, 'User', $schema, [], capabilities: new ProviderCapabilities($oaiContext, 'chat_completions', 'v2', '2099-01-01T00:00:00Z', true, false, false, 4096, 52_428_800, 3600, 'w3-test'), purpose: TaskPurpose::Screening),
    );
    $oaiPayload = json_decode($oaiClient->compileGeneration($oaiPlan, 'https://api.openai.com')->body, true, flags: JSON_THROW_ON_ERROR);
    expect($oaiPayload['reasoning_effort'])->toBe('max')
        ->and(array_key_exists('temperature', $oaiPayload))->toBeFalse();

    $dummyBody = '{"choices":[{"finish_reason":"length","message":{"content":null}}]}';
    $dummyReceipt = new VerifiedReceipt(
        call: wave3DummyCall('openai', OperationPurpose::Generate),
        hash: hash('sha256', $dummyBody),
        status: 200,
        body: $dummyBody,
        assessment: (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, '{"choices":[{"finish_reason":"length","message":{"content":null}}],"usage":{"prompt_tokens":10,"completion_tokens":5}}'),
    );
    $decoded = $oaiClient->decodeGeneration($dummyReceipt);
    expect($decoded->finishReason)->toBe('MAX_TOKENS')
        ->and($decoded->unexpectedContent)->toBeFalse();

    // 5. AgeltoProviderNetworkCatalog::networkOrigins() reads from llm_providers including openai, gemini, agenthub & openai_compatible.
    wave3EnsureProvider('openai', 'openai', '');
    wave3EnsureProvider('gemini', 'gemini', '');
    wave3EnsureProvider('agenthub', 'agenthub', 'https://agenthub.internal.test:8443/v1');
    wave3EnsureProvider('agenthub-empty', 'agenthub', '');
    wave3EnsureProvider('local-oai', 'openai_compatible', 'https://local.vllm.test:8000');
    $origins = app(AgeltoProviderNetworkCatalog::class)->networkOrigins();
    expect($origins)->toHaveKey('openai', ['https://api.openai.com'])
        ->and($origins)->toHaveKey('gemini', ['https://generativelanguage.googleapis.com'])
        ->and($origins)->toHaveKey('agenthub', ['https://agenthub.internal.test:8443/v1'])
        ->and(CanonicalOrigin::fromUrl($origins['agenthub'][0])->value())->toBe('https://agenthub.internal.test:8443')
        ->and($origins)->not->toHaveKey('agenthub-empty')
        ->and($origins)->toHaveKey('local-oai', ['https://local.vllm.test:8000']);

    $badProvider = wave3EnsureProvider('unknown-driver-w3', 'nonexistent_driver', 'https://bad.test');
    try {
        expect(fn () => app(AgeltoProviderNetworkCatalog::class)->networkOrigins())->toThrow(UnknownProviderDriver::class);
    } finally {
        $badProvider->delete();
    }

    // 6. TrackingUsageSource & LlmSpendReporter propagate thinking_tokens, cache_write_30m_tokens, cache_write_12h_tokens.
    app(ReceiptPolicies::class)->register('openai', new OpenAiReceiptPolicy);
    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('w3-report-acc', 'USD', 1, null, 'test', 'wave3 #9');
    $period = $finance->openPeriod('w3-report-acc', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '5.00');
    $repPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'wave3-recipe'), hash('sha256', 'w3-report-thinking'), OperationPurpose::Generate, 0, '11111111-1111-4111-8111-111111111111'),
        new PinnedLlmContext('openai', 'w3-report-acc', 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
        FinancialFixtures::pricing(),
        'wave3:w3-report-thinking',
    );
    $repOp = DB::transaction(fn () => $requests->authorize($repPlan, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($repOp))->toBeTrue();
    app(RequestLedger::class)->capture(
        call: $requests->get($repOp->physicalCallId),
        status: 200,
        body: json_encode([
            'id' => 'resp_report_1',
            'status' => 'completed',
            'error' => null,
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{}']]]],
            'usage' => [
                'input_tokens' => 500,
                'input_tokens_details' => [
                    'cached_tokens' => 100,
                    'cache_write_tokens' => [
                        'ttl_30m_tokens' => 40,
                        'ttl_12h_tokens' => 15,
                    ],
                ],
                'output_tokens' => 205,
                'output_tokens_details' => [
                    'reasoning_tokens' => 85,
                ],
            ],
        ], JSON_THROW_ON_ERROR),
    );

    $report = app(LlmSpendReporter::class)->report(
        from: CarbonImmutable::now()->subHour(),
        to: CarbonImmutable::now()->addHour(),
    );
    $row = $report->rows->firstWhere('thinkingTokens', 85);
    expect($row)->not->toBeNull()
        ->and($row->thinkingTokens)->toBe(85)
        ->and($row->cacheWrite30mTokens)->toBe(40)
        ->and($row->cacheWrite12hTokens)->toBe(15);

    // 7. BillingExportCsvReader strips UTF-8 BOM and parses "1,234.56" thousands separator & "12,50" comma decimal.
    $csvPath = tempnam(sys_get_temp_dir(), 'w3-csv-');
    file_put_contents($csvPath, "\xEF\xBB\xBFdate,cost,currency\n2026-12-01,\"1,234.56\",USD\n2026-12-02,\"12,50\",USD\n");
    try {
        $byDay = (new BillingExportCsvReader)->readByDay(
            $csvPath,
            CarbonImmutable::parse('2026-12-01')->startOfDay(),
            CarbonImmutable::parse('2026-12-05')->startOfDay(),
        );
    } finally {
        @unlink($csvPath);
    }
    expect($byDay)->toBe([
        '2026-12-01' => 1_234_560_000,
        '2026-12-02' => 12_500_000,
    ]);
});

// =========================================================================
// =========================================================================
test('SOCKS5 POST disconnect после отправки тела остаётся unknown без освобождения резерва, а pre-send connect/proxy auth списывает в not_sent', function (): void {
    $server = new WireFixture;
    try {
        $requests = app(RequestRepository::class);

        // Case 1: ProxyConnect disconnect AFTER request body was sent (wireBytes=0 downloaded, head=null, curlCode=CURLE_RECV_ERROR=56)
        app()->instance(StageRegistry::class, new StageRegistry);
        $fDisconnect = new ProviderSendFixtures($server);
        $postBodyDisconnect = AttemptResult::failed(
            PackageTransportFailure::ProxyConnect,
            wireBytes: 0,
            curlErrorCode: CURLE_RECV_ERROR,
            partialHead: null,
            metrics: new TransportMetrics(dnsLookupMs: 2, connectMs: 12, tlsHandshakeMs: 18, firstByteMs: 0, totalMs: 45),
        );
        app()->bind(PhysicalTransport::class, fn () => new class($postBodyDisconnect) implements PhysicalTransport
        {
            public function __construct(private AttemptResult $result) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                return $this->result;
            }
        });
        $outcomeDisconnect = app(StructuredCallExecutor::class)->execute($fDisconnect->operation, $fDisconnect->wire, $fDisconnect->gate());

        expect($outcomeDisconnect->hasPositivePreSendProof())->toBeFalse()
            ->and($requests->get($fDisconnect->operation->physicalCallId)->requestState)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $fDisconnect->operation->reservationId)->soleValue('state'))->toBe('reserved');

        // Case 2: ProxyConnect with curlCode=0 and no positive proof -> stays unknown
        app()->instance(StageRegistry::class, new StageRegistry);
        $fAmbiguous = new ProviderSendFixtures($server);
        $ambiguousProxy = AttemptResult::failed(PackageTransportFailure::ProxyConnect, wireBytes: 0, curlErrorCode: 0);
        app()->bind(PhysicalTransport::class, fn () => new class($ambiguousProxy) implements PhysicalTransport
        {
            public function __construct(private AttemptResult $result) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                return $this->result;
            }
        });
        $outcomeAmbiguous = app(StructuredCallExecutor::class)->execute($fAmbiguous->operation, $fAmbiguous->wire, $fAmbiguous->gate());
        expect($outcomeAmbiguous->hasPositivePreSendProof())->toBeFalse()
            ->and($requests->get($fAmbiguous->operation->physicalCallId)->requestState)->toBe('unknown');

        // Case 3: True pre-send ProxyConnect (CURLE_COULDNT_CONNECT) -> provedNotSent = true -> not_sent + settled 0
        app()->instance(StageRegistry::class, new StageRegistry);
        $fPreSend = new ProviderSendFixtures($server);
        $preSendProxy = AttemptResult::failed(PackageTransportFailure::ProxyConnect, wireBytes: 0, curlErrorCode: CURLE_COULDNT_CONNECT);
        app()->bind(PhysicalTransport::class, fn () => new class($preSendProxy) implements PhysicalTransport
        {
            public function __construct(private AttemptResult $result) {}

            public function sendOnce(AuthorizedWireRequest $request): AttemptResult
            {
                return $this->result;
            }
        });
        $outcomePreSend = app(StructuredCallExecutor::class)->execute($fPreSend->operation, $fPreSend->wire, $fPreSend->gate());
        expect($outcomePreSend->hasPositivePreSendProof())->toBeTrue()
            ->and($requests->get($fPreSend->operation->physicalCallId)->requestState)->toBe('failed_known')
            ->and(DB::table('llm_provider_calls')->where('physical_call_id', $fPreSend->operation->physicalCallId)->soleValue('outcome'))->toBe('not_sent')
            ->and(DB::table('llm_budget_reservations')->where('id', $fPreSend->operation->reservationId)->soleValue('state'))->toBe('settled');
    } finally {
        $server->stop();
    }
});

test('истинный streaming upload 50 MiB через CallerOutbound без буферизации в RAM и жёсткий лимит 51 MiB', function (): void {
    // 1. HttpRequestPayload & AgeltoAgentHubClient reject > 51 MiB (53_477_376 bytes) even when declared length is absent or inaccurate.
    $overLimit = 53_477_377;
    $bigStream = tmpfile();
    ftruncate($bigStream, $overLimit);
    rewind($bigStream);
    try {
        expect(fn () => new HttpRequestPayload([], bodyStream: $bigStream, bodyLength: $overLimit))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => new HttpRequestPayload([], bodyStream: $bigStream, bodyLength: null))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => (new AgeltoAgentHubClient)->uploadFileStream(
            fn (): Response => new Response(new PsrResponse(201)),
            'huge.pdf',
            $bigStream,
            $overLimit,
            str_repeat('a', 64),
        ))->toThrow(OperationDenied::class, 'agenthub_upload_input_rejected');
    } finally {
        fclose($bigStream);
    }

    // 2. Multipart envelope pushing total over 53_477_376 bytes (file = 53_477_300 + ~220 bytes boundary overhead) is rejected BEFORE dispatch!
    $nearLimitFile = tmpfile();
    ftruncate($nearLimitFile, 53_477_300);
    rewind($nearLimitFile);
    $called = false;
    try {
        expect(fn () => (new AgeltoAgentHubClient)->uploadFileStream(
            function () use (&$called): Response {
                $called = true;

                return new Response(new PsrResponse(201));
            },
            'edge-51mib.pdf',
            $nearLimitFile,
            53_477_300,
            str_repeat('b', 64),
        ))->toThrow(OperationDenied::class, 'agenthub_upload_input_rejected');
        expect($called)->toBeFalse();
    } finally {
        fclose($nearLimitFile);
    }

    // 3. True 50 MiB (52_428_800 bytes) seekable stream upload via CallerOutbound -> StreamingCurlPhysicalTransport with bounded peak RAM!
    $tmpDir = sys_get_temp_dir().'/stream-srv-'.bin2hex(random_bytes(6));
    mkdir($tmpDir, 0700);
    $serverScript = <<<'PY'
import hashlib, http.server, json, signal, sys
from pathlib import Path

signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
out_dir = Path(sys.argv[1])

class H(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    def log_message(self, *args): pass
    def do_POST(self):
        length = int(self.headers.get("Content-Length", "0"))
        h = hashlib.sha256()
        remaining = length
        while remaining > 0:
            chunk = self.rfile.read(min(65536, remaining))
            if not chunk:
                break
            h.update(chunk)
            remaining -= len(chunk)
        (out_dir / "received.json").write_text(json.dumps({"bytes": length - remaining, "sha256": h.hexdigest()}))
        body = json.dumps({"ok": True}).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), H)
print(srv.server_address[1], flush=True)
srv.serve_forever()
PY;
    file_put_contents($tmpDir.'/srv.py', $serverScript);
    $proc = new Process(['python3', $tmpDir.'/srv.py', $tmpDir]);
    $proc->setTimeout(null)->start();

    $spool = tmpfile();
    try {
        $until = hrtime(true) + 5_000_000_000;
        while (! str_contains($proc->getOutput(), "\n")) {
            if (! $proc->isRunning() || hrtime(true) > $until) {
                throw new RuntimeException('Streaming server failed: '.$proc->getErrorOutput());
            }
            usleep(2_000);
        }
        $port = (int) trim($proc->getOutput());

        // Write 50 MiB in 1 MiB chunks to a disk-backed tmpfile without keeping 50 MiB in PHP memory.
        $oneMb = str_repeat('S', 1_048_576);
        $hashCtx = hash_init('sha256');
        for ($i = 0; $i < 50; $i++) {
            fwrite($spool, $oneMb);
            hash_update($hashCtx, $oneMb);
        }
        unset($oneMb);
        fflush($spool);
        rewind($spool);
        $expectedLength = 50 * 1_048_576;
        $expectedSha = hash_final($hashCtx);

        app()->instance(StageRegistry::class, new StageRegistry);
        [, $extLease] = ExtractionRuntimeFixtures::work(sealPlan: false);
        app(ProcessAuthoritySync::class)->ensureBaseline();
        $context = app(ExecutionContextFactory::class)->open($extLease);

        // Register target for CallerOutbound::execute() POST /v1/files
        $origin = CanonicalOrigin::fromUrl("http://fixture.test:{$port}");
        wave3EnsureProvider('agenthub', 'agenthub', $origin->value());
        $url = new SafeUrl("http://fixture.test:{$port}/v1/files");
        app(SourceCatalogSync::class)->syncProvider(
            new ProviderTargetDefinitions(
                new ProviderKey('agenthub'),
                [
                    new SourceTargetDefinition(
                        'provider:agenthub:stream50',
                        'provider',
                        $origin,
                        [
                            new RequestProfile(
                                'agenthub.job', 5, 30, 30, 1_048_576, 1_048_576, 0, 1, 1, [],
                                ResponseKind::Text, 'UTF-8', 1,
                            ),
                        ],
                        new OriginBudgetPolicy(600, 1, 2),
                    ),
                ],
            ),
        );
        $sourceTargetId = DB::table('prc_source_targets')->where('canonical_origin', $origin->value())->soleValue('id');
        ProxymaProviderFixtures::installTarget($sourceTargetId, $origin->value(), 'agenthub');

        $plan = new OutboundRequestPlan(
            ProcessUuid::random(),
            new ProcessUuid($sourceTargetId),
            'POST',
            $url,
            new RequestProfile(
                'agenthub.job', 5, 30, 30, 1_048_576, 1_048_576, 0, 1, 1, [],
                ResponseKind::Text, 'UTF-8', 1,
            ),
            TrafficClass::Provider,
            IdempotencyClass::AmbiguousWrite,
            new ContentHash($expectedSha),
            sendLimit: 1,
        );
        $routes = app(ProfileResolver::class)->profile(provider: true);
        $payload = new HttpRequestPayload(
            ['Content-Type' => 'application/octet-stream'],
            bodyStream: $spool,
            bodySha256: $expectedSha,
            bodyLength: $expectedLength,
        );

        $caller = app(CallerOutbound::class);
        $gate = new CallerGate($routes);
        $urlPolicy = new UrlPolicy([$origin], ['fixture.test' => ['127.0.0.1']]);
        $transferBudget = new TransferBudget(55 * 1_048_576, 1_048_576);

        gc_collect_cycles();
        gc_mem_caches();
        memory_reset_peak_usage();
        $baselinePeak = memory_get_usage(false);

        $outcome = $caller->execute(
            $plan,
            $context,
            $gate,
            $urlPolicy,
            $transferBudget,
            $payload,
        );

        $peakDelta = memory_get_peak_usage(false) - $baselinePeak;
        expect($outcome)->toBeInstanceOf(TransportSucceeded::class);
        $received = json_decode((string) file_get_contents($tmpDir.'/received.json'), true, flags: JSON_THROW_ON_ERROR);

        expect($received['bytes'])->toBe($expectedLength)
            ->and($received['sha256'])->toBe($expectedSha)
            ->and($peakDelta)->toBeLessThan(16 * 1_048_576);
    } finally {
        fclose($spool);
        $proc->stop(0);
        @unlink($tmpDir.'/received.json');
        @unlink($tmpDir.'/srv.py');
        @rmdir($tmpDir);
    }
});

test('live и recovered BilledError чеки переводят Gemini billing_group и OpenAI balance_exhausted идемпотентно через SmartTargetResolver', function (): void {
    $geminiProvider = wave3EnsureProvider('gemini', 'gemini', 'https://generativelanguage.googleapis.com');
    $openAiProvider = wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    app(ReceiptPolicies::class)->register('gemini', new GeminiAssetReceiptPolicy);
    app(ReceiptPolicies::class)->register('openai', new OpenAiReceiptPolicy);

    $gemAccA = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $geminiProvider->id,
        'label' => 'Round2 Gem A',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'r2-gem-402-group',
        'billing_group_id' => 'r2-gcp-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    $gemAccB = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $geminiProvider->id,
        'label' => 'Round2 Gem B',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'r2-gem-402-peer',
        'billing_group_id' => 'r2-gcp-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    $oaiAcc = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $openAiProvider->id,
        'label' => 'Round2 OAI 429',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'r2-oai-429-acc',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);

    // 1. Live Gemini 402 BilledError -> pauses entire billing_group_id idempotently.
    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('r2-gem-402-group', 'USD', 1, null, 'test', 'r2 #4');
    $gemPeriod = $finance->openPeriod('r2-gem-402-group', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');
    $gemPlan = wave3Plan('r2-gem-live', 'r2-gem-402-group', 'gemini');
    $gemOp = DB::transaction(fn () => $requests->authorize($gemPlan, LedgerFixtures::uuid()->value, 1, $gemPeriod));
    expect(FinancialFixtures::claim($gemOp))->toBeTrue();
    $gemReceipt = app(RequestLedger::class)->capture(
        $requests->get($gemOp->physicalCallId),
        402,
        '{"error":{"code":402,"message":"Prepay balance depleted"}}',
    );

    $resolver = app(SmartTargetResolver::class);
    $resolver->handleBilledErrorReceipt($gemReceipt);
    $resolver->handleBilledErrorReceipt($gemReceipt); // Idempotent second invocation

    expect($gemAccA->fresh()->status)->toBe('balance_exhausted')
        ->and($gemAccB->fresh()->status)->toBe('balance_exhausted');

    // 2. Recovered OpenAI 429 insufficient_quota BilledError via AnalysisProviderRecoveryResolver::settleLocked().
    $finance->configureAccount('r2-oai-429-acc', 'USD', 1, null, 'test', 'r2 #4 oai');
    $oaiPeriod = $finance->openPeriod('r2-oai-429-acc', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');
    ScreeningRuntimeFixtures::bind();
    $authority = app(ProcessAuthoritySync::class);
    $authority->ensureBaseline();
    $authority->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    $authority->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    $oaiContext = new PinnedLlmContext('openai', 'r2-oai-429-acc', 'v1', 'gpt-6.1-terra', 'policy/1', ['max_output_tokens' => 4096], ['enabled' => false]);
    $oaiWindow = AiFixtures::window(context: $oaiContext, sealPlan: false);
    $oaiWork = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(
        fn () => app(WorkStoreRepository::class)->storeWork(
            new StoreWorkData(
                id: $oaiWork,
                input: new ScreeningInput(
                    $oaiWindow->run->documentVersionId,
                    $oaiWindow->run->representationHash,
                    $oaiWindow->run->recipe->hash,
                ),
                inputRevision: $oaiWindow->run->expectedAnalysisGeneration,
                intentId: null,
                cohortKey: 'manual',
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ),
        ),
    );
    $lease = FinalizeFixtures::running($oaiWork);
    $oaiPlan = new ProviderOperationPlan(
        new RequestIdentity($oaiWindow->run->recipe->hash->hex, $oaiWindow->run->screeningInputHash()->hex, OperationPurpose::Generate, 0, $oaiWindow->run->id->value),
        $oaiContext,
        FinancialFixtures::pricing(),
        $oaiWork->value->value,
    );
    $oaiOp = DB::transaction(fn () => $requests->authorize($oaiPlan, $lease->attemptId->value, $lease->generation, $oaiPeriod));
    expect(FinancialFixtures::claim($oaiOp))->toBeTrue();
    $mapping = app(AnalysisRequestRepository::class);
    $runId = $oaiWindow->run->id;
    DB::transaction(fn () => $mapping->linkLocked($lease, $runId, $oaiOp, ProcessUuid::random()));

    $oaiCall = $requests->get($oaiOp->physicalCallId);
    $oaiBody = '{"error":{"code":"insufficient_quota","type":"insufficient_quota","message":"You exceeded your current quota"}}';
    $oaiReceipt = app(ReceiptStore::class)->put($oaiCall, 429, $oaiBody);
    $recoveryPlan = new ProviderRecoveryPlan(
        mode: ProviderRecoveryMode::BlockedUnknown,
        logicalRequestId: new ProcessUuid($oaiOp->logicalRequestId),
        physicalCallId: new ProcessUuid($oaiOp->physicalCallId),
        purpose: ProviderOperationPurpose::Generation,
        receipt: new ReceiptRef(
            new ProcessUuid($oaiCall->receiptId),
            $oaiCall->receiptDisk,
            $oaiCall->receiptUploadKey,
            new ContentHash($oaiReceipt->hash),
            1,
        ),
        expectedInputHash: $lease->inputHash,
        recipeHash: new ContentHash($oaiPlan->identity->recipeHash),
        requestEpoch: $oaiOp->requestEpoch,
        verifiedReceipt: $oaiReceipt,
    );

    DB::transaction(fn () => app(AnalysisProviderRecoveryResolver::class)->settleLocked($recoveryPlan));
    expect($oaiAcc->fresh()->status)->toBe('balance_exhausted');
});

test('канонический origin с :443/:80 в AnalysisProviderConnections и консистентность platform:sync-catalog после process:sync-analysis', function (): void {
    config()->set('llm.agenthub.enabled', true);
    config()->set('llm.credentials.r2_ah_tok', 'r2-secret');
    config()->set('llm.agenthub.connections', [
        'r2_conn' => [
            'origin' => 'https://hub.r2.example.test:443',
            'credential_key' => 'r2_ah_tok',
            'budget_account' => 'r2-ah-acc',
            'request_timeout_seconds' => 30,
            'poll_interval_seconds' => 5,
            'max_wait_seconds' => 540,
            'max_upload_bytes' => 52_428_800,
        ],
    ]);

    // #5: Pinned context with :443 matches canonical origin without :443, while :8443 or http:// rejects!
    $connections = app(AnalysisProviderConnections::class);
    $pinned443 = new PinnedLlmContext('agenthub', 'r2-ah-acc', 'v1', 'gemini-4-neon', 'policy/1', [
        'connection_id' => 'r2_conn',
        'failover_policy' => 'none',
        'billing_mode' => 'subscription_quota',
        'origin' => 'https://hub.r2.example.test:443',
    ], []);
    $resolved = $connections->for($pinned443);
    expect($resolved->origin)->toBe('https://hub.r2.example.test');

    $pinnedBadPort = new PinnedLlmContext('agenthub', 'r2-ah-acc', 'v1', 'gemini-4-neon', 'policy/1', [
        'connection_id' => 'r2_conn',
        'failover_policy' => 'none',
        'billing_mode' => 'subscription_quota',
        'origin' => 'https://hub.r2.example.test:8443',
    ], []);
    expect(fn () => $connections->for($pinnedBadPort))->toThrow(OperationDenied::class, 'provider_configuration_hold');

    $pinnedBadScheme = new PinnedLlmContext('agenthub', 'r2-ah-acc', 'v1', 'gemini-4-neon', 'policy/1', [
        'connection_id' => 'r2_conn',
        'failover_policy' => 'none',
        'billing_mode' => 'subscription_quota',
        'origin' => 'http://hub.r2.example.test:80',
    ], []);
    expect(fn () => $connections->for($pinnedBadScheme))->toThrow(OperationDenied::class, 'provider_configuration_hold');

    // #6: Running process:sync-analysis followed by platform:sync-catalog preserves agenthub.catalog & agenthub.job!
    NetworkFixtures::platform('eis');
    $this->artisan('process:sync-analysis', [
        '--agenthub' => 'r2_conn',
        '--period-start' => '2026-01-01T00:00:00Z',
        '--period-end' => '2099-01-01T00:00:00Z',
        '--cap' => '10.00',
        '--reason' => 'r2 #6 parity test',
    ])->assertSuccessful();

    $this->artisan('platform:sync-catalog')->assertSuccessful();

    $targetRow = DB::table('prc_source_targets')
        ->where('provider_key', 'agenthub')
        ->where('canonical_origin', 'https://hub.r2.example.test:443')
        ->sole();
    $policy = json_decode((string) $targetRow->endpoint_policy, true, flags: JSON_THROW_ON_ERROR);
    $profileCodes = array_column($policy['profiles'] ?? [], 'code');
    expect($profileCodes)->toContain('agenthub.catalog', 'agenthub.job', 'network.probe')
        ->and($policy['probe_url'] ?? null)->toBe('https://hub.r2.example.test:443/v1/catalog');
});

test('Screening stage может опрашивать AgentHub job, OwnerLost/Paused/AdapterHeld пробрасываются в AnalysisSendPolicy, а recovery_expired останавливает 30s wake loop', function (): void {
    $server = new WireFixture;
    try {
        AgentHubFixtures::install($server);
        wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'r2 #7 #8');
        $period = $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

        // #7: Screening stage polling GET /v1/jobs/{job} passes CallerExecutionPort gate!
        ScreeningRuntimeFixtures::bind();
        $authority = app(ProcessAuthoritySync::class);
        $authority->ensureBaseline();
        $authority->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
        $authority->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);

        $pinnedLlm = new PinnedLlmContext('agenthub', 'agenthub-fixture', 'v1', 'fixture-model', 'policy/1', [
            'connection_id' => 'default',
            'failover_policy' => 'none',
            'billing_mode' => 'subscription_quota',
            'max_output_tokens' => 4096,
        ], ['enabled' => false]);
        $screenWindow = AiFixtures::window(context: $pinnedLlm, sealPlan: false);
        $runId = $screenWindow->run->id;
        $recipeHash = $screenWindow->run->recipe->hash->hex;
        $screenWork = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(
            fn () => app(WorkStoreRepository::class)->storeWork(
                new StoreWorkData(
                    id: $screenWork,
                    input: new ScreeningInput(
                        $screenWindow->run->documentVersionId,
                        $screenWindow->run->representationHash,
                        $screenWindow->run->recipe->hash,
                    ),
                    inputRevision: $screenWindow->run->expectedAnalysisGeneration,
                    intentId: null,
                    cohortKey: 'manual',
                    platformId: null,
                    originRunId: null,
                    priority: 100,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                ),
            ),
        );
        $screenLease = FinalizeFixtures::running($screenWork);
        expect($screenLease->stage)->toBe(StageCode::Screening);
        $screenContext = app(ExecutionContextFactory::class);
        $execution = $screenContext->open($screenLease);
        $screenPlan = new ProviderOperationPlan(
            new RequestIdentity($recipeHash, $screenLease->inputHash->hex, OperationPurpose::Generate, 0, $runId->value),
            $pinnedLlm,
            FinancialFixtures::zeroPricing(),
            $screenWork->value->value,
        );
        $screenOp = DB::transaction(fn () => app(RequestRepository::class)->authorize($screenPlan, $screenLease->attemptId->value, $screenLease->generation, $period));
        expect(FinancialFixtures::claim($screenOp))->toBeTrue();
        DB::transaction(fn () => app(AnalysisRequestRepository::class)->linkLocked($screenLease, $runId, $screenOp, ProcessUuid::random()));
        app(AsyncOperationRepository::class)->create($screenOp->physicalCallId, 'default', hash('sha256', 'req-screen'), null, 600);
        $jobUuid = AgentHubFixtures::JOB;
        app(AsyncOperationRepository::class)->observe(
            $screenOp->physicalCallId,
            new AsyncOperationAck($jobUuid, AsyncOperationStatus::Running),
            202,
            1,
        );
        AgentHubFixtures::tickRemote($screenOp->physicalCallId);
        AgentHubFixtures::json($server, '/v1/jobs/'.$jobUuid, [
            'job_id' => $jobUuid,
            'status' => 'RUNNING',
            'request_sha256' => hash('sha256', 'req-screen'),
        ]);

        $runSnapshot = app(AnalysisRepository::class)->getRun($runId);
        $network = app(AgentHubNetwork::class);
        $exchange = $network->forExecution(AgeltoAgentHubConnection::configured('default'), $execution, $runSnapshot);
        $jobResp = app(AgeltoAgentHubClient::class)->getJob($exchange, $jobUuid);
        expect($jobResp->status())->toBe(200);

        // #8a: AgentHubAsyncGeneration::poll() propagates TransportBlocked (Paused -> StageBlocked, OwnerLost -> LeaseLost) instead of swallowing into WaitingRemoteJob!
        $polling = app(AgentHubPolling::class);
        $call = app(RequestRepository::class)->get($screenOp->physicalCallId);
        $policy = app(AnalysisSendPolicy::class);
        $checkpoint = new class implements StageCheckpoint
        {
            public function stage(): StageCode
            {
                return StageCode::Screening;
            }
        };

        DB::table('prc_control_scopes')->where('scope_key', 'system')->update(['desired_mode' => 'paused']);
        try {
            $polling->poll($execution, AgeltoAgentHubConnection::configured('default'), $call, $runSnapshot);
            test()->fail('Expected OutboundUnavailable(Paused) to propagate.');
        } catch (OutboundUnavailable $caught) {
            $mapped = $policy->fromFailure($caught, $checkpoint);
            expect($mapped)->toBeInstanceOf(StageBlocked::class)
                ->and($mapped->reason)->toBe(BlockedReason::Paused);
        } finally {
            DB::table('prc_control_scopes')->where('scope_key', 'system')->update(['desired_mode' => 'enabled']);
        }

        DB::table('prc_process_work')
            ->where('id', $screenWork->value->value)
            ->update(['owner_token' => ProcessUuid::random()->value]);
        try {
            $polling->poll($execution, AgeltoAgentHubConnection::configured('default'), $call, $runSnapshot);
            test()->fail('Expected OutboundUnavailable(OwnerLost) to propagate.');
        } catch (OutboundUnavailable $caught) {
            expect(fn () => $policy->fromFailure($caught, $checkpoint))->toThrow(LeaseLost::class);
        } finally {
            DB::table('prc_process_work')
                ->where('id', $screenWork->value->value)
                ->update(['owner_token' => $screenLease->token->value]);
        }

        // #8b: When recovery_expired is true in AgentHub, RecoveryRepository defers provider_recovery_due_at by 24h (stops 30s wake loops while honoring CHECK constraint and retaining reservation)!
        DB::table('llm_async_operations')
            ->where('physical_call_id', $screenOp->physicalCallId)
            ->update(['deadline_at' => DB::raw("clock_timestamp() - interval '10 seconds'")]);
        FinalizeFixtures::expire($screenWork);
        $reconciler = app(RecoveryReconciler::class);
        $reconciler->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        expect($reconciler->recoverExpiredRunning())->toBe(1);

        DB::table('llm_async_operations')
            ->where('physical_call_id', $screenOp->physicalCallId)
            ->update(['created_at' => DB::raw("clock_timestamp() - interval '30 hours'")]);
        DB::table('prc_process_work')
            ->where('id', $screenWork->value->value)
            ->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);

        $reconciler->recoverBlockedProvider();

        $workRowAfter = DB::table('prc_process_work')->where('id', $screenWork->value->value)->sole();
        $deferredOver23h = DB::table('prc_process_work')
            ->where('id', $screenWork->value->value)
            ->whereRaw("provider_recovery_due_at > clock_timestamp() + interval '23 hours'")
            ->exists();
        expect($workRowAfter->state)->toBe('blocked')
            ->and($workRowAfter->reason_code)->toBe('provider_result_unknown')
            ->and($deferredOver23h)->toBeTrue()
            ->and(DB::table('llm_budget_reservations')->where('id', $screenOp->reservationId)->soleValue('state'))->toBe('reserved');
    } finally {
        $server->stop();
    }
});

test('unknown-экспозиция агрегируется по (account_id, currency), CostReportCommand и LlmSpendCard берут usd_to_rub_rate, а CSV reader обрабатывает BOM+"quote" и отклоняет "1,250"', function (): void {
    // #9a: Two accounts with $3 unknown exposure each must NOT trigger a $5 unknown_exposure_cap_usd alert!
    $settings = app(BudgetAndLimitsSettings::class);
    $settings->unknown_exposure_cap_usd = '5.00';
    $settings->usd_to_rub_rate = 105.5;
    $settings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    foreach (['r2-exp-a', 'r2-exp-b'] as $accId) {
        $finance->configureAccount($accId, 'USD', 1, null, 'test', 'r2 #9');
        $period = $finance->openPeriod($accId, 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');
        $plan = new ProviderOperationPlan(
            new RequestIdentity(hash('sha256', 'r2-exp-r'), hash('sha256', 'r2-exp-'.$accId), OperationPurpose::Generate, 0, (string) Str::uuid7()),
            new PinnedLlmContext('openai', $accId, 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
            new PricingSnapshot('USD', 'v1', OperationPurpose::Generate, 1000, 1000, 0, true, 1_000_000, 1_000_000, 0, 3_000_000, 0, 0, 0, 'ev', '2099-01-01T00:00:00Z'),
            'corr-'.$accId,
        );
        $op = DB::transaction(fn () => $requests->authorize($plan, LedgerFixtures::uuid()->value, 1, $period));
        expect(FinancialFixtures::claim($op))->toBeTrue();
        DB::transaction(fn () => $requests->interruptLocked($requests->get($op->physicalCallId)));
    }

    $capturedAlerts = [];
    $fakeAlerts = new class($capturedAlerts) implements LlmAlertNotifier
    {
        /** @param list<array{key: string, title: string}> $alerts */
        public function __construct(public array &$alerts) {}

        public function notifyBillingGroupPaused(string $billingGroupId, array $affectedLabels, string $reason): void {}

        public function notifyBillingGroupRecovered(string $billingGroupId, array $recoveredLabels, string $topUpUsd, string $actor): void {}

        public function notifyTopUpRecorded(string $accountLabel, string $topUpUsd, string $actor, string $currentStatus): void {}

        public function notifyAllRoutesExhausted(array $accountSummaries, int $pendingDocuments, ?CarbonImmutable $nextRetryAt): void {}

        public function notifyAllRoutesRecovered(string $accountLabel, string $modelKey, bool $force = false): void {}

        public function notifySpendGuardPaused(string $dedupKey, string $title, string $details): void
        {
            $this->alerts[] = ['key' => $dedupKey, 'title' => $title];
        }

        public function notifyLowBalance(string $accountId, string $accountLabel, string $remainingUsd, bool $critical): void {}

        public function notifyQuotaWarning(string $accountId, string $accountLabel, string $quotaGroup, float $usedFraction, ?CarbonImmutable $resetsAt): void {}

        public function notifyBillingDriftWarning(string $accountId, string $accountLabel, string $driftPct, string $ledgerUsd, string $providerUsd): void {}
    };

    $sync = new ProviderBillingSyncService(
        app(OpenAiCostsClient::class),
        app(LlmAccountRepository::class),
        app(AccountSpendWindowReader::class),
        app(RoutingSettingsProvider::class),
        $fakeAlerts,
    );
    $sync->runSpendGuard();
    expect($capturedAlerts)->toBeEmpty();

    // Add another $3 to r2-exp-a ($6 total in r2-exp-a) -> triggers scoped alert ONLY for r2-exp-a:USD!
    $periodA = DB::table('llm_budget_periods')->where('account_id', 'r2-exp-a')->soleValue('id');
    $planA2 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r2-exp-r'), hash('sha256', 'r2-exp-a-2'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        new PinnedLlmContext('openai', 'r2-exp-a', 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
        new PricingSnapshot('USD', 'v1', OperationPurpose::Generate, 1000, 1000, 0, true, 1_000_000, 1_000_000, 0, 3_000_000, 0, 0, 0, 'ev', '2099-01-01T00:00:00Z'),
        'corr-a-2',
    );
    $opA2 = DB::transaction(fn () => $requests->authorize($planA2, LedgerFixtures::uuid()->value, 1, $periodA));
    expect(FinancialFixtures::claim($opA2))->toBeTrue();
    DB::transaction(fn () => $requests->interruptLocked($requests->get($opA2->physicalCallId)));

    $sync->runSpendGuard();
    expect($capturedAlerts)->toHaveCount(1)
        ->and($capturedAlerts[0]['key'])->toBe('unknown_exposure_cap_exceeded:r2-exp-a:USD');

    // #9b: CostReportCommand & LlmSpendCard read BudgetAndLimitsSettings::$usd_to_rub_rate (105.50), ignoring static config('ai.cost_report.rub_per_usd')!
    config()->set('ai.cost_report.rub_per_usd', 70.0);
    ProviderReportFixtures::store([
        'provider' => 'openai',
        'model' => 'gpt-6.1-terra',
        'purpose' => CoreLlmPurpose::Screening->value,
        'cost_micros' => 1_000_000,
        'called_at' => CarbonImmutable::now(),
    ]);
    $this->artisan('ai:cost-report', ['--days' => 1])
        ->assertSuccessful()
        ->expectsOutputToContain('105.50');
    expect((new LlmSpendCard)->render()->getData()['rubPerUsd'])->toBe(105.5);

    // #10a: BillingExportCsvReader strips UTF-8 BOM BEFORE quoted headers (\xEF\xBB\xBF"date","cost").
    $csvBomQuoted = tempnam(sys_get_temp_dir(), 'r2-bom-q-');
    file_put_contents($csvBomQuoted, "\xEF\xBB\xBF\"date\",\"cost\",\"currency\"\n2026-12-01,\"1,234,567\",USD\n");
    try {
        $parsed = (new BillingExportCsvReader)->readByDay(
            $csvBomQuoted,
            CarbonImmutable::parse('2026-12-01')->startOfDay(),
            CarbonImmutable::parse('2026-12-05')->startOfDay(),
        );
        expect($parsed)->toBe(['2026-12-01' => 1_234_567_000_000]);
    } finally {
        @unlink($csvBomQuoted);
    }

    // #10b: Reject ambiguous single-comma 3-decimal value ("1,250") instead of inflating 1000x to 1250!
    $csvAmbiguous = tempnam(sys_get_temp_dir(), 'r2-ambig-');
    file_put_contents($csvAmbiguous, "date,cost,currency\n2026-12-01,\"1,250\",USD\n");
    try {
        expect(fn () => (new BillingExportCsvReader)->readByDay(
            $csvAmbiguous,
            CarbonImmutable::parse('2026-12-01')->startOfDay(),
            CarbonImmutable::parse('2026-12-05')->startOfDay(),
        ))->toThrow(BillingExportUnreadable::class);
    } finally {
        @unlink($csvAmbiguous);
    }

    // Unambiguous 4+-leading-digit decimal-comma ("1234,125") IS allowed!
    $csvUnambiguousDecimalComma = tempnam(sys_get_temp_dir(), 'r2-dec-comma-');
    file_put_contents($csvUnambiguousDecimalComma, "date,cost,currency\n2026-12-01,\"1234,125\",USD\n");
    try {
        $parsedDecimal = (new BillingExportCsvReader)->readByDay(
            $csvUnambiguousDecimalComma,
            CarbonImmutable::parse('2026-12-01')->startOfDay(),
            CarbonImmutable::parse('2026-12-05')->startOfDay(),
        );
        expect($parsedDecimal)->toBe(['2026-12-01' => 1_234_125_000]);
    } finally {
        @unlink($csvUnambiguousDecimalComma);
    }
});

// =========================================================================
// =========================================================================
test('HttpRequestPayload ограничивает buffered body 51 MiB и AgentHubNetwork не затирает профили на общем origin', function (): void {
    // #1: Buffered string > 51 MiB rejected before CallerOutbound builds WireBody.
    $oversized = str_repeat('A', HttpRequestPayload::MAX_STREAM_WIRE_BYTES + 1);
    expect(fn () => new HttpRequestPayload([], body: $oversized))
        ->toThrow(InvalidArgumentException::class, '51 MiB');
    unset($oversized);

    // Exact 51 MiB string is allowed.
    $exact = str_repeat('B', HttpRequestPayload::MAX_STREAM_WIRE_BYTES);
    expect(strlen((string) (new HttpRequestPayload([], body: $exact))->body))->toBe(HttpRequestPayload::MAX_STREAM_WIRE_BYTES);
    unset($exact);

    // #4: Two connections sharing canonical origin with different timeouts preserve both profiles!
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections' => [
            'ah_fast' => [
                'origin' => 'https://shared-hub.example.test:443',
                'budget_account' => 'ah-shared-fast',
                'credential_key' => 'ah_shared_cred',
                'request_timeout_seconds' => 30,
                'poll_interval_seconds' => 2,
                'max_wait_seconds' => 120,
            ],
            'ah_slow' => [
                'origin' => 'https://shared-hub.example.test',
                'budget_account' => 'ah-shared-slow',
                'credential_key' => 'ah_shared_cred',
                'request_timeout_seconds' => 120,
                'poll_interval_seconds' => 5,
                'max_wait_seconds' => 600,
            ],
        ],
        'llm.credentials.ah_shared_cred' => 'secret-shared-token',
    ]);
    wave3EnsureProvider('agenthub', 'agenthub', 'https://shared-hub.example.test');
    $definitions = AgentHubNetwork::targetDefinitions(app(AgeltoProviderNetworkCatalog::class));
    expect($definitions->targets)->toHaveCount(1);

    $target = array_values($definitions->targets)[0];
    $fastConn = AgeltoAgentHubConnection::configured('ah_fast');
    $slowConn = AgeltoAgentHubConnection::configured('ah_slow');
    $fastProfile = AgentHubNetwork::profile($fastConn);
    $slowProfile = AgentHubNetwork::profile($slowConn);

    expect($fastProfile->code)->toBe('agenthub.job')
        ->and($fastProfile->totalSeconds)->toBe(30)
        ->and($slowProfile->code)->not->toBe('agenthub.job')
        ->and($slowProfile->totalSeconds)->toBe(120)
        ->and($target->profile($fastProfile->code))->toEqual($fastProfile)
        ->and($target->profile($slowProfile->code))->toEqual($slowProfile);
});

test('AnalysisGeneration::recoveredReceipt() обрабатывает BilledError как live capture, не падая в provider_result_unknown', function (): void {
    $geminiProvider = wave3EnsureProvider('gemini', 'gemini', 'https://generativelanguage.googleapis.com');
    $gemAccA = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $geminiProvider->id,
        'label' => 'Astra2 Gem A',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'astra2-gem-recov',
        'billing_group_id' => 'astra2-gem-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    $gemAccB = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $geminiProvider->id,
        'label' => 'Astra2 Gem B',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'astra2-gem-recov-peer',
        'billing_group_id' => 'astra2-gem-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);

    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('astra2-gem-recov', 'USD', 1, null, 'test', 'astra2 #2');
    $period = $finance->openPeriod('astra2-gem-recov', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

    ScreeningRuntimeFixtures::bind();
    $authority = app(ProcessAuthoritySync::class);
    $authority->ensureBaseline();
    $authority->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);

    $ctx = new PinnedLlmContext('gemini', 'astra2-gem-recov', 'v1', 'gemini-4-neon', 'policy/1', ['max_output_tokens' => 4096], ['enabled' => false], catalogAccountId: $gemAccA->id);
    $window = AiFixtures::window(context: $ctx, sealPlan: false);
    $work = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(
        fn () => app(WorkStoreRepository::class)->storeWork(
            new StoreWorkData(
                id: $work,
                input: new ScreeningInput($window->run->documentVersionId, $window->run->representationHash, $window->run->recipe->hash),
                inputRevision: $window->run->expectedAnalysisGeneration,
                intentId: null,
                cohortKey: 'manual',
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ),
        ),
    );
    $lease = FinalizeFixtures::running($work);
    $plan = new ProviderOperationPlan(
        new RequestIdentity($window->run->recipe->hash->hex, $window->run->screeningInputHash()->hex, OperationPurpose::Generate, 0, $window->run->id->value),
        $ctx,
        FinancialFixtures::pricing(),
        $work->value->value,
    );
    $op = DB::transaction(fn () => $requests->authorize($plan, $lease->attemptId->value, $lease->generation, $period));
    expect(FinancialFixtures::claim($op))->toBeTrue();
    DB::transaction(fn () => app(AnalysisRequestRepository::class)->linkLocked($lease, $window->run->id, $op, ProcessUuid::random()));

    $call = $requests->get($op->physicalCallId);
    $receipt = app(ReceiptStore::class)->put($call, 402, '{"error":{"code":402,"message":"Prepay balance depleted"}}');
    DB::transaction(fn () => $requests->acceptReceiptLocked($receipt));

    $pinnedLease = new ExecutionLease(
        workId: $lease->workId,
        attemptId: $lease->attemptId,
        stage: $lease->stage,
        inputHash: $lease->inputHash,
        inputRevision: $lease->inputRevision,
        generation: $lease->generation,
        token: $lease->token,
        leaseUntil: $lease->leaseUntil,
        handlerVersion: $lease->handlerVersion,
        checkpoint: new WorkCheckpointEnvelope(
            new ScreeningProgress,
            new ProviderRecoveryPlan(
                mode: ProviderRecoveryMode::ResumeFromReceipt,
                logicalRequestId: new ProcessUuid($op->logicalRequestId),
                physicalCallId: new ProcessUuid($op->physicalCallId),
                purpose: ProviderOperationPurpose::Generation,
                receipt: new ReceiptRef(new ProcessUuid($call->receiptId), $call->receiptDisk, $call->receiptUploadKey, new ContentHash($receipt->hash), 1),
                expectedInputHash: $lease->inputHash,
                recipeHash: $window->run->recipe->hash,
                requestEpoch: $op->requestEpoch,
            ),
        ),
        checkpointSeq: $lease->checkpointSeq,
    );

    expect(fn () => app(GenerationReceiptRecovery::class)->recoveredReceipt($window->run, $window->run->screeningInputHash(), $pinnedLease, TaskPurpose::Screening))
        ->toThrow(OperationDenied::class, 'llm_all_routes_exhausted');

    expect($gemAccA->fresh()->status)->toBe('balance_exhausted')
        ->and($gemAccB->fresh()->status)->toBe('balance_exhausted');
});

test('handleBilledErrorReceipt использует catalogAccountId, отклоняет неоднозначные legacy чеки, не пропускает 401 после top-up и не трогает billing_group на single-account 429', function (): void {
    $openAi = wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $gemini = wave3EnsureProvider('gemini', 'gemini', 'https://generativelanguage.googleapis.com');

    // 1. Two OpenAI accounts sharing budget_account_id and billing_group_id:
    //    - Pinned catalogAccountId hits ONLY that account;
    //    - Ambiguous legacy receipt (no catalogAccountId) is ignored;
    //    - Single-account 429 insufficient_quota NEVER pauses billing_group sibling!
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('astra2-shared-budget', 'USD', 1, null, 'test', 'astra2 #3');
    $period = $finance->openPeriod('astra2-shared-budget', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

    // Legacy call authorized before catalog accounts existed (catalogAccountId = null) -> after $acc1/$acc2 appear, neither account touched!
    $legacyPlan = wave3Plan('astra2-legacy-ambig', 'astra2-shared-budget', 'openai');
    $legacyOp = DB::transaction(fn () => $requests->authorize($legacyPlan, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($legacyOp))->toBeTrue();
    $legacyReceipt = app(RequestLedger::class)->capture(
        $requests->get($legacyOp->physicalCallId),
        429,
        '{"error":{"code":"insufficient_quota","type":"insufficient_quota","message":"Quota exceeded"}}',
    );
    $acc1 = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $openAi->id,
        'label' => 'Astra2 Shared Budget 1',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'astra2-shared-budget',
        'billing_group_id' => 'astra2-oai-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    $acc2 = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $openAi->id,
        'label' => 'Astra2 Shared Budget 2',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'astra2-shared-budget',
        'billing_group_id' => 'astra2-oai-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    // New unpinned call with two accounts sharing budget_account_id is rejected at authorize time.
    $ambigPlan = wave3Plan('astra2-new-ambig', 'astra2-shared-budget', 'openai');
    expect(fn () => DB::transaction(fn () => $requests->authorize($ambigPlan, LedgerFixtures::uuid()->value, 1, $period)))
        ->toThrow(OperationDenied::class, 'ambiguous_catalog_account');
    $resolver = app(SmartTargetResolver::class);
    $resolver->handleBilledErrorReceipt($legacyReceipt);
    expect($acc1->fresh()->status)->toBe('active')
        ->and($acc2->fresh()->status)->toBe('active');

    // Pinned catalogAccountId = $acc2->id -> pauses ONLY $acc2, leaving $acc1 active!
    $pinnedCtx = new PinnedLlmContext('openai', 'astra2-shared-budget', 'v1', 'gpt-6.1-terra', 'policy/1', [], [], catalogAccountId: $acc2->id);
    $pinnedPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'astra2-pinned-r'), hash('sha256', 'astra2-pinned-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $pinnedCtx,
        FinancialFixtures::pricing(),
        'corr-astra2-pinned',
    );
    $pinnedOp = DB::transaction(fn () => $requests->authorize($pinnedPlan, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($pinnedOp))->toBeTrue();
    $pinnedReceipt = app(RequestLedger::class)->capture(
        $requests->get($pinnedOp->physicalCallId),
        429,
        '{"error":{"code":"insufficient_quota","type":"insufficient_quota","message":"Quota exceeded"}}',
    );
    $resolver->handleBilledErrorReceipt($pinnedReceipt);
    expect($acc2->fresh()->status)->toBe('balance_exhausted')
        ->and($acc1->fresh()->status)->toBe('active');

    // 2. Post-claim top-up on billing_group peer skips stale 402 balance recovery,
    //    but NEVER skips 401 auth_expired!
    $gemA = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $gemini->id,
        'label' => 'Astra2 Gem TopUp A',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'astra2-gem-tu-a',
        'billing_group_id' => 'astra2-gem-tu-grp',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    $gemB = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $gemini->id,
        'label' => 'Astra2 Gem TopUp B',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'astra2-gem-tu-b',
        'billing_group_id' => 'astra2-gem-tu-grp',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'max_concurrency' => 4,
    ]);
    $finance->configureAccount('astra2-gem-tu-a', 'USD', 1, null, 'test', 'astra2 #3 gem a');
    $gemPeriod = $finance->openPeriod('astra2-gem-tu-a', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

    $gemCtx = new PinnedLlmContext('gemini', 'astra2-gem-tu-a', 'v1', 'gemini-4-neon', 'policy/1', [], [], catalogAccountId: $gemA->id);
    $gemPlan402 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'astra2-g402-r'), hash('sha256', 'astra2-g402-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $gemCtx,
        FinancialFixtures::pricing(),
        'corr-astra2-g402',
    );
    $gemOp402 = DB::transaction(fn () => $requests->authorize($gemPlan402, LedgerFixtures::uuid()->value, 1, $gemPeriod));
    expect(FinancialFixtures::claim($gemOp402))->toBeTrue();
    $gemReceipt402 = app(RequestLedger::class)->capture(
        $requests->get($gemOp402->physicalCallId),
        402,
        '{"error":{"code":402,"message":"Prepay balance depleted"}}',
    );

    $gemPlan401 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'astra2-g401-r'), hash('sha256', 'astra2-g401-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $gemCtx,
        FinancialFixtures::pricing(),
        'corr-astra2-g401',
    );
    $gemOp401 = DB::transaction(fn () => $requests->authorize($gemPlan401, LedgerFixtures::uuid()->value, 1, $gemPeriod));
    expect(FinancialFixtures::claim($gemOp401))->toBeTrue();
    $gemReceipt401 = app(RequestLedger::class)->capture(
        $requests->get($gemOp401->physicalCallId),
        401,
        '{"error":{"code":401,"status":"UNAUTHENTICATED","message":"API key expired"}}',
    );

    // Top up peer $gemB AFTER both calls were claimed (clock_timestamp() occurred_at > send_claimed_at).
    $submissionId = (string) Str::uuid7();
    app(RecordAccountTopUpAction::class)->executeUsd($gemB->id, '25.00', 'operator@agelto.test', 'Group top-up', $submissionId);

    // Stale 402 is skipped (both remain active), while 401 MUST still transition $gemA to auth_expired!
    $resolver->handleBilledErrorReceipt($gemReceipt402);
    expect($gemA->fresh()->status)->toBe('active')
        ->and($gemB->fresh()->status)->toBe('active');

    $resolver->handleBilledErrorReceipt($gemReceipt401);
    expect($gemA->fresh()->status)->toBe('auth_expired')
        ->and($gemB->fresh()->status)->toBe('active');
});

test('CallerExecutionPort проверяет связку Screening, а RuntimeCaller сохраняет handler/configuration hold до AnalysisSendPolicy', function (): void {
    $server = new WireFixture;
    try {
        AgentHubFixtures::install($server);
        wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'astra2 #5 #6');
        $period = $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

        ScreeningRuntimeFixtures::bind();
        $authority = app(ProcessAuthoritySync::class);
        $authority->ensureBaseline();
        $authority->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);

        $pinnedLlm = new PinnedLlmContext('agenthub', 'agenthub-fixture', 'v1', 'fixture-model', 'policy/1', [
            'connection_id' => 'default',
            'failover_policy' => 'none',
            'billing_mode' => 'subscription_quota',
            'max_output_tokens' => 4096,
        ], ['enabled' => false]);
        $screenWindow = AiFixtures::window(context: $pinnedLlm, sealPlan: false);
        $runId = $screenWindow->run->id;
        $recipeHash = $screenWindow->run->recipe->hash->hex;
        $screenWork = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(
            fn () => app(WorkStoreRepository::class)->storeWork(
                new StoreWorkData(
                    id: $screenWork,
                    input: new ScreeningInput($screenWindow->run->documentVersionId, $screenWindow->run->representationHash, $screenWindow->run->recipe->hash),
                    inputRevision: $screenWindow->run->expectedAnalysisGeneration,
                    intentId: null,
                    cohortKey: 'manual',
                    platformId: null,
                    originRunId: null,
                    priority: 100,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                ),
            ),
        );
        $screenLease = FinalizeFixtures::running($screenWork);
        $execution = app(ExecutionContextFactory::class)->open($screenLease);
        $screenPlan = new ProviderOperationPlan(
            new RequestIdentity($recipeHash, $screenLease->inputHash->hex, OperationPurpose::Generate, 0, $runId->value),
            $pinnedLlm,
            FinancialFixtures::zeroPricing(),
            $screenWork->value->value,
        );
        $screenOp = DB::transaction(fn () => app(RequestRepository::class)->authorize($screenPlan, $screenLease->attemptId->value, $screenLease->generation, $period));
        expect(FinancialFixtures::claim($screenOp))->toBeTrue();
        DB::transaction(fn () => app(AnalysisRequestRepository::class)->linkLocked($screenLease, $runId, $screenOp, ProcessUuid::random()));
        app(AsyncOperationRepository::class)->create($screenOp->physicalCallId, 'default', hash('sha256', 'req-astra2-5'), null, 600);
        $jobUuid = AgentHubFixtures::JOB;
        app(AsyncOperationRepository::class)->observe($screenOp->physicalCallId, new AsyncOperationAck($jobUuid, AsyncOperationStatus::Running), 202, 1);
        AgentHubFixtures::tickRemote($screenOp->physicalCallId);

        // #5: Direct CallerOutbound call for Screening lease targeting a DIFFERENT job UUID is rejected at CallerExecutionPort!
        $targetId = DB::table('prc_source_targets')->where('provider_key', 'agenthub')->soleValue('id');
        $conn = AgeltoAgentHubConnection::configured('default');
        $wrongJobPlan = new OutboundRequestPlan(
            ProcessUuid::random(),
            new ProcessUuid((string) $targetId),
            'GET',
            new SafeUrl($conn->origin.'/v1/jobs/11111111-2222-4333-8444-555555555555'),
            AgentHubNetwork::profile($conn),
            TrafficClass::Provider,
            IdempotencyClass::ReadOnly,
            null,
            1,
        );
        $wrongJobOutcome = app(CallerOutbound::class)->execute(
            $wrongJobPlan,
            $execution,
            new CallerGate(app(ProfileResolver::class)->profile(provider: true)),
            new UrlPolicy([CanonicalOrigin::fromUrl($conn->origin)]),
            new TransferBudget(8_388_608, 8_388_608),
            new HttpRequestPayload(['Authorization' => 'Bearer '.$conn->credential()]),
        );
        expect($wrongJobOutcome)->toBeInstanceOf(TransportBlocked::class)
            ->and($wrongJobOutcome->reason)->toBe(NetworkBlockedReason::OwnerLost);

        // #6: Handler hold on StageCode::Screening propagates through RuntimeCaller -> CallerOutbound -> AnalysisSendPolicy as HandlerHold (NOT LeaseLost)!
        $holdIncident = LedgerFixtures::uuid()->value;
        DB::insert(
            "INSERT INTO prc_process_incidents (id, fingerprint, scope_key, kind, state, first_seen_at, last_seen_at, evidence, evidence_schema_version)
             VALUES (?, decode(?, 'hex'), ?, 'handler_hold', 'open', clock_timestamp(), clock_timestamp(), '{}', 1)",
            [$holdIncident, LedgerFixtures::hash('hold:'.$holdIncident)->hex, 'handler:'.StageCode::Screening->value],
        );
        DB::update(
            "UPDATE prc_process_handler_holds SET state = 'held', version = version + 1, fault_signature = decode(?, 'hex'), incident_id = ?, held_at = clock_timestamp() WHERE stage = ? AND handler_version = ?",
            [LedgerFixtures::hash('sig:'.$holdIncident)->hex, $holdIncident, StageCode::Screening->value, $screenLease->handlerVersion],
        );
        try {
            $polling = app(AgentHubPolling::class);
            $call = app(RequestRepository::class)->get($screenOp->physicalCallId);
            $policy = app(AnalysisSendPolicy::class);
            $checkpoint = new class implements StageCheckpoint
            {
                public function stage(): StageCode
                {
                    return StageCode::Screening;
                }
            };

            try {
                $polling->poll($execution, $conn, $call, app(AnalysisRepository::class)->getRun($runId));
                test()->fail('Expected OutboundUnavailable(ConfigurationHold) to propagate.');
            } catch (OutboundUnavailable $caught) {
                $mapped = $policy->fromFailure($caught, $checkpoint);
                expect($mapped)->toBeInstanceOf(StageBlocked::class)
                    ->and($mapped->reason)->toBe(BlockedReason::HandlerHold);
            }
        } finally {
            DB::table('prc_process_handler_holds')->where('stage', StageCode::Screening->value)->update(['state' => 'healthy']);
        }
    } finally {
        $server->stop();
    }
});

test('recovery_expired работает для UNKNOWN_OUTCOME и cancelled work, а CancelWork с BilledError чистит checkpoint в той же tx', function (): void {
    $server = new WireFixture;
    try {
        AgentHubFixtures::install($server);
        wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'astra2 #7');
        $period = $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

        ScreeningRuntimeFixtures::bind();
        $authority = app(ProcessAuthoritySync::class);
        $authority->ensureBaseline();
        $authority->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);

        $pinnedLlm = new PinnedLlmContext('agenthub', 'agenthub-fixture', 'v1', 'fixture-model', 'policy/1', [
            'connection_id' => 'default',
            'failover_policy' => 'none',
            'billing_mode' => 'subscription_quota',
            'max_output_tokens' => 4096,
        ], ['enabled' => false]);

        $createClaimedAsyncWork = static function (string $suffix) use ($pinnedLlm, $period): array {
            $win = AiFixtures::window(context: $pinnedLlm, sealPlan: false);
            $runId = $win->run->id;
            $work = new WorkId(LedgerFixtures::uuid());
            app(ProcessTransaction::class)->run(
                fn () => app(WorkStoreRepository::class)->storeWork(
                    new StoreWorkData(
                        id: $work,
                        input: new ScreeningInput($win->run->documentVersionId, $win->run->representationHash, $win->run->recipe->hash),
                        inputRevision: $win->run->expectedAnalysisGeneration,
                        intentId: null,
                        cohortKey: 'manual',
                        platformId: null,
                        originRunId: null,
                        priority: 100,
                        eventId: LedgerFixtures::uuid(),
                        projectionMessageId: LedgerFixtures::uuid(),
                    ),
                ),
            );
            $lease = FinalizeFixtures::running($work);
            $plan = new ProviderOperationPlan(
                new RequestIdentity($win->run->recipe->hash->hex, $lease->inputHash->hex, OperationPurpose::Generate, 0, $runId->value),
                $pinnedLlm,
                FinancialFixtures::zeroPricing(),
                $work->value->value,
            );
            $op = DB::transaction(fn () => app(RequestRepository::class)->authorize($plan, $lease->attemptId->value, $lease->generation, $period));
            expect(FinancialFixtures::claim($op))->toBeTrue();
            DB::transaction(fn () => app(AnalysisRequestRepository::class)->linkLocked($lease, $runId, $op, ProcessUuid::random()));
            app(AsyncOperationRepository::class)->create($op->physicalCallId, 'default', hash('sha256', 'req-'.$suffix), null, 600);

            return [$work, $lease, $op];
        };

        $reconciler = app(RecoveryReconciler::class);
        $reconciler->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));

        // #7a: Blocked work with UNKNOWN_OUTCOME receipt AND recovery_expired = true defers 24h instead of 30s loop!
        [$workUnknown, , $opUnknown] = $createClaimedAsyncWork('unk');
        $callUnknown = app(RequestRepository::class)->get($opUnknown->physicalCallId);
        $unknownEnvelope = json_encode([
            'failover_policy' => 'none',
            'receipt' => json_encode([
                'schema_version' => '1.0',
                'job_id' => AgentHubFixtures::JOB,
                'idempotency_key' => $opUnknown->physicalCallId,
                'request_sha256' => hash('sha256', 'req-unk'),
                'status' => 'UNKNOWN_OUTCOME',
                'requested_model' => 'fixture-model',
                'billing_mode' => 'subscription_quota',
                'failover_policy' => 'none',
                'cost_confirmed' => false,
                'attempts' => [],
            ], JSON_THROW_ON_ERROR),
            'result' => null,
        ], JSON_THROW_ON_ERROR);
        app(ReceiptStore::class)->put($callUnknown, 200, $unknownEnvelope);
        DB::table('llm_async_operations')->where('physical_call_id', $opUnknown->physicalCallId)->update([
            'deadline_at' => DB::raw("clock_timestamp() - interval '10 seconds'"),
            'created_at' => DB::raw("clock_timestamp() - interval '30 hours'"),
        ]);
        FinalizeFixtures::expire($workUnknown);
        expect($reconciler->recoverExpiredRunning())->toBe(1);
        DB::table('prc_process_work')->where('id', $workUnknown->value->value)->update([
            'provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        $reconciler->recoverBlockedProvider();
        expect(DB::table('prc_process_work')->where('id', $workUnknown->value->value)->whereRaw("provider_recovery_due_at > clock_timestamp() + interval '23 hours'")->exists())->toBeTrue();

        // #7b: Cancelled work with recovery_expired = true stops being re-locked by cancelledProvider() while retaining reservation!
        [$workCancelled, , $opCancelled] = $createClaimedAsyncWork('can-exp');
        FinalizeFixtures::expire($workCancelled);
        expect($reconciler->recoverExpiredRunning())->toBe(1);
        app(CancelWork::class)->execute($workCancelled, 'cancel expired async');
        DB::table('llm_async_operations')->where('physical_call_id', $opCancelled->physicalCallId)->update([
            'deadline_at' => DB::raw("clock_timestamp() - interval '10 seconds'"),
            'created_at' => DB::raw("clock_timestamp() - interval '30 hours'"),
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        $reconciler->recoverBlockedProvider();
        expect(app(RecoveryQueryRepository::class)->cancelledProvider(50))
            ->not->toContain($workCancelled)
            ->and(DB::table('llm_budget_reservations')->where('id', $opCancelled->reservationId)->soleValue('state'))->toBe('reserved');

        // #7c: CancelWork settling a BilledError receipt consumes active linkage AND clears checkpoint in the SAME tx!
        [$workBilledCancel, , $opBilledCancel] = $createClaimedAsyncWork('can-billed');
        FinalizeFixtures::expire($workBilledCancel);
        expect($reconciler->recoverExpiredRunning())->toBe(1);
        $callBilled = app(RequestRepository::class)->get($opBilledCancel->physicalCallId);
        $billedEnvelope = json_encode([
            'failover_policy' => 'none',
            'receipt' => json_encode([
                'schema_version' => '1.0',
                'job_id' => AgentHubFixtures::JOB,
                'idempotency_key' => $opBilledCancel->physicalCallId,
                'request_sha256' => hash('sha256', 'req-can-billed'),
                'status' => 'FAILED',
                'requested_model' => 'fixture-model',
                'actual_account_id' => AgentHubFixtures::ACCOUNT,
                'billing_mode' => 'subscription_quota',
                'failover_policy' => 'none',
                'cost_confirmed' => true,
                'total_cost_usd' => '0.00000000',
                'attempts' => [['attempt_id' => 'a1', 'account_id' => AgentHubFixtures::ACCOUNT, 'status' => 'FAILED', 'http_status' => 500, 'cost_usd' => '0.00000000']],
            ], JSON_THROW_ON_ERROR),
            'result' => null,
        ], JSON_THROW_ON_ERROR);
        app(ReceiptStore::class)->put($callBilled, 200, $billedEnvelope);
        app(CancelWork::class)->execute($workBilledCancel, 'cancel with billed error');
        expect(DB::table('prc_process_work')->where('id', $workBilledCancel->value->value)->soleValue('checkpoint'))->toBeNull()
            ->and(DB::table('prc_analysis_llm_requests')->where('work_id', $workBilledCancel->value->value)->where('recovery_active', true)->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('non-USD (RUB) unknown-экспозиция нормализуется к USD по usd_to_rub_rate в admission и алертах', function (): void {
    $settings = app(BudgetAndLimitsSettings::class);
    $settings->unknown_exposure_cap_usd = '5.00';
    $settings->usd_to_rub_rate = 100.0;
    $settings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    wave3EnsureProvider('openai', 'openai', 'https://api.openai.com');
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);
    $finance->configureAccount('astra2-rub-acc', 'RUB', 10, null, 'test', 'astra2 #8 rub');
    $period = $finance->openPeriod('astra2-rub-acc', 'RUB', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10000.00');

    // 100 RUB unknown exposure = $1.00 USD < $5.00 cap -> MUST allow admission & MUST NOT alert!
    $plan1 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r-rub-1'), hash('sha256', 'i-rub-1'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        new PinnedLlmContext('openai', 'astra2-rub-acc', 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
        new PricingSnapshot('RUB', 'v1', OperationPurpose::Generate, 1000, 1000, 0, true, 1_000_000, 1_000_000, 0, 100_000_000, 0, 0, 0, 'ev', '2099-01-01T00:00:00Z'),
        'corr-rub-1',
    );
    $op1 = DB::transaction(fn () => $requests->authorize($plan1, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($op1))->toBeTrue();
    DB::transaction(fn () => $requests->interruptLocked($requests->get($op1->physicalCallId)));

    $captured = [];
    $alerts = new class($captured) implements LlmAlertNotifier
    {
        /** @param list<array{key: string, details: string}> $alerts */
        public function __construct(public array &$alerts) {}

        public function notifyBillingGroupPaused(string $billingGroupId, array $affectedLabels, string $reason): void {}

        public function notifyBillingGroupRecovered(string $billingGroupId, array $recoveredLabels, string $topUpUsd, string $actor): void {}

        public function notifyTopUpRecorded(string $accountLabel, string $topUpUsd, string $actor, string $currentStatus): void {}

        public function notifyAllRoutesExhausted(array $accountSummaries, int $pendingDocuments, ?CarbonImmutable $nextRetryAt): void {}

        public function notifyAllRoutesRecovered(string $accountLabel, string $modelKey, bool $force = false): void {}

        public function notifySpendGuardPaused(string $dedupKey, string $title, string $details): void
        {
            $this->alerts[] = ['key' => $dedupKey, 'details' => $details];
        }

        public function notifyLowBalance(string $accountId, string $accountLabel, string $remainingUsd, bool $critical): void {}

        public function notifyQuotaWarning(string $accountId, string $accountLabel, string $quotaGroup, float $usedFraction, ?CarbonImmutable $resetsAt): void {}

        public function notifyBillingDriftWarning(string $accountId, string $accountLabel, string $driftPct, string $ledgerUsd, string $providerUsd): void {}
    };

    $sync = new ProviderBillingSyncService(
        app(OpenAiCostsClient::class),
        app(LlmAccountRepository::class),
        app(AccountSpendWindowReader::class),
        app(RoutingSettingsProvider::class),
        $alerts,
    );
    $sync->runSpendGuard();
    expect($captured)->toBeEmpty();

    // Add 500 RUB unknown exposure -> total 600 RUB = $6.00 USD >= $5.00 cap!
    $plan2 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r-rub-2'), hash('sha256', 'i-rub-2'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        new PinnedLlmContext('openai', 'astra2-rub-acc', 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
        new PricingSnapshot('RUB', 'v1', OperationPurpose::Generate, 1000, 1000, 0, true, 1_000_000, 1_000_000, 0, 500_000_000, 0, 0, 0, 'ev', '2099-01-01T00:00:00Z'),
        'corr-rub-2',
    );
    $op2 = DB::transaction(fn () => $requests->authorize($plan2, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($op2))->toBeTrue();
    DB::transaction(fn () => $requests->interruptLocked($requests->get($op2->physicalCallId)));

    // Admission now rejects with account_unknown_hold AND alert displays 600.00 RUB ($6.00), NOT $600.00!
    $plan3 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r-rub-3'), hash('sha256', 'i-rub-3'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        new PinnedLlmContext('openai', 'astra2-rub-acc', 'v1', 'gpt-6.1-terra', 'policy/1', [], []),
        new PricingSnapshot('RUB', 'v1', OperationPurpose::Generate, 1000, 1000, 0, true, 1_000_000, 1_000_000, 0, 1_000_000, 0, 0, 0, 'ev', '2099-01-01T00:00:00Z'),
        'corr-rub-3',
    );
    expect(fn () => DB::transaction(fn () => $requests->authorize($plan3, LedgerFixtures::uuid()->value, 1, $period)))
        ->toThrow(OperationDenied::class, 'account_unknown_hold');

    $sync->runSpendGuard();
    expect($captured)->toHaveCount(1)
        ->and($captured[0]['key'])->toBe('unknown_exposure_cap_exceeded:astra2-rub-acc:RUB')
        ->and($captured[0]['details'])->toContain('600.00 RUB ($6.0000)')
        ->and($captured[0]['details'])->not->toContain('$600.00');
});

test('AgentHub unknown recovery использует отдельный счётчик recovery_attempts (<=30s после 25 poll_attempts) и диагностирует подпричины', function (): void {
    $server = new WireFixture;
    try {
        AgentHubFixtures::install($server);
        config(['llm.agenthub.connections.default.poll_interval_seconds' => 30]);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'unknown backoff regression');
        $period = $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $pinnedLlm = new PinnedLlmContext('agenthub', 'agenthub-fixture', 'v1', 'fixture-model', 'policy/1', [
            'connection_id' => 'default',
            'failover_policy' => 'none',
            'billing_mode' => 'subscription_quota',
            'max_output_tokens' => 4096,
        ], ['enabled' => false]);
        $window = AiFixtures::window(context: $pinnedLlm, sealPlan: false);
        $requests = app(RequestRepository::class);
        $asyncRepo = app(AsyncOperationRepository::class);
        $async = app(AgentHubAsyncGeneration::class);
        $callStates = app(PipelineRunStateRepository::class);

        $plan = new ProviderOperationPlan(
            new RequestIdentity($window->run->recipe->hash->hex, hash('sha256', 'unknown-backoff-in'), OperationPurpose::Generate, 0, $window->run->id->value),
            $pinnedLlm,
            FinancialFixtures::zeroPricing(),
            'unknown-backoff-work',
        );
        $authorized = DB::transaction(fn () => $requests->authorize($plan, LedgerFixtures::uuid()->value, 1, $period));
        expect(FinancialFixtures::claim($authorized))->toBeTrue();
        $physical = $authorized->physicalCallId;
        $jobId = '95000000-0000-4000-8000-000000000001';
        $reqHash = hash('sha256', 'unknown-backoff-req');

        $asyncRepo->create($physical, 'default', $reqHash, null, 1260);
        $callStates->putCallInteraction($physical, json_encode(['reference_file_ids' => ['22222222-2222-4222-8222-222222222222']], JSON_THROW_ON_ERROR));
        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
            'remote_job_id' => $jobId,
            'remote_status' => 'running',
            'poll_attempts' => 25,
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);

        // Hub still running -> 404 /receipt on recovery probe.
        $server->respond('/v1/jobs/'.$jobId.'/receipt', '{}', 404);
        $call = $requests->get($physical);
        $opRow = $asyncRepo->get($physical);
        expect($async->recoverRemoteReceipt($call, $opRow, recoverResult: false))->toBeNull();

        // First recovery attempt MUST schedule short delay (15s +/- 20% = 12..18s <= 30s), NOT 3600s despite poll_attempts = 25!
        $secsUntilNextPoll = (float) DB::scalar('SELECT extract(epoch FROM (next_poll_at - clock_timestamp())) FROM llm_async_operations WHERE physical_call_id = ?', [$physical]);
        expect($secsUntilNextPoll)->toBeGreaterThan(5.0)
            ->and($secsUntilNextPoll)->toBeLessThanOrEqual(30.0);

        $savedState = json_decode((string) $callStates->getCallInteraction($physical), true, flags: JSON_THROW_ON_ERROR);
        expect($savedState['recovery_attempts'] ?? null)->toBe(1)
            ->and($savedState['reference_file_ids'] ?? null)->toBe(['22222222-2222-4222-8222-222222222222']);

        // Second recovery attempt scales gently (~30s +/- 20% <= 45s).
        AgentHubFixtures::tickRemote($physical);
        expect($async->recoverRemoteReceipt($call, $asyncRepo->get($physical), recoverResult: false))->toBeNull();
        $secsSecondPoll = (float) DB::scalar('SELECT extract(epoch FROM (next_poll_at - clock_timestamp())) FROM llm_async_operations WHERE physical_call_id = ?', [$physical]);
        expect($secsSecondPoll)->toBeGreaterThan(18.0)
            ->and($secsSecondPoll)->toBeLessThanOrEqual(45.0);

        // Verify explicit diagnostic sub-reason classification for poll() timeout cases:
        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update(['remote_job_id' => null, 'last_error_code' => 'registration_pending']);
        expect(AgentHubPolling::classifyUnknownSubReason($asyncRepo->get($physical)))->toBe('registration_pending');

        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update(['remote_job_id' => $jobId, 'remote_status' => 'running', 'last_error_code' => null]);
        expect(AgentHubPolling::classifyUnknownSubReason($asyncRepo->get($physical)))->toBe('execution_timeout');

        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update(['remote_status' => 'completed', 'last_error_code' => 'terminal_receipt_unavailable', 'terminal_receipt_body' => null]);
        expect(AgentHubPolling::classifyUnknownSubReason($asyncRepo->get($physical)))->toBe('receipt_unavailable');

        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update(['remote_status' => 'completed', 'last_error_code' => 'result_unavailable', 'terminal_receipt_body' => '{}']);
        expect(AgentHubPolling::classifyUnknownSubReason($asyncRepo->get($physical)))->toBe('result_unavailable');
    } finally {
        $server->stop();
    }
});
