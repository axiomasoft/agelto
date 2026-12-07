<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Catalog;

use App\Dto\Llm\AgentHub\AgentHubPricing;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Models\Llm\Provider;
use App\Services\Llm\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-type CatalogTarget array{
 *     account_id: string, model_id: string, kind: string, provider: string, label: string, display_name: string,
 *     allowed_efforts: list<string>, default_effort: ?string, capabilities: array<string, mixed>,
 *     pricing?: array<string, mixed>|null, quota_group: string, billing_mode: string, billing_tier?: ?string,
 *     availability: string, cooldown_until: ?string
 * }
 */
final class ExecutionTargetRepository
{
    private const array VERIFIED_PAID_TIERS = ['paid_standard', 'prepay_paid', 'paid_prepay'];

    public function selectable(string $id): ExecutionTarget
    {
        return ExecutionTarget::query()
            ->with(['account', 'model'])
            ->agentHubSelectable()
            ->whereKey($id)
            ->lockForUpdate()
            ->first()
            ?? throw new \InvalidArgumentException('Цель AgentHub недоступна для новых разборов.');
    }

    /** @param list<CatalogTarget> $targets */
    public function sync(string $connection, int $revision, string $observedAt, array $targets): void
    {
        DB::transaction(function () use ($connection, $revision, $observedAt, $targets): void {
            $provider = Provider::query()->where('code', 'agenthub')->where('is_active', true)->lockForUpdate()->sole();
            $options = $provider->connection_config ?? collect();
            $watermarks = $options->get('agenthub_catalog', []);
            if (! is_array($watermarks)) {
                throw new \UnexpectedValueException('Invalid AgentHub catalog watermarks.');
            }
            $previous = $watermarks[$connection] ?? null;
            if ($previous !== null) {
                if (! is_array($previous) || ! is_int($previous['revision'] ?? null) || ! is_string($previous['observed_at'] ?? null)) {
                    throw new \UnexpectedValueException('Invalid AgentHub catalog watermark for '.$connection.'.');
                }
                if ($previous['revision'] > $revision
                    || ($previous['revision'] === $revision && new \DateTimeImmutable($previous['observed_at']) > new \DateTimeImmutable($observedAt))) {
                    return;
                }
            }

            $accountIdsForConnection = LlmAccount::query()
                ->where('provider_id', $provider->id)
                ->where('remote_connection_id', $connection)
                ->pluck('id');

            if ($accountIdsForConnection->isNotEmpty()) {
                DB::table('llm_execution_targets')
                    ->whereIn('account_id', $accountIdsForConnection->all())
                    ->update([
                        'is_available_remote' => false,
                        'catalog_revision' => $revision,
                        'synced_at' => $observedAt,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
            }

            $rawBudget = config("llm.agenthub.connections.{$connection}.budget_account", 'agenthub-default');
            $budgetAccount = is_string($rawBudget) && $rawBudget !== '' ? $rawBudget : 'agenthub-default';
            $update = [
                'remote_model_id',
                'quota_group',
                'allowed_efforts',
                'default_effort',
                'capabilities_override',
                'pricing_override',
                'availability',
                'cooldown_until',
                'priority',
                'catalog_revision',
                'synced_at',
                'is_available_remote',
                'updated_at',
            ];

            foreach (array_chunk($targets, 500) as $batch) {
                $rows = [];
                $quarantinedPairs = [];
                foreach ($batch as $target) {
                    LlmModel::assertAllowedModelKey($target['model_id']);
                    if (($target['capabilities']['allows_free_tier_commercial'] ?? false) === true) {
                        throw new \InvalidArgumentException('Commercial Free Tier target is prohibited.');
                    }

                    $normalizedPricing = self::normalizePricing($target['pricing'] ?? null);
                    $account = $this->upsertAccount($provider, $connection, $budgetAccount, $observedAt, $target);
                    $model = $this->resolveOrCreateModel($target, $normalizedPricing);
                    $hasValidPricing = self::hasValidTargetLaunchPricing($target['billing_mode'], $normalizedPricing ?? $model->pricing);
                    $targetLocallyEnabled = $account->locally_enabled && $model->is_active && $hasValidPricing;
                    if (! $targetLocallyEnabled) {
                        $quarantinedPairs[] = ['account_id' => $account->id, 'model_id' => $model->id];
                    }

                    $rows[] = [
                        'id' => (string) Str::uuid7(),
                        'account_id' => $account->id,
                        'model_id' => $model->id,
                        'remote_model_id' => $target['model_id'],
                        'quota_group' => $target['quota_group'],
                        'allowed_efforts' => CanonicalJson::encode($target['allowed_efforts']),
                        'default_effort' => $target['default_effort'],
                        'capabilities_override' => CanonicalJson::encode((object) $target['capabilities']),
                        'pricing_override' => $normalizedPricing !== null ? CanonicalJson::encode((object) $normalizedPricing) : null,
                        'availability' => $target['availability'],
                        'cooldown_until' => $target['cooldown_until'],
                        'priority' => $target['kind'] === 'cli' ? 10 : 60,
                        'catalog_revision' => $revision,
                        'synced_at' => $observedAt,
                        'is_available_remote' => ! in_array($target['availability'], ExecutionTarget::UNAVAILABLE_FOR_NEW_RUNS, true),
                        'locally_enabled' => $targetLocallyEnabled,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ];
                }
                DB::table('llm_execution_targets')->upsert($rows, ['account_id', 'model_id'], $update);
                foreach ($quarantinedPairs as $pair) {
                    DB::table('llm_execution_targets')
                        ->where('account_id', $pair['account_id'])
                        ->where('model_id', $pair['model_id'])
                        ->update([
                            'locally_enabled' => false,
                            'updated_at' => DB::raw('clock_timestamp()'),
                        ]);
                }
            }

            $watermarks[$connection] = ['revision' => $revision, 'observed_at' => $observedAt];
            $provider->connection_config = $options->put('agenthub_catalog', $watermarks);
            $provider->save();
        });
    }

    /** @param CatalogTarget $target */
    private function upsertAccount(
        Provider $provider,
        string $connection,
        string $budgetAccount,
        string $observedAt,
        array $target,
    ): LlmAccount {
        $executionVia = $target['kind'] === 'cli' ? 'agenthub_cli' : 'agenthub_api';
        $rawTier = $target['billing_tier'] ?? null;
        if (is_string($rawTier) && $rawTier !== '') {
            LlmAccount::assertAllowedBillingTier($rawTier);
        }

        /** @var LlmAccount|null $existing */
        $existing = LlmAccount::query()
            ->where('remote_connection_id', $connection)
            ->where('remote_account_id', $target['account_id'])
            ->first();

        if ($existing !== null) {
            $attributes = [
                'provider_id' => $provider->id,
                'execution_via' => $executionVia,
                'remote_provider' => $target['provider'],
                'billing_mode' => $target['billing_mode'],
                'is_available_remote' => true,
                'last_synced_at' => $observedAt,
            ];
            if ($existing->billing_mode !== $target['billing_mode']) {
                if ($target['billing_mode'] === 'subscription_quota') {
                    $attributes['billing_tier'] = is_string($rawTier) && $rawTier !== '' ? $rawTier : 'subscription_pro';
                } elseif (is_string($rawTier) && in_array($rawTier, self::VERIFIED_PAID_TIERS, true)) {
                    $attributes['billing_tier'] = $rawTier;
                } else {
                    $attributes['billing_tier'] = 'unknown_unverified';
                    $attributes['locally_enabled'] = false;
                }
            } elseif ($target['billing_mode'] !== 'subscription_quota') {
                if ($existing->billing_tier === 'unknown_unverified' && is_string($rawTier) && in_array($rawTier, self::VERIFIED_PAID_TIERS, true)) {
                    $attributes['billing_tier'] = $rawTier;
                } elseif ($rawTier === 'unknown_unverified' || ! in_array($existing->billing_tier, self::VERIFIED_PAID_TIERS, true)) {
                    $attributes['billing_tier'] = 'unknown_unverified';
                    $attributes['locally_enabled'] = false;
                }
            }
            $existing->forceFill($attributes)->save();

            return $existing;
        }

        $label = $target['label'];
        if (LlmAccount::query()->where('label', $label)->exists()) {
            $label = $connection.':'.$label.':'.substr($target['account_id'], 0, 8);
        }

        if ($target['billing_mode'] === 'subscription_quota') {
            $billingTier = is_string($rawTier) && $rawTier !== '' ? $rawTier : 'subscription_pro';
            $locallyEnabled = true;
        } elseif (is_string($rawTier) && in_array($rawTier, self::VERIFIED_PAID_TIERS, true)) {
            $billingTier = $rawTier;
            $locallyEnabled = true;
        } else {
            $billingTier = 'unknown_unverified';
            $locallyEnabled = false;
        }

        /** @var LlmAccount $created */
        $created = LlmAccount::query()->create([
            'id' => (string) Str::uuid7(),
            'provider_id' => $provider->id,
            'execution_via' => $executionVia,
            'remote_connection_id' => $connection,
            'remote_account_id' => $target['account_id'],
            'remote_provider' => $target['provider'],
            'label' => $label,
            'credential_key' => null,
            'budget_account_id' => $budgetAccount,
            'billing_mode' => $target['billing_mode'],
            'billing_tier' => $billingTier,
            'status' => 'active',
            'is_available_remote' => true,
            'locally_enabled' => $locallyEnabled,
            'last_synced_at' => $observedAt,
        ]);

        return $created;
    }

    /**
     * @param  CatalogTarget  $target
     * @param  array<string, mixed>|null  $normalizedPricing
     */
    private function resolveOrCreateModel(array $target, ?array $normalizedPricing): LlmModel
    {
        /** @var LlmModel|null $existing */
        $existing = LlmModel::query()->where('model_key', $target['model_id'])->first();
        if ($existing !== null) {
            return $existing;
        }

        $rawProvider = strtolower(trim($target['provider']));
        $vendor = match ($rawProvider) {
            'agy' => 'gemini',
            'codex' => 'openai',
            '' => throw new \InvalidArgumentException('Remote model provider cannot be empty.'),
            default => $rawProvider,
        };

        /** @var LlmModel $created */
        $created = LlmModel::query()->create([
            'model_key' => $target['model_id'],
            'vendor' => $vendor,
            'display_name' => $target['display_name'],
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => $target['allowed_efforts'],
            'default_effort' => $target['default_effort'],
            'capabilities' => $target['capabilities'],
            'pricing' => $normalizedPricing ?? [
                'schema_version' => 2,
                'currency' => 'USD',
                'pricing_status' => 'unverified',
            ],
            'is_active' => false,
            'sort_order' => 100,
        ]);

        return $created;
    }

    /**
     * @param  array<string, mixed>|null  $rawPricing
     * @return array<string, mixed>|null
     */
    public static function normalizePricing(?array $rawPricing): ?array
    {
        if ($rawPricing === null || $rawPricing === []) {
            return null;
        }

        $normalized = $rawPricing;
        $currency = is_string($rawPricing['currency'] ?? null) ? strtoupper(trim($rawPricing['currency'])) : 'USD';
        $normalized['currency'] = $currency;
        if (! isset($normalized['schema_version'])) {
            $normalized['schema_version'] = 2;
        }

        $ratePairs = [
            ['input_per_1m', 'input_per_million_usd'],
            ['cached_input_per_1m', 'cached_input_per_million_usd'],
            ['output_per_1m', 'output_per_million_usd'],
            ['thinking_per_1m', 'thinking_per_million_usd'],
        ];

        foreach ($ratePairs as [$microKey, $usdKey]) {
            $micros = null;
            $usdMicros = null;
            $rawMicro = $rawPricing[$microKey] ?? null;
            $rawUsd = $rawPricing[$usdKey] ?? null;

            if ($rawMicro !== null) {
                if (is_int($rawMicro)) {
                    $micros = $rawMicro;
                } elseif (is_string($rawMicro) && preg_match('/^-?\d+$/D', trim($rawMicro)) === 1) {
                    $micros = (int) trim($rawMicro);
                } else {
                    throw new \InvalidArgumentException("Invalid integer pricing rate for {$microKey}.");
                }
                if ($micros < 0) {
                    throw new \InvalidArgumentException("Negative pricing rate for {$microKey}.");
                }
            }

            if ($rawUsd !== null && (! is_string($rawUsd) || trim($rawUsd) !== '')) {
                if (! is_string($rawUsd)) {
                    throw new \InvalidArgumentException("Invalid USD pricing rate for {$usdKey}.");
                }
                $usd = FinancialAmount::normalize(trim($rawUsd));
                if (bccomp($usd, '1000000', 8) > 0 || bccomp($usd, bcadd($usd, '0', 6), 8) !== 0) {
                    throw new \InvalidArgumentException("Pricing rate out of range for {$usdKey}.");
                }
                $usdMicros = (int) bcmul($usd, '1000000', 0);
            }

            if ($micros !== null && $usdMicros !== null && $micros !== $usdMicros) {
                throw new \InvalidArgumentException("Conflicting pricing rates for {$microKey} and {$usdKey}.");
            }

            $resolvedMicros = $micros ?? $usdMicros;
            if ($resolvedMicros !== null) {
                $normalized[$microKey] = $resolvedMicros;
                $normalized[$usdKey] = bcdiv((string) $resolvedMicros, '1000000', 6);
            }
        }

        return $normalized;
    }

    /** @param array<string, mixed>|null $pricing */
    public static function hasValidTargetLaunchPricing(string $billingMode, ?array $pricing): bool
    {
        if ($billingMode === 'subscription_quota') {
            return true;
        }

        if ($billingMode !== 'metered_api' || $pricing === null || ! self::hasValidatedCanonicalPricing($pricing)) {
            return false;
        }

        try {
            AgentHubPricing::metered($pricing);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** @param array<string, mixed>|null $pricing */
    public static function hasValidatedCanonicalPricing(?array $pricing): bool
    {
        if ($pricing === null || ($pricing['pricing_status'] ?? null) === 'unverified') {
            return false;
        }

        $currency = $pricing['currency'] ?? null;
        $input = $pricing['input_per_1m'] ?? null;
        $output = $pricing['output_per_1m'] ?? null;

        return is_string($currency)
            && preg_match('/^[A-Z]{3}$/D', $currency) === 1
            && is_int($input)
            && $input >= 0
            && is_int($output)
            && $output >= 0
            && ($input > 0 || $output > 0);
    }
}
