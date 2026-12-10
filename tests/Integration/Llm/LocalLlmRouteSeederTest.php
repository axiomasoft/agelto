<?php

declare(strict_types=1);

use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\LocalLlmRouteSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Bindings\BindingQueries;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\SettingChange;
use Proxyma\Domain\Policy\SettingPatch;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;

function resetLocalLlmSeederTables(): void
{
    $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = current_schema() AND tablename LIKE 'pxm\_%' ESCAPE '\'");
    $names = array_map(static fn ($row): string => '"'.$row->tablename.'"', $tables);
    $names = array_merge($names, [
        'prc_proxyma_target_links',
        'llm_execution_targets',
        'llm_accounts',
        'llm_routing_policies',
        'llm_models',
        'llm_providers',
        'users',
        'azg_permissions',
        'azg_role_grants',
        'azg_permission_grants',
        'azg_subject_revisions',
        'azg_panel_state',
    ]);
    DB::statement('TRUNCATE '.implode(', ', $names).' CASCADE');
}

beforeEach(function (): void {
    resetLocalLlmSeederTables();
});

afterEach(function (): void {
    Auth::forgetGuards();
    resetLocalLlmSeederTables();
});

test('LocalLlmRouteSeeder устанавливает таймаут 180_000 мс и обновляет устаревшие привязки с 40_000 мс', function (): void {
    $this->seed(LlmCatalogSeeder::class);
    $operator = User::factory()->create();
    $operator->assignRole(SuperAdminRole::class);
    config([
        'llm.route_seed_operator' => (string) $operator->id,
        'llm.estimate_accounts' => [
            'openai' => ['provider' => 'openai', 'key_env' => 'OPENAI_API_KEY', 'local_router' => true],
        ],
    ]);

    app()->detectEnvironment(static fn (): string => 'local');
    try {
        $this->seed(LocalLlmRouteSeeder::class);

        $queries = app(BindingQueries::class);
        $subject = new SubjectRef(TenantKey::system(), 'provider', 'openai');

        Auth::onceUsingId($operator->id);
        try {
            $binding = $queries->findBinding($subject, 'agelto.provider', 'llm');
            expect($binding)->not->toBeNull()
                ->and($binding?->patch->changes['timeout.read_ms']?->value)->toBe(120_000)
                ->and($binding?->patch->changes['timeout.total_ms']?->value)->toBe(180_000);

            // Имитируем ранее засеянную привязку со старым ограничением 40_000 мс.
            app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand(
                $subject,
                $binding->routeProfileId,
                'llm.local',
                new CatalogMutationActor((string) $operator->id, 'old 40s limit', $binding->revision, 'test-old-40s'),
                'agelto.provider',
                'llm',
                new SettingPatch(1, array_replace($binding->patch->changes, [
                    'timeout.read_ms' => SettingChange::set(40_000),
                    'timeout.total_ms' => SettingChange::set(40_000),
                ])),
            ));
        } finally {
            Auth::forgetGuards();
        }

        $this->seed(LocalLlmRouteSeeder::class);

        Auth::onceUsingId($operator->id);
        try {
            $updated = $queries->findBinding($subject, 'agelto.provider', 'llm');
            expect($updated?->patch->changes['timeout.read_ms']?->value)->toBe(120_000)
                ->and($updated?->patch->changes['timeout.total_ms']?->value)->toBe(180_000);
        } finally {
            Auth::forgetGuards();
        }
    } finally {
        Auth::forgetGuards();
        app()->detectEnvironment(static fn (): string => 'testing');
    }
});
