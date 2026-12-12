<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\FinancialFixtures;

pest()->group('provider-financial-ledger', 'analysis-execution');

test('два реальных PG-воркера через SmartTargetResolver::resolveAndReserve не превышают дневной и 10-минутный лимит', function (): void {
    try {
        FinancialFixtures::reset();
        DB::table('llm_execution_targets')->delete();
        DB::table('llm_accounts')->delete();
        DB::table('llm_routing_policies')->delete();
        (new LlmCatalogSeeder)->run();

        $openai = Provider::query()->where('code', 'openai')->sole();
        $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('oai-concurrent-2w', 'USD', 10, null, 'test', '2-worker concurrency test');
        $period = $finance->openPeriod('oai-concurrent-2w', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        // Tight $1.50 daily and 10-minute budget; each request costs $1.00 (100k output tokens * $10/1M)
        $account = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'oai-concurrent-2w',
            'credential_key' => 'openai',
            'budget_account_id' => 'oai-concurrent-2w',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'status' => 'active',
            'credit_deposited_micros' => 10_000_000,
            'daily_budget_micros' => 1_500_000,
            'ten_min_spend_guard_micros' => 1_500_000,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);

        ExecutionTarget::query()->create([
            'account_id' => $account->id,
            'model_id' => $sol->id,
            'remote_model_id' => $sol->model_key,
            'quota_group' => $sol->vendor,
            'allowed_efforts' => $sol->allowed_efforts,
            'default_effort' => $sol->default_effort,
            'availability' => 'ready',
            'priority' => 10,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);

        DB::table('llm_routing_policies')
            ->where('model_id', $sol->id)
            ->where('purpose', 'extraction')
            ->where('complexity_tier', 'medium')
            ->update(['max_output_tokens' => 128_000]);

        $workerCode = static function (string $seed) use ($period): string {
            return '$resolver = app(\ControLlm\Application\Routing\SmartTargetResolver::class);'
                .'$requests = app(\ControLlm\Infrastructure\Repositories\Request\RequestRepository::class);'
                .'$req = new \ControLlm\Domain\Dto\Routing\TargetSelectionRequest(docType: "estimate", purpose: \App\Enums\Procurement\Ai\TaskPurpose::Rows, tier: \ControLlm\Domain\Enums\ComplexityTier::Medium, estimatedInputTokens: 0, estimatedOutputTokens: 100000, pageCount: 10, expectedPrefixReuses: 1);'
                .'$pid = \Illuminate\Support\Facades\DB::selectOne("SELECT pg_backend_pid() AS id")->id;'
                .'$res = $resolver->resolveAndReserve($req, function (\ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget $t) use ($requests): void {'
                .'    $seed = '.var_export($seed, true).';'
                .'    $plan = new \ControLlm\Application\Execution\ProviderOperationPlan('
                .'        new \ControLlm\Domain\Dto\Requests\RequestIdentity(hash("sha256", "r:".$seed), hash("sha256", "i:".$seed), \ControLlm\Domain\Enums\OperationPurpose::Generate, 0, (string) \Illuminate\Support\Str::uuid7()),'
                .'        \ControLlm\Application\Routing\SmartTargetResolver::toPinnedContext($t),'
                .'        $t->pricing,'
                .'        "concurrent:".$seed,'
                .'    );'
                .'    $requests->authorize($plan, (string) \Illuminate\Support\Str::uuid7(), 1, '.var_export($period, true).');'
                .'});'
                .'return ["admitted" => ! ($res instanceof '.AllTargetsExhausted::class.'), "pid" => $pid];';
        };

        $results = ConcurrentTransactions::concurrently([
            'worker1' => $workerCode('w1'),
            'worker2' => $workerCode('w2'),
        ]);

        expect($results['worker1']['pid'])->not->toBe($results['worker2']['pid']);

        $admittedCount = ($results['worker1']['admitted'] ? 1 : 0) + ($results['worker2']['admitted'] ? 1 : 0);
        expect($admittedCount)->toBe(1)
            ->and(DB::table('llm_budget_reservations')->where('state', 'reserved')->count())->toBe(1)
            ->and($account->fresh()->ledger_reserved_micros)->toBe(1_000_000)
            ->and(app(AccountSpendWindowReader::class)->accountDailySpentMicros($account->fresh(), CarbonImmutable::now('UTC')))->toBe('1000000');
    } finally {
        DB::table('llm_execution_targets')->delete();
        DB::table('llm_accounts')->delete();
        DB::table('llm_routing_policies')->delete();
        DB::statement('TRUNCATE llm_provider_requests,llm_provider_calls,llm_budget_reservations,llm_budget_periods,llm_budget_accounts CASCADE');
    }
});

test('конкурентные resolveAndReserve и прямые authorize соблюдают единый канонический порядок блокировок без deadlock', function (): void {
    try {
        FinancialFixtures::reset();
        DB::table('llm_execution_targets')->delete();
        DB::table('llm_accounts')->delete();
        DB::table('llm_routing_policies')->delete();
        (new LlmCatalogSeeder)->run();

        $openai = Provider::query()->where('code', 'openai')->sole();
        $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('oai-canon-order', 'USD', 10, null, 'test', 'Canonical lock order test');
        $period = $finance->openPeriod('oai-canon-order', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        $account = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'oai-canon-order',
            'credential_key' => 'openai',
            'budget_account_id' => 'oai-canon-order',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'status' => 'active',
            'credit_deposited_micros' => 10_000_000,
            'daily_budget_micros' => 1_500_000,
            'ten_min_spend_guard_micros' => 1_500_000,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);

        ExecutionTarget::query()->create([
            'account_id' => $account->id,
            'model_id' => $sol->id,
            'remote_model_id' => $sol->model_key,
            'quota_group' => $sol->vendor,
            'allowed_efforts' => $sol->allowed_efforts,
            'default_effort' => $sol->default_effort,
            'availability' => 'ready',
            'priority' => 10,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);

        DB::table('llm_routing_policies')
            ->where('model_id', $sol->id)
            ->where('purpose', 'extraction')
            ->where('complexity_tier', 'medium')
            ->update(['max_output_tokens' => 128_000]);

        $resolverWorker = '$resolver = app(\ControLlm\Application\Routing\SmartTargetResolver::class);'
            .'$requests = app(\ControLlm\Infrastructure\Repositories\Request\RequestRepository::class);'
            .'$req = new \ControLlm\Domain\Dto\Routing\TargetSelectionRequest(docType: "estimate", purpose: \App\Enums\Procurement\Ai\TaskPurpose::Rows, tier: \ControLlm\Domain\Enums\ComplexityTier::Medium, estimatedInputTokens: 0, estimatedOutputTokens: 100000, pageCount: 10, expectedPrefixReuses: 1);'
            .'$res = $resolver->resolveAndReserve($req, function (\ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget $t) use ($requests): void {'
            .'    $plan = new \ControLlm\Application\Execution\ProviderOperationPlan('
            .'        new \ControLlm\Domain\Dto\Requests\RequestIdentity(hash("sha256", "r:canon1"), hash("sha256", "i:canon1"), \ControLlm\Domain\Enums\OperationPurpose::Generate, 0, (string) \Illuminate\Support\Str::uuid7()),'
            .'        \ControLlm\Application\Routing\SmartTargetResolver::toPinnedContext($t),'
            .'        $t->pricing,'
            .'        "canon:w1",'
            .'    );'
            .'    $requests->authorize($plan, (string) \Illuminate\Support\Str::uuid7(), 1, '.var_export($period, true).');'
            .'});'
            .'return ["admitted" => ! ($res instanceof '.AllTargetsExhausted::class.')];';

        $directAuthorizeWorker = '$requests = app(\ControLlm\Infrastructure\Repositories\Request\RequestRepository::class);'
            .'$ctx = new \ControLlm\Domain\Dto\Requests\PinnedLlmContext("openai", "oai-canon-order", "v1", "gpt-6.2-sol", "responses", ["max_output_tokens" => 100000], ["effort" => "medium"], '.var_export($account->id, true).');'
            .'$pricing = new \ControLlm\Domain\Dto\Requests\PricingSnapshot("USD", "catalog:canon", \ControLlm\Domain\Enums\OperationPurpose::Generate, 0, 100000, 0, true, 0, 10000000, 0, 0, 0, 0, 0, "catalog:canon", "2099-01-01T00:00:00Z");'
            .'$plan = new \ControLlm\Application\Execution\ProviderOperationPlan('
            .'    new \ControLlm\Domain\Dto\Requests\RequestIdentity(hash("sha256", "r:canon2"), hash("sha256", "i:canon2"), \ControLlm\Domain\Enums\OperationPurpose::Generate, 0, (string) \Illuminate\Support\Str::uuid7()),'
            .'    $ctx, $pricing, "canon:w2"'
            .');'
            .'try {'
            .'    \Illuminate\Support\Facades\DB::transaction(fn () => $requests->authorize($plan, (string) \Illuminate\Support\Str::uuid7(), 1, '.var_export($period, true).'));'
            .'    return ["admitted" => true];'
            .'} catch (\ControLlm\Errors\OperationDenied) {'
            .'    return ["admitted" => false];'
            .'}';

        $results = ConcurrentTransactions::concurrently([
            'resolver' => $resolverWorker,
            'direct_authorize' => $directAuthorizeWorker,
        ]);

        expect(($results['resolver']['admitted'] ? 1 : 0) + ($results['direct_authorize']['admitted'] ? 1 : 0))->toBe(1)
            ->and(DB::table('llm_budget_reservations')->where('state', 'reserved')->count())->toBe(1)
            ->and($account->fresh()->ledger_reserved_micros)->toBe(1_000_000);
    } finally {
        DB::table('llm_execution_targets')->delete();
        DB::table('llm_accounts')->delete();
        DB::table('llm_routing_policies')->delete();
        DB::statement('TRUNCATE llm_provider_requests,llm_provider_calls,llm_budget_reservations,llm_budget_periods,llm_budget_accounts CASCADE');
    }
});
