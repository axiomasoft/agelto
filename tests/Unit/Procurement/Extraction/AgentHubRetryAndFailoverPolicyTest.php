<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\LlmPresentation;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorCode;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;

pest()->group('analysis-execution', 'provider-and-worker-recovery');

function makeTerminalReceiptEnvelope(
    string $status,
    string $billingMode = 'subscription_quota',
    string $executionVia = 'agenthub_cli',
    string $totalCostUsd = '0.000000',
    ?string $attemptErrorCode = null,
    ?string $rootErrorCode = null,
    ?int $attemptHttpStatus = null,
    ?string $result = null,
    ?string $resultSha256 = null,
): string {
    $attempt = [
        'attempt_id' => '00000000-0000-4000-8000-000000000010',
        'account_id' => '11111111-1111-4111-8111-111111111111',
        'cost_usd' => $totalCostUsd,
        'status' => $status,
    ];
    if ($attemptErrorCode !== null) {
        $attempt['error_code'] = $attemptErrorCode;
    }
    if ($attemptHttpStatus !== null) {
        $attempt['http_status'] = $attemptHttpStatus;
    }

    $receipt = [
        'schema_version' => '1.0',
        'job_id' => '99999999-8888-4777-8666-555555555555',
        'idempotency_key' => '00000000-0000-4000-8000-000000000001',
        'request_sha256' => str_repeat('a', 64),
        'status' => $status,
        'actual_account_id' => '11111111-1111-4111-8111-111111111111',
        'provider' => 'agy',
        'requested_model' => 'gemini-4-hydrogen',
        'requested_effort' => 'high',
        'reported_model' => 'gemini-4-hydrogen',
        'cost_confirmed' => true,
        'total_cost_usd' => $totalCostUsd,
        'billing_mode' => $billingMode,
        'execution_via' => $executionVia,
        'failover_policy' => 'none',
        'attempts' => [$attempt],
    ];
    if ($rootErrorCode !== null) {
        $receipt['error_code'] = $rootErrorCode;
    }
    if ($resultSha256 !== null) {
        $receipt['result_sha256'] = $resultSha256;
    }

    return CanonicalJson::encode([
        'receipt' => CanonicalJson::encode($receipt),
        'result' => $result,
        'failover_policy' => 'none',
        'execution_via' => $executionVia,
    ]);
}

function makeVerifiedAgentHubReceipt(
    int $status,
    string $body,
    ReceiptOutcome $outcome,
    string $billingMode = 'subscription_quota',
    string $executionVia = 'agenthub_cli',
): VerifiedReceipt {
    $context = new PinnedLlmContext(
        provider: 'agenthub',
        account: 'agy-sub-1',
        apiVersion: 'v1',
        model: 'gemini-4-hydrogen',
        routePolicyVersion: 'smart/1',
        options: [
            'billing_mode' => $billingMode,
            'execution_via' => $executionVia,
            'remote_provider' => 'agy',
            'remote_account_id' => '11111111-1111-4111-8111-111111111111',
            'failover_policy' => 'none',
        ],
        thinking: ['effort' => 'high'],
        billingMode: $billingMode,
        billingTier: 'subscription_pro',
    );
    $assessment = new ReceiptAssessment($outcome, '0', 'agenthub/1:'.$billingMode);
    $auth = new AuthorizedProviderOperation(
        logicalRequestId: '00000000-0000-4000-8000-000000000003',
        physicalCallId: '00000000-0000-4000-8000-000000000001',
        requestEpoch: 1,
        sendAuthorizationToken: '00000000-0000-4000-8000-000000000005',
        ownerAttemptId: '00000000-0000-4000-8000-000000000004',
        ownerWorkGeneration: 1,
        reservationId: '00000000-0000-4000-8000-000000000006',
    );
    $call = new ProviderCall(
        authorization: $auth,
        purpose: OperationPurpose::Generate,
        recipeHash: str_repeat('b', 64),
        inputHash: str_repeat('c', 64),
        context: $context,
        currency: 'USD',
        periodId: '00000000-0000-4000-8000-000000000007',
        upperBound: '0',
        requestState: 'failed_known',
        claimed: true,
        receiptId: '00000000-0000-4000-8000-000000000008',
        receiptDisk: 'local',
        receiptUploadKey: 'receipts/fixture.json',
        receiptHash: hash('sha256', $body),
        outcome: $outcome === ReceiptOutcome::NonbillableRetry ? 'known_retryable_nonbillable' : 'billed_error',
        recordedAssessment: $assessment,
    );

    return new VerifiedReceipt(
        call: $call,
        hash: hash('sha256', $body),
        status: $status,
        body: $body,
        assessment: $assessment,
    );
}

