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
use App\Support\Database\SqlRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-type QuotaWindow array{
 *     window_seconds: int,
 *     used_ratio: int|float,
 *     remaining_ratio: int|float,
 *     resets_at?: ?string,
 *     window_state: string
 * }
 * @phpstan-type QuotaSummary array{
 *     window_5h?: QuotaWindow|null,
 *     window_7d?: QuotaWindow|null,
 *     extra_windows?: list<QuotaWindow>,
 *     daily_budget_used_usd?: ?string,
 *     daily_budget_limit_usd?: ?string,
 *     active_inflight: int,
 *     max_concurrency: int,
 *     probed_at?: ?string
 * }
 * @phpstan-type CatalogTarget array{
 *     account_id: string, model_id: string, kind: string, provider: string, label: string, display_name: string,
 *     allowed_efforts: list<string>, default_effort: ?string, capabilities: array<string, mixed>,
 *     pricing?: array<string, mixed>|null, quota_group: string, billing_mode: string, billing_tier?: ?string,
 *     availability: string, cooldown_until: ?string, quota_summary?: QuotaSummary|null
 * }
 */
final class ExecutionTargetRepository
{
    private const array SYNCABLE_ACCOUNT_STATUSES = ['active', 'auth_expired', 'disabled'];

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

    /**
     * Gives every direct API account a route to each active model of its provider.
     *
     * AgentHub targets arrive with its catalog sync; a direct account has no remote catalog,
     * so without these rows SmartTargetResolver never sees it and routing policies end in
     * llm_all_routes_exhausted. Rows only fill gaps: existing targets, including ones an
     * operator disabled or tuned, are left untouched. Efforts and capabilities stay empty so
     * the model's own values apply.
     *
     * @return int number of targets created
     */
    public function provisionDirectApi(?string $accountId = null, ?int $modelId = null): int
    {
        $pairs = SqlRow::all(<<<'SQL'
            SELECT a.id AS account_id, m.id AS model_id, m.model_key, m.sort_order, p.code AS provider_code
            FROM llm_accounts a
            JOIN llm_providers p ON p.id = a.provider_id
            JOIN llm_models m ON m.vendor = p.code
            WHERE a.execution_via = 'direct_api'
              AND p.transport_kind <> 'agenthub_gateway'
              AND m.is_active
              AND (CAST(? AS uuid) IS NULL OR a.id = CAST(? AS uuid))
              AND (CAST(? AS bigint) IS NULL OR m.id = CAST(? AS bigint))
              AND NOT EXISTS (SELECT 1 FROM llm_execution_targets t WHERE t.account_id = a.id AND t.model_id = m.id)
            ORDER BY a.id, m.id
        SQL, [$accountId, $accountId, $modelId, $modelId]);

        $rows = [];
        foreach ($pairs as $pair) {
            $modelKey = $pair->string('model_key');
            if (LlmModel::isBannedModelKey($modelKey)) {
                continue;
            }
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'account_id' => $pair->string('account_id'),
                'model_id' => $pair->int('model_id'),
                'remote_model_id' => $modelKey,
                'quota_group' => $pair->string('provider_code'),
                // Keeps the provider's catalog order for callers that pick an account's first target.
                'priority' => $pair->int('sort_order'),
            ];
        }

