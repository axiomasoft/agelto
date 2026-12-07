<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Requests\FinancialAmount;
use App\Dto\Llm\Requests\ProviderUsage;
use App\Dto\Llm\Requests\ReceiptAssessment;
use App\Enums\Llm\AsyncOperationStatus;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ReceiptOutcome;
use App\Services\Llm\Execution\ReceiptPolicy;

final class AgentHubReceiptPolicy implements ReceiptPolicy
{
    /** @param array<string, string|list<string>> $headers */
    public function assess(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment
    {
        $unknown = new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'agenthub/1:charge_unproven');
        if ($purpose !== OperationPurpose::Generate) {
            return $unknown;
        }
        if (self::isSubmitRejection($httpStatus, $body)) {
            // The rejection is terminal for this request even though its charge is zero.
            return new ReceiptAssessment(ReceiptOutcome::BilledError, '0', 'agenthub/1:submit_rejected');
        }
        $value = json_decode($body, true);
        if (! is_array($value)) {
            return $unknown;
        }
        $receipt = is_string($value['receipt'] ?? null) ? json_decode($value['receipt'], true) : null;
        if (! is_array($receipt)) {
            return $unknown;
        }
        $status = $receipt['status'] ?? null;
        if ($httpStatus !== 200 || ! is_string($status) || AsyncOperationStatus::fromHub($status)?->isTerminal() !== true
            || $status !== strtoupper($status) || $status === 'UNKNOWN_OUTCOME' || ($receipt['cost_confirmed'] ?? null) !== true
            || ($value['failover_policy'] ?? null) !== 'none') {
            return $unknown;
        }

        try {
            $cost = FinancialAmount::normalize(is_string($receipt['total_cost_usd'] ?? null) ? $receipt['total_cost_usd'] : '');
            $attempts = $receipt['attempts'] ?? null;
            if (! is_array($attempts) || ! array_is_list($attempts)) {
                return $unknown;
            }
            $total = '0';
            $seen = [];
            foreach ($attempts as $attempt) {
                if (! is_array($attempt)) {
                    return $unknown;
                }
                $id = $attempt['attempt_id'] ?? null;
                if (! is_string($id) || isset($seen[$id]) || ($attempt['account_id'] ?? null) !== ($receipt['actual_account_id'] ?? null)
                    || ! is_string($attempt['cost_usd'] ?? null) || ($attempt['status'] ?? null) === 'UNKNOWN_OUTCOME') {
                    return $unknown;
                }
                $seen[$id] = true;
                $total = bcadd($total, FinancialAmount::normalize($attempt['cost_usd']), 8);
            }
            if (bccomp($total, $cost, 8) !== 0
                || ! in_array($mode = $receipt['billing_mode'] ?? null, ['subscription_quota', 'metered_api'], true)
                || ($mode === 'metered_api' && $attempts === [] && ! in_array($status, ['FAILED', 'CANCELLED'], true))
                || ($mode === 'subscription_quota' && bccomp($cost, '0', 8) !== 0)) {
                return $unknown;
            }
        } catch (\InvalidArgumentException) {
            return $unknown;
        }
        $result = $value['result'] ?? null;
        $outcome = $status === 'COMPLETED' && is_string($result)
            && hash('sha256', $result) === ($receipt['result_sha256'] ?? null)
            ? ReceiptOutcome::Success : ReceiptOutcome::BilledError;

        $model = $receipt['reported_model'] ?? null;

        return new ReceiptAssessment($outcome, $cost, 'agenthub/1:'.$mode, $this->usage($receipt['usage'] ?? null),
            is_string($model) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:+-]{0,127}$/D', $model) ? $model : null,
            $outcome === ReceiptOutcome::Success ? 'STOP' : null);
    }

    public static function isSubmitRejection(int $httpStatus, string $body): bool
    {
        if ($httpStatus < 400 || $httpStatus >= 500 || in_array($httpStatus, [408, 409, 425, 429], true)) {
            return false;
        }
        $payload = json_decode($body, true);
        $error = is_array($payload) ? ($payload['error'] ?? null) : null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;

        return is_string($code) && $code !== '';
    }

    private function usage(mixed $value): ?ProviderUsage
    {
        if (! is_array($value)) {
            return null;
        }
        $tokens = [];
        foreach (['input_tokens', 'cached_read_tokens', 'output_tokens', 'reasoning_tokens'] as $key) {
            if (! is_int($count = $value[$key] ?? null) || $count < 0 || $count > 1_000_000_000) {
                return null;
            }
            $tokens[] = $count;
        }
        [$input, $cached, $output, $thinking] = $tokens;

        return new ProviderUsage(max(0, $input - $cached), $cached, max(0, $output - $thinking), $thinking, 0, false);
    }
}
