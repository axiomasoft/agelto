<?php

declare(strict_types=1);

use App\Dto\Llm\AgentHub\ExecutionTargetSnapshot;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Services\Llm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

pest()->group('analysis-execution', 'provider-and-worker-recovery');

test('платная цель AgentHub принимает вложение только с поддержкой вложений и нормализации', function (array $capabilities): void {
    $account = new LlmAccount;
    $account->forceFill([
        'execution_via' => 'agenthub_api',
        'billing_mode' => 'metered_api',
    ]);
    $model = new LlmModel;
    $model->forceFill([
        'capabilities' => [],
    ]);
    $target = new ExecutionTarget;
    $target->forceFill([
        'allowed_efforts' => [],
        'capabilities_override' => $capabilities,
    ]);
    $target->setRelation('account', $account);
    $target->setRelation('model', $model);

    expect(fn () => ExecutionTargetSnapshot::select($target, null, true))
        ->toThrow(InvalidArgumentException::class, 'Цель AgentHub не поддерживает этот режим, усилие или условия тарификации.');
})->with([
    'нет нормализации' => [['supports_attachments' => true]],
    'нормализация отключена' => [['supports_attachments' => true, 'normalized_files' => false]],
    'вложения отключены' => [['supports_attachments' => false, 'normalized_files' => true]],
]);

test('каталог скрывает недоступную учётку для новых запусков и хранит снимок старого запуска', function (string $availability): void {
    $wire = new WireFixture;
    try {
        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        $updated = AgentHubFixtures::catalog(2);
        $updated['targets'][0]['availability'] = $availability;
        AgentHubFixtures::json($wire, '/v1/catalog', $updated);

        $sync = app(AgentHubCatalogSynchronizer::class);
        expect($sync->sync())->toBe(1);
        $target = ExecutionTarget::query()->selectable()->sole();
        $context = ExecutionTargetSnapshot::select($target, 'low', true)
            ->context(AgentHubConnection::configured('default'), 'attached_document_dialogue');
        AgentHubFixtures::tickRemote($target->id);

        expect($sync->sync())->toBe(1)
            ->and($target->fresh()->getAttribute('availability'))->toBe($availability)
            ->and($target->fresh()->is_available_remote)->toBeFalse()
            ->and(ExecutionTarget::query()->selectable()->exists())->toBeFalse()
            ->and(fn () => DB::transaction(fn () => app(ExecutionTargetRepository::class)->selectable($target->id)))
            ->toThrow(InvalidArgumentException::class);
        $restored = app(AnalysisProviderConnections::class)->for(PinnedLlmContext::restore($context->json));
        expect($restored->context->options['remote_account_id'])->toBe(AgentHubFixtures::ACCOUNT)
            ->and($restored->context->model)->toBe($target->remote_model_id)
            ->and(ExecutionTarget::query()->sole()->id)->toBe($target->id);
    } finally {
        $wire->stop();
    }
})->with(['истекла авторизация' => 'auth_expired', 'учётка отключена' => 'disabled']);

test('сбой каталога сохраняет кэш, исчезнувшая модель скрывается, её снимок восстанавливается', function (): void {
    $wire = new WireFixture;
    try {
        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        $wire->respond('/v1/catalog', 'temporarily unavailable', 503);
        AgentHubFixtures::json($wire, '/v1/catalog', [...AgentHubFixtures::catalog(2), 'targets' => []]);

        $periods = DB::table('llm_budget_periods')->count();
        $sync = app(AgentHubCatalogSynchronizer::class);
        expect($sync->sync())->toBe(1);
        $target = ExecutionTarget::query()->sole();
        $context = ExecutionTargetSnapshot::select($target, 'low', true)
            ->context(AgentHubConnection::configured('default'), 'attached_document_dialogue');
        $target->locally_enabled = false;
        $target->save();
        $before = $target->fresh()->getAttributes();

        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
        expect(fn () => $sync->sync())->toThrow(RuntimeException::class)
            ->and($target->fresh()->getAttributes())->toBe($before);

        foreach (['pxm_route_health', 'pxm_route_target_health', 'pxm_profile_health', 'pxm_target_health'] as $table) {
            DB::table($table)->update($table === 'pxm_target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed']);
        }
        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
        expect($sync->sync())->toBe(0)
            ->and($target->fresh()->is_available_remote)->toBeFalse()
            ->and($target->fresh()->locally_enabled)->toBeFalse()
            ->and(DB::table('llm_budget_periods')->count())->toBe($periods);
        expect(fn () => DB::transaction(fn () => app(ExecutionTargetRepository::class)->selectable($target->id)))
            ->toThrow(InvalidArgumentException::class);
        $restored = app(AnalysisProviderConnections::class)->for(PinnedLlmContext::restore($context->json));
        expect($restored->context->options['remote_account_id'])->toBe(AgentHubFixtures::ACCOUNT)
            ->and($restored->context->thinking['effort'])->toBe('low')
            ->and($restored->pricing->upperBound)->toBe('0.00000000');
    } finally {
        $wire->stop();
    }
});
