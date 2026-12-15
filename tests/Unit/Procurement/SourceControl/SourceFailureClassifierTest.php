<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\FailureScope;
use App\Enums\Procurement\Platform\TerminalProof;
use Proxyma\Application\Execution\OutcomePolicyRegistry;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\OutcomeClassification;
use Proxyma\Domain\Execution\OutcomeDecision;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Domain\Health\HealthAttribution;
use Proxyma\Domain\Outcomes\AttemptFacts;
use Proxyma\Domain\Outcomes\CallerOutcomeAction;
use Proxyma\Domain\Outcomes\OutcomePolicyTier;
use Proxyma\Domain\Outcomes\TechnicalClassification;
use Proxyma\Domain\Outcomes\TechnicalOutcomeClassifier;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\Platforms\Eis\EisContractManifest;

function classifySourceAttempt(AttemptResult $attempt, bool $wafRateSignalEnabled = true): TechnicalClassification
{
    $now = new DateTimeImmutable('2026-10-31T12:00:00Z');
    $wire = new WireRequest(Uuid::random(), Uuid::random(), Uuid::random(), 1, 'GET',
        new SafeUrl('https://example.test/list'), new RequestTimeoutPolicy(500, 1000, 2000, 1000), $now->modify('+1 minute'));
    $facts = AttemptFacts::fromAttempt($wire, $attempt, Uuid::random(), RouteKind::Proxy, Uuid::random(), 'pool:fixture', 1);

    return (new TechnicalOutcomeClassifier)->classify($facts, $now, wafRateSignalEnabled: $wafRateSignalEnabled);
}

test('Proxyma разделяет состояние маршрута и HTTP-ответ источника', function (int $status, string $meaning, HealthAttribution $health, OutcomeDecision $decision): void {
    $outcome = classifySourceAttempt(AttemptResult::delivered(new ResponseDescriptor($status, [], new RawResponseBody('error'), 5, 5)));
    expect($outcome->businessMeaning)->toBe($meaning)
        ->and($outcome->healthAttribution)->toBe($health)
        ->and($outcome->defaultDecision)->toBe($decision);
})->with([
    'http 403' => [403, 'target_waf_hold', HealthAttribution::RouteTargetFailure, OutcomeDecision::Defer],
    'http 404' => [404, 'origin_not_found', HealthAttribution::RouteSuccess, OutcomeDecision::Accept],
    'http 407' => [407, 'proxy_auth_required', HealthAttribution::CredentialFailure, OutcomeDecision::RetryDifferentRoute],
    'http 408' => [408, 'http_408', HealthAttribution::RouteSuccess, OutcomeDecision::Accept],
    'http 410' => [410, 'http_410', HealthAttribution::RouteSuccess, OutcomeDecision::Accept],
    'http 429' => [429, 'origin_rate_limited', HealthAttribution::TargetFailure, OutcomeDecision::Defer],
    'http 500' => [500, 'origin_server_error_500', HealthAttribution::TargetFailure, OutcomeDecision::Accept],
    'http 502' => [502, 'origin_transient_502', HealthAttribution::TargetFailure, OutcomeDecision::RetrySameRoute],
    'http 503' => [503, 'origin_transient_503', HealthAttribution::TargetFailure, OutcomeDecision::RetrySameRoute],
]);

test('типизированные ошибки прокси, соединения и таймаута не зависят от текста ответа', function (): void {
    $proxy = classifySourceAttempt(AttemptResult::failed(TransportFailure::ProxyConnect));
    $connect = classifySourceAttempt(AttemptResult::failed(TransportFailure::Connect));
    $timeout = classifySourceAttempt(AttemptResult::failed(TransportFailure::Timeout));
    expect($proxy->healthAttribution)->toBe(HealthAttribution::RouteFailure)
        ->and($proxy->businessMeaning)->toBe('proxy_connect_failure')
        ->and($connect->healthAttribution)->toBe(HealthAttribution::RouteTargetFailure)
        ->and($connect->businessMeaning)->toBe('origin_connect_failure')
        ->and($timeout->businessMeaning)->toBe('origin_timeout');
});

test('карточка и листинг сохраняют причину остановки транспорта и не маскируют ошибку кода', function (): void {
    foreach (['detail', 'listing'] as $stage) {
        $fetch = static fn (RecordingOutbound $outbound) => $stage === 'detail'
            ? EisContractManifest::detail($outbound)->fetch(EisContractManifest::detailRequest(), ContractRuntime::context())
            : EisContractManifest::listing($outbound)->fetch(EisContractManifest::request(), ContractRuntime::context());
        $retry = new RetryAt(new DateTimeImmutable('+1 minute'));
        $blocked = $fetch(new RecordingOutbound([new TransportBlocked(NetworkBlockedReason::ConfigurationHold)]));
        $deferred = $fetch(new RecordingOutbound([new TransportDeferred(NetworkDeferralReason::AttemptsExhausted, $retry)]));
        expect($blocked)->toBeInstanceOf(FetchBlocked::class)
            ->and($blocked->reason)->toBe(NetworkBlockedReason::ConfigurationHold)
            ->and($deferred)->toBeInstanceOf(FetchDeferred::class)
            ->and($deferred->reason)->toBe(NetworkDeferralReason::AttemptsExhausted)
            ->and($deferred->retryAt)->toBe($retry)
            ->and(fn () => $fetch(new RecordingOutbound))->toThrow(LogicException::class, 'Unexpected outbound request.');
    }
});

