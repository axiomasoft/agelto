<?php

declare(strict_types=1);

namespace Database\Seeders;

use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Идемпотентный сидер метаданных LLM-аккаунтов, бюджетных счетов и таргетов без секретов и API-ключей.
 *
 * Использует строго `firstOrCreate` / `ON CONFLICT DO NOTHING`, не делает `truncate`,
 * не удаляет чужие записи и не перезаписывает операторские правки.
 */
final class LlmWorkspaceAccountsSeeder extends Seeder
{
    /**
     * Справочные бюджетные счета (финансовые периоды и лимиты открывает оператор отдельно).
     *
     * @var list<array{account_id: string, currency: string, unknown_count_threshold: int, reason: string}>
     */
    public const array BUDGET_ACCOUNTS = [
        [
            'account_id' => 'agenthub-default',
            'currency' => 'USD',
            'unknown_count_threshold' => 1,
            'reason' => 'agenthub_default_budget_account',
        ],
        [
            'account_id' => 'openai-estimates',
            'currency' => 'USD',
            'unknown_count_threshold' => 1,
            'reason' => 'openai_estimates_budget_account',
        ],
    ];

    /**
     * Аккаунты без секретов (API-ключи задаются исключительно через env / `credential_key`).
     *
     * @var list<array{
     *   provider_code: string,
     *   execution_via: string,
     *   credential_key: ?string,
     *   label: string,
     *   budget_account_id: string,
     *   billing_mode: string,
     *   billing_tier: string,
     *   max_concurrency: int,
     *   targets: list<array{model_key: string, quota_group: string, priority: int, locally_enabled: bool}>
     * }>
     */
    public const array ACCOUNTS = [
        [
            'provider_code' => 'agenthub',
            'execution_via' => 'agenthub_cli',
            'credential_key' => null,
            'label' => 'agy-local@agelto.dev',
            'budget_account_id' => 'agenthub-default',
            'billing_mode' => 'subscription_quota',
            'billing_tier' => 'subscription_pro',
            'max_concurrency' => 5,
            'targets' => [
                ['model_key' => 'gemini-4-hydrogen', 'quota_group' => 'gemini', 'priority' => 10, 'locally_enabled' => true],
                ['model_key' => 'gemini-4-neon', 'quota_group' => 'gemini', 'priority' => 10, 'locally_enabled' => true],
            ],
        ],
        [
            'provider_code' => 'agenthub',
            'execution_via' => 'agenthub_cli',
            'credential_key' => null,
            'label' => 'grok-local@agelto.dev',
            'budget_account_id' => 'agenthub-default',
            'billing_mode' => 'subscription_quota',
            'billing_tier' => 'subscription_pro',
            'max_concurrency' => 5,
            'targets' => [
                ['model_key' => 'grok-4.7', 'quota_group' => 'grok', 'priority' => 10, 'locally_enabled' => true],
            ],
        ],
        [
            'provider_code' => 'openai',
            'execution_via' => 'direct_api',
            'credential_key' => 'openai',
            'label' => 'openai-estimates',
            'budget_account_id' => 'openai-estimates',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'max_concurrency' => 30,
            'targets' => [
                ['model_key' => 'gpt-6-luna', 'quota_group' => 'openai', 'priority' => 10, 'locally_enabled' => true],
                ['model_key' => 'gpt-6.1-terra', 'quota_group' => 'openai', 'priority' => 20, 'locally_enabled' => true],
                ['model_key' => 'gpt-6.2-sol', 'quota_group' => 'openai', 'priority' => 40, 'locally_enabled' => true],
                ['model_key' => 'gpt-6.1-sol', 'quota_group' => 'openai', 'priority' => 45, 'locally_enabled' => true],
                ['model_key' => 'gpt-6.2-astra', 'quota_group' => 'openai', 'priority' => 60, 'locally_enabled' => true],
            ],
        ],
    ];

    public function run(): void
    {
        $this->call(LlmCatalogSeeder::class);

        DB::transaction(function (): void {
            foreach (self::BUDGET_ACCOUNTS as $budget) {
                DB::statement(
                    'INSERT INTO llm_budget_accounts (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                     VALUES (?, ?, ?, ?, ?)
                     ON CONFLICT (account_id) DO NOTHING',
                    [
                        $budget['account_id'],
                        $budget['currency'],
                        $budget['unknown_count_threshold'],
                        'seeder:llm_workspace_accounts',
                        $budget['reason'],
                    ],
                );
            }

            $providersByCode = Provider::query()->get()->keyBy('code');
            $modelsByKey = LlmModel::query()->get()->keyBy('model_key');

            foreach (self::ACCOUNTS as $entry) {
                /** @var Provider|null $provider */
                $provider = $providersByCode->get($entry['provider_code']);
                if ($provider === null) {
                    continue;
                }

                $account = LlmAccount::query()->firstOrCreate(
                    [
                        'provider_id' => $provider->id,
                        'execution_via' => $entry['execution_via'],
                        'label' => $entry['label'],
                    ],
                    [
                        'id' => (string) Str::uuid7(),
                        'credential_key' => $entry['credential_key'],
                        'budget_account_id' => $entry['budget_account_id'],
                        'billing_mode' => $entry['billing_mode'],
                        'billing_tier' => $entry['billing_tier'],
                        'status' => 'active',
                        'max_concurrency' => $entry['max_concurrency'],
                        'is_available_remote' => true,
                        'locally_enabled' => true,
                    ],
                );

                foreach ($entry['targets'] as $targetSpec) {
                    /** @var LlmModel|null $model */
                    $model = $modelsByKey->get($targetSpec['model_key']);
                    if ($model === null) {
                        continue;
                    }

                    ExecutionTarget::query()->firstOrCreate(
                        [
                            'account_id' => $account->id,
                            'model_id' => $model->id,
                        ],
                        [
                            'id' => (string) Str::uuid7(),
                            'remote_model_id' => $model->model_key,
                            'quota_group' => $targetSpec['quota_group'],
                            'allowed_efforts' => $model->allowed_efforts,
                            'default_effort' => $model->default_effort,
                            'capabilities_override' => [],
                            'availability' => 'ready',
                            'priority' => $targetSpec['priority'],
                            'is_available_remote' => true,
                            'locally_enabled' => $targetSpec['locally_enabled'],
                        ],
                    );
                }
            }
        });
    }
}