test('AgentHubReceiptPolicy классифицирует timeout и provider_error на subscription_quota/agenthub_cli как NonbillableRetry', function (string $errorCode): void {
    $policy = new AgentHubReceiptPolicy(static fn (): bool => false);
    $body = makeTerminalReceiptEnvelope(
        status: 'FAILED',
        billingMode: 'subscription_quota',
        executionVia: 'agenthub_cli',
        totalCostUsd: '0.000000',
        attemptErrorCode: $errorCode,
    );

    $assessment = $policy->assess(OperationPurpose::Generate, 200, $body, ['Retry-After' => '12']);

    expect($assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($assessment->cost)->toBe('0.00000000')
        ->and($assessment->retryAfterSeconds)->toBe(12);
})->with([
    'timeout',
    'gateway_timeout',
    'print_timeout',
    'provider_error',
    'service_unavailable',
    'upstream_error',
    'upstream_unavailable',
    'pool_busy',
    'route_unavailable',
    'no_eligible_route',
    'node_unavailable',
    'rate_limit_exceeded',
]);

test('AgentHubReceiptPolicy сохраняет BilledError для ingest_invalid_input, VALIDATION_FAILED, повреждённого digest и metered_api', function (): void {
    $policy = new AgentHubReceiptPolicy(static fn (): bool => false);

    $invalidInput = makeTerminalReceiptEnvelope('FAILED', 'subscription_quota', 'agenthub_cli', '0.000000', 'ingest_invalid_input');
    expect($policy->assess(OperationPurpose::Generate, 200, $invalidInput)->outcome)->toBe(ReceiptOutcome::BilledError);

    $validationFailed = makeTerminalReceiptEnvelope('VALIDATION_FAILED', 'subscription_quota', 'agenthub_cli', '0.000000', 'validation_failed');
    expect($policy->assess(OperationPurpose::Generate, 200, $validationFailed)->outcome)->toBe(ReceiptOutcome::BilledError);

    $badDigest = makeTerminalReceiptEnvelope('COMPLETED', 'subscription_quota', 'agenthub_cli', '0.000000', result: '{}', resultSha256: str_repeat('0', 64));
    expect($policy->assess(OperationPurpose::Generate, 200, $badDigest)->outcome)->toBe(ReceiptOutcome::BilledError);

    $meteredTimeout = makeTerminalReceiptEnvelope('FAILED', 'metered_api', 'agenthub_api', '0.000000', 'timeout');
    expect($policy->assess(OperationPurpose::Generate, 200, $meteredTimeout)->outcome)->toBe(ReceiptOutcome::BilledError);

    $meteredPaid = makeTerminalReceiptEnvelope('FAILED', 'metered_api', 'agenthub_api', '0.050000', 'provider_error');
    expect($policy->assess(OperationPurpose::Generate, 200, $meteredPaid)->outcome)->toBe(ReceiptOutcome::BilledError);
});

test('AgentHubReceiptPolicy::assess и classifyHttpError корректно обрабатывают 503/429 submit rejections и коды ошибок', function (): void {
    $policy = new AgentHubReceiptPolicy(static fn (): bool => false);

    $submit503 = '{"error":{"code":"provider_error","message":"Temporary CLI crash"}}';
    expect($policy->assess(OperationPurpose::Generate, 503, $submit503, ['Retry-After' => '7'])->outcome)
        ->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($policy->assess(OperationPurpose::Generate, 503, $submit503, ['Retry-After' => '7'])->retryAfterSeconds)
        ->toBe(7);

    $submit422 = '{"error":{"code":"ingest_invalid_input","message":"Corrupt PDF"}}';
    expect($policy->assess(OperationPurpose::Generate, 422, $submit422)->outcome)
        ->toBe(ReceiptOutcome::BilledError);

    $providerErr = $policy->classifyHttpError(503, $submit503);
    expect($providerErr->kind)->toBe(ProviderErrorKind::ServiceUnavailable)
        ->and($providerErr->errorCode)->toBe(ProviderErrorCode::ServiceUnavailable);

    $timeoutErr = $policy->classifyHttpError(504, '{"error_code":"timeout"}');
    expect($timeoutErr->kind)->toBe(ProviderErrorKind::Timeout)
        ->and($timeoutErr->errorCode)->toBe(ProviderErrorCode::Timeout);

    $clientRejected = $policy->classifyHttpError(422, $submit422);
    expect($clientRejected->kind)->toBe(ProviderErrorKind::ClientRejected);
});

test('AgentHubReceiptPolicy::extractHubErrorCode берет последний непустой error_code из attempts и фолбэчит на корень', function (): void {
    $nested = CanonicalJson::encode([
        'receipt' => CanonicalJson::encode([
            'error_code' => 'fallback_error',
            'attempts' => [
                ['attempt_id' => 'a1', 'error_code' => 'timeout'],
                ['attempt_id' => 'a2', 'error_code' => 'provider_error'],
            ],
        ]),
    ]);

    expect(AgentHubReceiptPolicy::extractHubErrorCode($nested))->toBe('provider_error')
        ->and(AgentHubReceiptPolicy::extractHubErrorCode('{"error":{"code":"ingest_invalid_input"}}'))->toBe('ingest_invalid_input')
        ->and(AgentHubReceiptPolicy::extractHubErrorCode('not-json'))->toBeNull();
});

test('AgentHubAsyncGeneration нормализует probe envelope, проверяет подписочный бюджет в 3 попытки и причины блокировки', function (): void {
    $timeoutReceipt = makeTerminalReceiptEnvelope(
        status: 'FAILED',
        billingMode: 'subscription_quota',
        executionVia: 'agenthub_cli',
        totalCostUsd: '0.000000',
        attemptErrorCode: 'timeout',
        attemptHttpStatus: 504,
    );

    // Для subscription CLI таймаут переводится в 503 service_unavailable чтобы SmartTargetResolver применил cooldown + failover.
    $probeTimeoutSub = AgentHubAsyncGeneration::resolveFailureProbeEnvelope(
        receiptStatus: 200,
        receiptBody: $timeoutReceipt,
        treatTimeoutAsServiceUnavailable: true,
    );
    expect($probeTimeoutSub)->not->toBeNull()
        ->and($probeTimeoutSub['http_status'])->toBe(503)
        ->and($probeTimeoutSub['hub_error_code'])->toBe('timeout')
        ->and((new AgentHubReceiptPolicy)->classifyHttpError($probeTimeoutSub['http_status'], $probeTimeoutSub['body'])->kind)
        ->toBe(ProviderErrorKind::ServiceUnavailable);

    // Когда http_status уже указан в попытке provider_error, error_code не теряется в теле.
    $providerErrReceipt = makeTerminalReceiptEnvelope(
        status: 'FAILED',
        billingMode: 'subscription_quota',
        executionVia: 'agenthub_cli',
        totalCostUsd: '0.000000',
        attemptErrorCode: 'provider_error',
        attemptHttpStatus: 500,
    );
    $probeProviderErr = AgentHubAsyncGeneration::resolveFailureProbeEnvelope(
        receiptStatus: 200,
        receiptBody: $providerErrReceipt,
        treatTimeoutAsServiceUnavailable: true,
    );
    expect($probeProviderErr)->not->toBeNull()
        ->and($probeProviderErr['http_status'])->toBe(500)
        ->and($probeProviderErr['hub_error_code'])->toBe('provider_error')
        ->and((new AgentHubReceiptPolicy)->classifyHttpError($probeProviderErr['http_status'], $probeProviderErr['body'])->kind)
        ->toBe(ProviderErrorKind::ServiceUnavailable);

    // Проверка подписочного CLI контекста и лимита попыток = 3.
    $subCtx = new PinnedLlmContext('agenthub', 'acc1', 'v1', 'gemini-4-hydrogen', 'smart/1', ['billing_mode' => 'subscription_quota'], ['effort' => 'high']);
    $cliCtx = new PinnedLlmContext('agenthub', 'acc2', 'v1', 'gpt-6.1-sol', 'smart/1', ['execution_via' => 'agenthub_cli'], ['effort' => 'high']);
    $meteredCtx = new PinnedLlmContext('agenthub', 'acc3', 'v1', 'gemini-4-neon', 'smart/1', ['billing_mode' => 'metered_api'], ['effort' => 'high'], billingMode: 'metered_api');

    expect(AgentHubAsyncGeneration::isSubscriptionCliContext($subCtx))->toBeTrue()
        ->and(AgentHubAsyncGeneration::isSubscriptionCliContext($cliCtx))->toBeTrue()
        ->and(AgentHubAsyncGeneration::isSubscriptionCliContext($meteredCtx))->toBeFalse()
        ->and(AgentHubAsyncGeneration::MAX_NONBILLABLE_RETRY_ATTEMPTS)->toBe(3)
        ->and(AgentHubAsyncGeneration::isRetryBudgetExhausted(1))->toBeFalse()
        ->and(AgentHubAsyncGeneration::isRetryBudgetExhausted(2))->toBeFalse()
        ->and(AgentHubAsyncGeneration::isRetryBudgetExhausted(3))->toBeTrue();

    // Проверка маппинга knownFailureReason() для ingest_invalid_input и прочих терминальных исходов.
    $generationRef = new ReflectionClass(AgentHubAsyncGeneration::class);
    /** @var AgentHubAsyncGeneration $generation */
    $generation = $generationRef->newInstanceWithoutConstructor();
    $codecProp = $generationRef->getProperty('codec');
    $codecProp->setAccessible(true);
    $codecProp->setValue($generation, new AgentHubWireCodec);

    $ingestReceipt = makeVerifiedAgentHubReceipt(
        200,
        makeTerminalReceiptEnvelope('FAILED', 'subscription_quota', 'agenthub_cli', '0.000000', 'ingest_invalid_input'),
        ReceiptOutcome::BilledError,
    );
    expect($generation->knownFailureReason($ingestReceipt))->toBe(BlockedReason::DocumentQuality);

    $validationReceipt = makeVerifiedAgentHubReceipt(
        200,
        makeTerminalReceiptEnvelope('VALIDATION_FAILED', 'subscription_quota', 'agenthub_cli', '0.000000', 'validation_failed'),
        ReceiptOutcome::BilledError,
    );
    expect($generation->knownFailureReason($validationReceipt))->toBe(BlockedReason::AiResponseInvalid);

    $policyReviewReceipt = makeVerifiedAgentHubReceipt(
        200,
        makeTerminalReceiptEnvelope('FAILED', 'subscription_quota', 'agenthub_cli', '0.000000', 'timeout'),
        ReceiptOutcome::NonbillableRetry,
    );
    expect($generation->knownFailureReason($policyReviewReceipt))->toBe(BlockedReason::PolicyReview);

    $submit422Receipt = makeVerifiedAgentHubReceipt(422, '{"error":{"code":"unsupported_parameter"}}', ReceiptOutcome::BilledError);
    expect($generation->knownFailureReason($submit422Receipt))->toBe(BlockedReason::InvalidRecipeConfiguration);
});

test('LlmFailure и LlmPresentation корректно отображают проблемные и структурные причины в админке', function (): void {
    expect(LlmFailure::fromOperationDeniedCode(BlockedReason::DocumentQuality->value))->toBe(LlmFailure::UploadInputRejected)
        ->and(LlmFailure::fromOperationDeniedCode(BlockedReason::InvalidRecipeConfiguration->value))->toBe(LlmFailure::Configuration)
        ->and(AdminPresentation::workReason(BlockedReason::DeferralLimit->value))->toBe('Исчерпан лимит отсрочек');

    $options = LlmPresentation::blockedReasonOptions();
    expect($options)->toHaveKeys([
        'policy_review',
        'ai_response_invalid',
        'provider_result_unknown',
        'invalid_recipe_configuration',
        'document_quality',
        'ingest_invalid_input',
        'failed_item',
        ...array_map(static fn (BlockedReason $reason): string => $reason->value, BlockedReason::cases()),
    ]);

    expect(LlmPresentation::executionProblemLabel('work-1', WorkState::Blocked->value, 'document_quality', 'ingest_invalid_input'))
        ->toContain('ingest_invalid_input')
        ->and(LlmPresentation::executionProblemLabel('work-2', WorkState::Blocked->value, 'policy_review', 'timeout'))
        ->toContain('policy_review: timeout')
        ->and(LlmPresentation::executionProblemColor(WorkState::Blocked->value, 'provider_result_unknown'))->toBe('warning')
        ->and(LlmPresentation::executionProblemColor(WorkState::Blocked->value, 'policy_review'))->toBe('danger')
        ->and(LlmPresentation::executionProblemTooltip(StageCode::Extraction->value, WorkState::Blocked->value, 'document_quality', 'ingest_invalid_input'))
        ->toContain('Деталь: ingest_invalid_input');
});

test('AgentHub transient capacity/pool ошибки классифицируются как NonbillableRetry и defer с capacity_wait или provider_unavailable, а не policy_review/handler_fault', function (
    string $hubCode,
    string $expectedDeferralCode,
    DeferralReason $expectedDeferralReason,
    LlmFailure $expectedLlmFailure,
    ProviderErrorKind $expectedHttpKind,
): void {
    $policy = new AgentHubReceiptPolicy(static fn (): bool => false);

    // 1) Submit-time rejections (503, 429, 502) и вложенный/корневой JSON.
    foreach ([503, 429, 502] as $httpStatus) {
        $nestedBody = json_encode(['error' => ['code' => $hubCode, 'message' => 'Busy']], JSON_THROW_ON_ERROR);
        $flatBody = json_encode(['error_code' => $hubCode, 'message' => 'Busy'], JSON_THROW_ON_ERROR);

        expect(AgentHubReceiptPolicy::isTransientSubmitRejection($httpStatus, $nestedBody))->toBeTrue()
            ->and(AgentHubReceiptPolicy::isTransientSubmitRejection($httpStatus, $flatBody))->toBeTrue()
            ->and($policy->assess(OperationPurpose::Generate, $httpStatus, $nestedBody)->outcome)->toBe(ReceiptOutcome::NonbillableRetry);
    }

    // 2) Terminal receipt FAILED с $0 (как для subscription_quota, так и для metered_api).
    foreach (['subscription_quota', 'metered_api'] as $billingMode) {
        $via = $billingMode === 'subscription_quota' ? 'agenthub_cli' : 'agenthub_api';
        $receiptBody = makeTerminalReceiptEnvelope('FAILED', $billingMode, $via, '0.000000', $hubCode);
        expect($policy->assess(OperationPurpose::Generate, 200, $receiptBody)->outcome)->toBe(ReceiptOutcome::NonbillableRetry);
    }

    // 3) HTTP classification остаётся transient и не деактивирует аккаунт.
    $httpClass = $policy->classifyHttpError(503, json_encode(['error' => ['code' => $hubCode]], JSON_THROW_ON_ERROR));
    expect($httpClass->kind)->toBe($expectedHttpKind)
        ->and($httpClass->kind->isTransient())->toBeTrue()
        ->and($httpClass->shouldFailFast)->toBeFalse()
        ->and(AgentHubReceiptPolicy::transientCapacityDeferralCode($hubCode))->toBe($expectedDeferralCode);

    // 4) AnalysisSendPolicy и LlmFailure дают StageDeferred(capacity_wait|provider_unavailable), никогда PolicyReview/Configuration.
    FailureClassifier::clear();
    $clock = new readonly class implements ProcessClock
    {
        public function dbNow(): DbInstant
        {
            return new DbInstant(new DateTimeImmutable('2026-12-17T03:00:00Z'));
        }

        public function monotonicNs(): int
        {
            return 0;
        }

        public function sleep(Duration $duration): void {}
    };
    $sendPolicy = new AnalysisSendPolicy($clock);
    $checkpoint = new class implements StageCheckpoint
    {
        public function stage(): StageCode
        {
            return StageCode::Extraction;
        }
    };

    foreach ([$hubCode, $expectedDeferralCode] as $deniedCode) {
        FailureClassifier::clear();
        $denied = new OperationDenied($deniedCode, retryAfterSeconds: 15);
        $described = AnalysisSendPolicy::describeFailure($denied);
        $outcome = $sendPolicy->deniedOutcome($denied, $checkpoint);

        expect($described['outcome'])->toBe('deferred')
            ->and(LlmFailure::fromOperationDeniedCode($deniedCode))->toBe($expectedLlmFailure)
            ->and($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason)->toBe($expectedDeferralReason)
            ->and(FailureClassifier::current())->toMatchArray([
                'failure_code' => 'llm.'.$expectedLlmFailure->value,
                'failure_node' => 'llm',
            ]);
    }
    FailureClassifier::clear();
})->with([
    'pool_busy' => ['pool_busy', 'capacity_wait', DeferralReason::CapacityWait, LlmFailure::CapacityWait, ProviderErrorKind::ServiceUnavailable],
    'concurrent_job_limit' => ['concurrent_job_limit', 'capacity_wait', DeferralReason::CapacityWait, LlmFailure::CapacityWait, ProviderErrorKind::TransientRateLimit],
    'route_unavailable' => ['route_unavailable', 'provider_unavailable', DeferralReason::ProviderUnavailable, LlmFailure::ProviderUnavailable, ProviderErrorKind::ServiceUnavailable],
    'no_eligible_route' => ['no_eligible_route', 'provider_unavailable', DeferralReason::ProviderUnavailable, LlmFailure::ProviderUnavailable, ProviderErrorKind::ServiceUnavailable],
    'node_unavailable' => ['node_unavailable', 'provider_unavailable', DeferralReason::ProviderUnavailable, LlmFailure::ProviderUnavailable, ProviderErrorKind::ServiceUnavailable],
]);

test('AgentHubAsyncGeneration::resolveFailureProbeEnvelope распознаёт concurrent_job_limit как HTTP 429', function (): void {
    $receiptBody = makeTerminalReceiptEnvelope('FAILED', 'subscription_quota', 'agenthub_cli', '0.000000', 'concurrent_job_limit');
    $probe = AgentHubAsyncGeneration::resolveFailureProbeEnvelope(200, $receiptBody, treatTimeoutAsServiceUnavailable: true);

    expect($probe)->not->toBeNull()
        ->and($probe['http_status'])->toBe(429)
        ->and($probe['hub_error_code'])->toBe('concurrent_job_limit')
        ->and((new AgentHubReceiptPolicy)->classifyHttpError($probe['http_status'], $probe['body'])->kind)
        ->toBe(ProviderErrorKind::TransientRateLimit);
});