test('отказ листинга не подтверждает полноту и сохраняет сторону сбоя', function (int $status, string $type, string $body, AssessmentReason $reason, FailureScope $scope): void {
    $response = new ResponseEnvelope($status, ['content-type' => [$type]], new DecodedTextBody($body, 'UTF-8'), strlen($body), strlen($body));
    $page = EisContractManifest::listing()->parse(EisContractManifest::request(), $response);
    expect($page->assessment->reason)->toBe($reason)
        ->and($page->assessment->failureScope)->toBe($scope)
        ->and($page->assessment->completeness)->toBe(Completeness::Partial)
        ->and($page->terminalProof)->toBe(TerminalProof::None)
        ->and($page->summaries->items)->toBe([])
        ->and($page->nextCursor)->toBeNull();
})->with([
    'http 403' => [403, 'text/csv', 'error', AssessmentReason::InvalidResponse, FailureScope::Origin],
    'http 500' => [500, 'text/csv', 'error', AssessmentReason::InvalidResponse, FailureScope::Origin],
    'empty body' => [200, 'text/csv', '', AssessmentReason::InvalidResponse, FailureScope::Origin],
    'html' => [200, 'text/html', '<html>error</html>', AssessmentReason::InvalidResponse, FailureScope::Origin],
    'invalid header' => [200, 'text/csv', "номер;название\n", AssessmentReason::SchemaMismatch, FailureScope::Adapter],
]);

test('полнота CSV различает пустую выборку, частичный и полный отказ разбора', function (int $valid, int $broken, AssessmentReason $reason, FailureScope $scope, TerminalProof $proof): void {
    $body = "Реестровый номер закупки;Наименование закупки;Этап закупки;Дата размещения;Дата обновления;Начальная (максимальная) цена контракта\n";
    for ($i = 1; $i <= $valid; $i++) {
        $body .= sprintf("%05d;Работы;Подача заявок;31.10.2026;31.10.2026;1\n", $i);
    }
    $body .= str_repeat("one;two\n", $broken);
    $page = EisContractManifest::listing()->parse(EisContractManifest::request(), ContractRuntime::response($body, 'text/csv'));
    expect($page->rowsTotal)->toBe($valid + $broken)
        ->and($page->assessment->reason)->toBe($reason)
        ->and($page->assessment->failureScope)->toBe($scope)
        ->and($page->assessment->usable())->toBe($broken === 0)
        ->and($page->summaries->items)->toHaveCount($broken === 0 ? $valid : 0)
        ->and($page->terminalProof)->toBe($proof);
})->with([
    'empty' => [0, 0, AssessmentReason::Empty, FailureScope::None, TerminalProof::SemanticEmpty],
    'complete' => [10, 0, AssessmentReason::Valid, FailureScope::None, TerminalProof::ShortPage],
    'partial' => [9, 1, AssessmentReason::SchemaMismatch, FailureScope::Item, TerminalProof::None],
    'unreadable' => [0, 12, AssessmentReason::SchemaMismatch, FailureScope::Adapter, TerminalProof::None],
]);

test('при wafRateSignalEnabled=false HTTP 403 классифицируется как origin_forbidden без WAF hold', function (): void {
    $attempt = AttemptResult::delivered(new ResponseDescriptor(403, [], new RawResponseBody('forbidden'), 5, 5));
    $outcome = classifySourceAttempt($attempt, wafRateSignalEnabled: false);

    expect($outcome->businessMeaning)->toBe('origin_forbidden')
        ->and($outcome->healthAttribution)->toBe(HealthAttribution::RouteSuccess)
        ->and($outcome->defaultDecision)->toBe(OutcomeDecision::Accept)
        ->and($outcome->appliesWafHold)->toBeFalse();
});

test('конфигурируемая политика исхода переопределяет классификацию HTTP 404 и 410 без искажения health attribution', function (int $status, string $expectedDefaultMeaning, OutcomeClassification|CallerOutcomeAction $override, OutcomeDecision $expectedDecision, string $expectedMeaning): void {
    $now = new DateTimeImmutable('2026-10-31T12:00:00Z');
    $wire = new WireRequest(Uuid::random(), Uuid::random(), Uuid::random(), 1, 'GET',
        new SafeUrl('https://example.test/item'), new RequestTimeoutPolicy(500, 1000, 2000, 1000), $now->modify('+1 minute'));
    $attempt = AttemptResult::delivered(new ResponseDescriptor($status, [], new RawResponseBody('gone'), 5, 5));
    $facts = AttemptFacts::fromAttempt($wire, $attempt, Uuid::random(), RouteKind::Proxy, Uuid::random(), 'pool:fixture', 1);

    $registry = new OutcomePolicyRegistry;
    $defaultResolved = $registry->evaluate('default', $facts, $attempt, $wire, $now);
    expect($defaultResolved->classification->businessMeaning)->toBe($expectedDefaultMeaning)
        ->and($defaultResolved->classification->decision)->toBe(OutcomeDecision::Accept);

    $registry->register(
        key: 'custom-not-found-policy',
        policy: static fn (): OutcomeClassification|CallerOutcomeAction => $override,
        tier: OutcomePolicyTier::Project,
        priority: 10,
    )->freeze();

    $resolved = $registry->evaluate('custom-not-found-policy', $facts, $attempt, $wire, $now);
    expect($resolved->classification->decision)->toBe($expectedDecision)
        ->and($resolved->classification->businessMeaning)->toBe($expectedMeaning)
        ->and($resolved->classification->healthAttribution)->toBe(HealthAttribution::RouteSuccess);
})->with([
    '404 -> custom block' => [
        404,
        'origin_not_found',
        new OutcomeClassification(OutcomeDecision::Block, 'configured_404_missing', HealthAttribution::TargetFailure),
        OutcomeDecision::Block,
        'configured_404_missing',
    ],
    '410 -> require review' => [
        410,
        'http_410',
        CallerOutcomeAction::RequireReview,
        OutcomeDecision::Block,
        'caller_require_review',
    ],
]);
