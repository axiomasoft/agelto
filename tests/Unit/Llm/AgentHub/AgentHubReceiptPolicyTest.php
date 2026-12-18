<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;

test('AgentHub distinguishes submit rejections from unproven charges', function (string $body, ?string $deferral, array $retry, array $rejected): void {
    $policy = new AgentHubReceiptPolicy;
    expect($policy::transientCapacityDeferralCode($policy::extractHubErrorCode($body)))->toBe($deferral);

    foreach ([200, 202, 400, 408, 409, 422, 425, 429, 500, 502, 503, 504] as $status) {
        $transient = in_array($status, $retry, true);
        $permanent = in_array($status, $rejected, true);
        $expected = match (true) {
            $transient => new ReceiptAssessment(ReceiptOutcome::NonbillableRetry, '0', 'agenthub/1:submit_rejected_transient', retryAfterSeconds: 37),
            $permanent => new ReceiptAssessment(ReceiptOutcome::BilledError, '0', 'agenthub/1:submit_rejected'),
            default => new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'agenthub/1:charge_unproven'),
        };

        expect($policy::isTransientSubmitRejection($status, $body))->toBe($transient, "HTTP $status")
            ->and($policy::isSubmitRejection($status, $body))->toBe($transient || $permanent, "HTTP $status")
            ->and($policy->assessWithHeaders(OperationPurpose::Generate, $status, $body, ['Retry-After' => '37']))->toEqual($expected, "HTTP $status");
    }
})->with(function (): Generator {
    yield 'empty' => ['', null, [], []];
    yield 'unknown' => ['{"error":{"code":"other"}}', null, [], [400, 422]];
    yield 'conflict' => ['{"error":{"code":"idempotency_conflict"}}', null, [], [400, 409, 422]];
    foreach (['rate_limit', 'service_unavailable'] as $code) {
        yield $code => [json_encode(['error' => ['code' => $code]], JSON_THROW_ON_ERROR), null, [429, 503], [400, 422]];
    }
    foreach (['pool_busy', 'concurrent_job_limit', 'route_unavailable', 'no_eligible_route', 'node_unavailable'] as $code) {
        $deferral = in_array($code, ['pool_busy', 'concurrent_job_limit'], true) ? 'capacity_wait' : 'provider_unavailable';
        $receipt = json_encode(['attempts' => [['error_code' => $code]]], JSON_THROW_ON_ERROR);
        yield $code => [json_encode(['error' => ['code' => $code]], JSON_THROW_ON_ERROR), $deferral, [429, 502, 503, 504], [400, 422]];
        yield "nested $code" => [json_encode(['receipt' => $receipt], JSON_THROW_ON_ERROR), $deferral, [429, 502, 503, 504], []];
        yield "masked $code" => [json_encode(['error' => ['code' => 'other'], 'receipt' => $receipt], JSON_THROW_ON_ERROR), $deferral, [], [400, 422]];
    }
});

test('AgentHub assesses a terminal receipt independently of submit errors', function (string $status, string $cost, string $digest, ReceiptOutcome $outcome): void {
    $receipt = [
        'status' => $status,
        'billing_mode' => 'metered_api',
        'cost_confirmed' => true,
        'total_cost_usd' => $cost,
        'attempts' => [['attempt_id' => '1', 'cost_usd' => $cost, 'error_code' => $status === 'FAILED' ? 'pool_busy' : null]],
        'result_sha256' => $digest,
    ];
    $body = json_encode(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'failover_policy' => 'none', 'result' => 'ok'], JSON_THROW_ON_ERROR);
    $expected = $outcome === ReceiptOutcome::Unknown
        ? new ReceiptAssessment($outcome, null, 'agenthub/1:charge_unproven')
        : new ReceiptAssessment($outcome, $cost, 'agenthub/1:metered_api',
            finishReason: $outcome === ReceiptOutcome::Success ? 'STOP' : null,
            retryAfterSeconds: $outcome === ReceiptOutcome::NonbillableRetry ? 37 : null,
        );

    expect((new AgentHubReceiptPolicy)->assess(OperationPurpose::Generate, 200, $body, ['Retry-After' => '37']))->toEqual($expected);
})->with([
    ['COMPLETED', '1', hash('sha256', 'ok'), ReceiptOutcome::Success],
    ['COMPLETED', '1', hash('sha256', 'wrong'), ReceiptOutcome::BilledError],
    ['FAILED', '0', '', ReceiptOutcome::NonbillableRetry],
    ['FAILED', '1', '', ReceiptOutcome::BilledError],
    ['UNKNOWN_OUTCOME', '0', '', ReceiptOutcome::Unknown],
]);
