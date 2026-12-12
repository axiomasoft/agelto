<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Enums\OperationPurpose;
use InvalidArgumentException;

final class AgentHubPricing
{
    /** @param array<string, mixed> $pricing */
    public static function metered(array $pricing): PricingSnapshot
    {
        $input = self::micros($pricing['input_per_million_usd'] ?? null);
        $cached = self::micros($pricing['cached_input_per_million_usd'] ?? null);
        $output = self::micros($pricing['output_per_million_usd'] ?? null);
        $max = self::micros($pricing['max_cost_usd'] ?? null);
        if (($pricing['currency'] ?? 'USD') !== 'USD' || $max === 0 || ($input === 0 && $output === 0)) {
            throw new InvalidArgumentException('Цель AgentHub требует действующих тарифов и положительного лимита задачи в USD.');
        }

        return new PricingSnapshot(
            currency: 'USD',
            version: 'agenthub/1',
            purpose: OperationPurpose::Generate,
            inputMaxTokens: 0,
            outputMaxTokens: 0,
            thinkingMaxTokens: 0,
            thinkingIncludedInOutput: true,
            inputPerMillion: $input,
            outputPerMillion: $output,
            thinkingPerMillion: 0,
            fixedCharge: $max, // AgentHub enforces the whole-job bound on every dispatch, including repairs.
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: 'agenthub:metered_api:max_cost_usd:strict',
            validUntil: '9999-12-31T00:00:00Z',
            cachedInputPerMillion: $cached,
        );
    }

    private static function micros(mixed $amount): int
    {
        $value = FinancialAmount::normalize(is_string($amount) ? $amount : '');
        if (bccomp($value, '1000000', 8) > 0 || bccomp($value, bcadd($value, '0', 6), 8) !== 0) {
            throw new InvalidArgumentException('Тариф или лимит AgentHub вне допустимого диапазона.');
        }

        return (int) bcmul($value, '1000000', 0);
    }
}
