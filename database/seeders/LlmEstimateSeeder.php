<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\Config\LlmAccountManifest;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Аккаунты и выбор моделей для смет из списка LLM. Финансовые периоды открывает оператор.
 *
 * @phpstan-import-type Account from LlmAccountManifest
 */
final class LlmEstimateSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->call(LlmCatalogSeeder::class);
            /** @var array<string, Account> $accounts */
            $accounts = config()->array('llm.estimate_accounts');
            foreach ($accounts as $alias => $entry) {
                $provider = Provider::query()->where('code', $entry['provider'])
                    ->where('transport_kind', 'direct_api')->lockForUpdate()->sole();
                if (config()->string('llm.credentials.'.$alias, '') === '') {
                    throw new \RuntimeException('Для аккаунта LLM требуется переменная '.$entry['key_env'].'.');
                }
                $account = LlmAccount::query()->where('provider_id', $provider->id)->where('execution_via', 'direct_api')
                    ->where(function ($query) use ($provider, $alias): void {
                        $query->where('credential_key', $alias);
                        if ($alias === $provider->code) {
                            $query->orWhereNull('credential_key');
                        }
                    })->orderBy('id')->first();
                $account ??= LlmAccount::query()->create([
                    'provider_id' => $provider->id, 'execution_via' => 'direct_api',
                    'credential_key' => $alias, 'label' => match ($entry['provider']) {
                        'openai' => 'OpenAI', 'gemini' => 'Google Gemini', default => $entry['provider'],
                    }.($alias === $entry['provider'] ? ' · разбор смет' : ' · '.$alias),
                    'budget_account_id' => $alias.'-estimates', 'billing_mode' => 'metered_api', 'max_concurrency' => 1,
                ]);
                app(ExecutionTargetRepository::class)->provisionDirectApi(accountId: $account->id);
            }

            /** @var array<string, list<string>> $modelsByPurpose */
            $modelsByPurpose = config()->array('llm.estimate_models');
            $policies = LlmRoutingPolicy::query()->with('model')
                ->whereIn('scope_key', ['any', 'estimate'])
                ->whereIn('purpose', array_keys($modelsByPurpose))
                ->get();
            foreach ($policies as $policy) {
                $active = $policy->preferred_execution_via === 'direct_api'
                    && in_array($policy->model->model_key, $modelsByPurpose[$policy->purpose], true);
                if ($policy->is_active !== $active) {
                    $policy->update(['is_active' => $active]);
                }
            }
        });
    }
}