        return $rows === [] ? 0 : DB::table('llm_execution_targets')->insertOrIgnore($rows);
    }

    /**
     * @param  list<CatalogTarget>  $targets
     * @param  array{api_version?: string, capability_packs?: list<array<string, mixed>>, validators?: list<string>, server_features?: list<string>}  $catalogMeta
     */
    public function sync(string $connection, int $revision, string $observedAt, array $targets, array $catalogMeta = []): void
    {
        DB::transaction(function () use ($connection, $revision, $observedAt, $targets, $catalogMeta): void {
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

                DB::table('llm_accounts')
                    ->whereIn('id', $accountIdsForConnection->all())
                    ->update([
                        'is_available_remote' => false,
                        'last_synced_at' => $observedAt,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
            }

            $rawBudget = config("llm.agenthub.connections.{$connection}.budget_account", 'agenthub-default');
            $budgetAccount = is_string($rawBudget) && $rawBudget !== '' ? $rawBudget : 'agenthub-default';
            $accountSummaries = $this->summarizeAccounts($targets);

            /** @var array<string, LlmAccount> $syncedAccounts */
            $syncedAccounts = [];
            /** @var array<string, array<string, mixed>> $targetRows */
            $targetRows = [];
            /** @var array<string, array{account_id: string, model_id: string}> $quarantinedPairs */
            $quarantinedPairs = [];
            /** @var array<string, array<string, mixed>> $quotaRows */
            $quotaRows = [];

            foreach ($targets as $target) {
                LlmModel::assertAllowedModelKey($target['model_id']);
                if (($target['capabilities']['allows_free_tier_commercial'] ?? false) === true) {
                    throw new \InvalidArgumentException('Commercial Free Tier target is prohibited.');
                }

                $normalizedPricing = self::normalizePricing($target['pricing'] ?? null);
                $remoteAccountId = $target['account_id'];
                $account = $syncedAccounts[$remoteAccountId] ??= $this->upsertAccount(
                    $provider,
                    $connection,
                    $budgetAccount,
                    $observedAt,
                    $target,
                    $accountSummaries[$remoteAccountId],
                );
                $model = $this->resolveOrCreateModel($target, $normalizedPricing);
                $hasValidPricing = self::hasValidTargetLaunchPricing($target['billing_mode'], $normalizedPricing ?? $model->pricing);
                $targetLocallyEnabled = $account->locally_enabled && $model->is_active && $hasValidPricing;
                $pairKey = $account->id.'|'.$model->id;
                if (! $targetLocallyEnabled) {
                    $quarantinedPairs[$pairKey] = ['account_id' => $account->id, 'model_id' => $model->id];
                } else {
                    unset($quarantinedPairs[$pairKey]);
                }

                $targetRows[$pairKey] = [
                    'id' => (string) Str::uuid7(),
                    'account_id' => $account->id,
                    'model_id' => $model->id,
                    'remote_model_id' => $target['model_id'],
                    'quota_group' => $target['quota_group'],
                    'allowed_efforts' => CanonicalJson::encode($target['allowed_efforts']),
                    'default_effort' => $target['default_effort'],
                    'context_window_override' => self::resolveContextWindowOverride($target['provider'], $target['model_id']),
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

                $quotaSummary = $target['quota_summary'] ?? null;
                if (is_array($quotaSummary)) {
                    $quotaRows[$account->id.'|'.$target['quota_group']] = $this->buildQuotaSnapshotRow(
                        $account->id,
                        $target['quota_group'],
                        $quotaSummary,
                        $target['cooldown_until'],
                        $observedAt,
                    );
                }
            }

            $targetUpdate = [
                'remote_model_id',
                'quota_group',
                'allowed_efforts',
                'default_effort',
                'context_window_override',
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

            foreach (array_chunk(array_values($targetRows), 500) as $batch) {
                DB::table('llm_execution_targets')->upsert($batch, ['account_id', 'model_id'], $targetUpdate);
            }
            foreach ($quarantinedPairs as $pair) {
                DB::table('llm_execution_targets')
                    ->where('account_id', $pair['account_id'])
                    ->where('model_id', $pair['model_id'])
                    ->update([
                        'locally_enabled' => false,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
            }

            $quotaUpdate = [
                'window_5h_state',
                'window_5h_used_fraction',
                'window_5h_resets_at',
                'window_7d_state',
                'window_7d_used_fraction',
                'window_7d_resets_at',
                'extra_windows',
                'daily_budget_used_micros',
                'daily_budget_limit_micros',
                'cooldown_until',
                'probed_at',
                'synced_at',
            ];

            foreach (array_chunk(array_values($quotaRows), 500) as $batch) {
                DB::table('llm_account_quota_snapshots')->upsert($batch, ['account_id', 'quota_group'], $quotaUpdate);
            }

            $watermarks[$connection] = [
                'revision' => $revision,
                'observed_at' => $observedAt,
                'api_version' => $catalogMeta['api_version'] ?? '1.0',
                'capability_packs' => $catalogMeta['capability_packs'] ?? [],
                'validators' => $catalogMeta['validators'] ?? [],
                'server_features' => $catalogMeta['server_features'] ?? [],
            ];
            $provider->connection_config = $options->put('agenthub_catalog', $watermarks);
            $provider->save();
        });
    }

    /**
     * @param  list<CatalogTarget>  $targets
     * @return array<string, array{status: string, cooldown_until: ?string, active_inflight: ?int, max_concurrency: ?int}>
     */
    private function summarizeAccounts(array $targets): array
    {
        /** @var array<string, array{availabilities: list<string>, cooldowns: list<string>, active_inflight: ?int, max_concurrency: ?int}> $grouped */
        $grouped = [];

        foreach ($targets as $target) {
            $accountId = $target['account_id'];
            $grouped[$accountId] ??= [
                'availabilities' => [],
                'cooldowns' => [],
                'active_inflight' => null,
                'max_concurrency' => null,
            ];
            $grouped[$accountId]['availabilities'][] = $target['availability'];
            if (is_string($target['cooldown_until']) && $target['cooldown_until'] !== '') {
                $grouped[$accountId]['cooldowns'][] = $target['cooldown_until'];
            }
            $summary = $target['quota_summary'] ?? null;
            if (is_array($summary)) {
                $grouped[$accountId]['active_inflight'] = max(
                    $grouped[$accountId]['active_inflight'] ?? 0,
                    (int) $summary['active_inflight'],
                );
                $grouped[$accountId]['max_concurrency'] = max(1, (int) $summary['max_concurrency']);
            }
        }

        $result = [];
        foreach ($grouped as $accountId => $data) {
            $availabilities = $data['availabilities'];
            $hasReady = in_array('ready', $availabilities, true) || in_array('busy', $availabilities, true);
            $allCooldown = ! $hasReady && ! in_array('auth_expired', $availabilities, true) && ! in_array('disabled', $availabilities, true);
            $allAuthExpired = array_values(array_unique($availabilities)) === ['auth_expired'];

            $status = match (true) {
                $hasReady, $allCooldown => 'active',
                $allAuthExpired => 'auth_expired',
                default => 'disabled',
            };

            $cooldownUntil = null;
            if ($allCooldown && $data['cooldowns'] !== []) {
                $cooldowns = $data['cooldowns'];
                usort($cooldowns, static fn (string $a, string $b): int => new \DateTimeImmutable($a) <=> new \DateTimeImmutable($b));
                $cooldownUntil = $cooldowns[0];
            }

            $result[$accountId] = [
                'status' => $status,
                'cooldown_until' => $cooldownUntil,
                'active_inflight' => $data['active_inflight'],
                'max_concurrency' => $data['max_concurrency'],
            ];
        }

        return $result;
    }

    /**
     * @param  CatalogTarget  $target
     * @param  array{status: string, cooldown_until: ?string, active_inflight: ?int, max_concurrency: ?int}  $summary
     */
    private function upsertAccount(
        Provider $provider,
        string $connection,
        string $budgetAccount,
        string $observedAt,
        array $target,
        array $summary,
    ): LlmAccount {
        if (trim($budgetAccount) !== '') {
            DB::statement(
                'INSERT INTO llm_budget_accounts (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                 VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (account_id) DO NOTHING',
                [trim($budgetAccount), 'USD', 1, 'system:agenthub_sync', 'agenthub_catalog_sync'],
            );
        }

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
                'cooldown_until' => $summary['cooldown_until'],
                'is_available_remote' => true,
                'last_synced_at' => $observedAt,
            ];
            if (in_array($existing->status, self::SYNCABLE_ACCOUNT_STATUSES, true)) {
                $attributes['status'] = $summary['status'];
            }
            if ($summary['active_inflight'] !== null) {
                $attributes['active_inflight'] = $summary['active_inflight'];
            }
            if ($summary['max_concurrency'] !== null) {
                $attributes['max_concurrency'] = $summary['max_concurrency'];
            }
            if ($existing->billing_mode !== $target['billing_mode']) {
                if (is_string($rawTier) && self::isVerifiedTierForMode($target['billing_mode'], $rawTier)) {
                    $attributes['billing_tier'] = $rawTier;
                } else {
                    $attributes['billing_tier'] = 'unknown_unverified';
                    $attributes['locally_enabled'] = false;
                }
            } elseif ($existing->billing_tier === 'unknown_unverified' && is_string($rawTier) && self::isVerifiedTierForMode($target['billing_mode'], $rawTier)) {
                $attributes['billing_tier'] = $rawTier;
            } elseif (
                $rawTier === 'unknown_unverified'
                || (is_string($rawTier) && $rawTier !== '' && ! self::isVerifiedTierForMode($target['billing_mode'], $rawTier))
                || ! self::isVerifiedTierForMode($target['billing_mode'], $existing->billing_tier)
            ) {
                $attributes['billing_tier'] = 'unknown_unverified';
                $attributes['locally_enabled'] = false;
            }
            $existing->forceFill($attributes)->save();

            return $existing;
        }

        $label = $target['label'];
        if (LlmAccount::query()->where('label', $label)->exists()) {
            $label = $connection.':'.$label.':'.substr($target['account_id'], 0, 8);
        }

        if (is_string($rawTier) && self::isVerifiedTierForMode($target['billing_mode'], $rawTier)) {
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
            'status' => $summary['status'],
            'cooldown_until' => $summary['cooldown_until'],
            'active_inflight' => $summary['active_inflight'] ?? 0,
            'max_concurrency' => $summary['max_concurrency'] ?? 4,
            'is_available_remote' => true,
            'locally_enabled' => $locallyEnabled,
            'last_synced_at' => $observedAt,
        ]);

        return $created;
    }

    private static function isVerifiedTierForMode(string $billingMode, string $tier): bool
    {
        return LlmAccount::isVerifiedTierForMode($billingMode, $tier);
    }

    /**
     * @param  QuotaSummary  $summary
     * @return array<string, mixed>
     */
    private function buildQuotaSnapshotRow(
        string $accountId,
        string $quotaGroup,
        array $summary,
        ?string $cooldownUntil,
        string $observedAt,
    ): array {
        $window5h = $this->parseQuotaWindow($summary['window_5h'] ?? null);
        $window7d = $this->parseQuotaWindow($summary['window_7d'] ?? null);
        $extraWindows = is_array($summary['extra_windows'] ?? null) ? $summary['extra_windows'] : [];

        return [
            'account_id' => $accountId,
            'quota_group' => $quotaGroup,
            'window_5h_state' => $window5h['state'],
            'window_5h_used_fraction' => $window5h['used_fraction'],
            'window_5h_resets_at' => $window5h['resets_at'],
            'window_7d_state' => $window7d['state'],
            'window_7d_used_fraction' => $window7d['used_fraction'],
            'window_7d_resets_at' => $window7d['resets_at'],
            'extra_windows' => CanonicalJson::encode($extraWindows),
            'daily_budget_used_micros' => self::usdStringToMicros($summary['daily_budget_used_usd'] ?? null, allowZero: true),
            'daily_budget_limit_micros' => self::usdStringToMicros($summary['daily_budget_limit_usd'] ?? null, allowZero: false),
            'cooldown_until' => $cooldownUntil,
            'probed_at' => $summary['probed_at'] ?? null,
            'synced_at' => $observedAt,
        ];
    }

    /**
     * @param  QuotaWindow|null  $window
     * @return array{state: string, used_fraction: ?float, resets_at: ?string}
     */
    private function parseQuotaWindow(?array $window): array
    {
        if ($window === null) {
            return ['state' => 'unknown', 'used_fraction' => null, 'resets_at' => null];
        }

        $rawState = strtolower($window['window_state']);
        $state = match ($rawState) {
            'active', 'not_applicable', 'unknown' => $rawState,
            default => 'unknown',
        };

        $usedFraction = null;
        if ($state === 'active') {
            $usedFraction = max(0.0, min(1.0, (float) $window['used_ratio']));
        }

        return [
            'state' => $state,
            'used_fraction' => $usedFraction,
            'resets_at' => $window['resets_at'] ?? null,
        ];
    }

    private static function usdStringToMicros(?string $usd, bool $allowZero): ?int
    {
        if ($usd === null || trim($usd) === '') {
            return null;
        }

        $normalized = FinancialAmount::normalize(trim($usd));
        $micros = (int) bcmul($normalized, '1000000', 0);

        if ($micros < 0 || (! $allowZero && $micros === 0)) {
            return null;
        }

        return $micros;
    }

    private static function resolveContextWindowOverride(string $provider, string $modelId): ?int
    {
        if ($provider === 'agy') {
            return 512_000;
        }

        if ($provider === 'codex' && $modelId === 'gpt-6.1-sol') {
            return 500_000;
        }

        return null;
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
            ['cache_write_30m_per_1m', 'cache_write_30m_per_million_usd'],
            ['cache_write_12h_per_1m', 'cache_write_12h_per_million_usd'],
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
