<?php

declare(strict_types=1);

use ControLlm\Filament\Pages\PromptCompositionPage;
use Illuminate\Support\Facades\Artisan;

function adminRouteInventory(): array
{
    Artisan::call('route:list', [
        '--path' => 'admin',
        '--json' => true,
    ]);

    /** @var list<array{method: string, uri: string, name: string, action: string}> $routes */
    $routes = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    return array_map(
        static fn (array $route): array => [
            'method' => $route['method'],
            'uri' => $route['uri'],
            'name' => $route['name'],
            'action' => $route['action'],
        ],
        $routes,
    );
}

function committedAdminRouteInventory(): array
{
    $matrix = file_get_contents(base_path('tests/Fixtures/ProcessCore/historical/P9-admin-route-role-matrix.md'));

    preg_match_all(
        '/^\| `(?<method>[^`]+)` \| `(?<uri>[^`]+)` \| `(?<name>[^`]+)` \| `(?<action>[^`]+)` \|$/m',
        $matrix,
        $matches,
        PREG_SET_ORDER,
    );

    return array_map(
        static fn (array $route): array => [
            'method' => $route['method'],
            'uri' => $route['uri'],
            'name' => $route['name'],
            'action' => $route['action'],
        ],
        $matches,
    );
}

/**
 * Маршруты, добавленные после неизменяемого снимка матрицы (authentic61): исторический fixture
 * не переписывается, расширения объявляются здесь явно и поштучно.
 *
 * @return list<array{method: string, uri: string, name: string, action: string}>
 */
function declaredAdminRouteExtensions(): array
{
    $routes = [
        ['procurement/discovery/types', 'filament.admin.resources.procurement.discovery.types', 'App\Filament\Resources\Procurement\Discovery\Pages\ListTypes'],
        ['procurement/discovery', 'filament.admin.resources.procurement.discovery.index', 'App\Filament\Resources\Procurement\Discovery\Pages\ListAnalyses'],
        ['ops-incidents', 'filament.admin.pages.ops-incidents', 'App\Filament\Pages\Ops\OpsIncidents'],
        ['procurement/ai/{catalog}/{path?}', 'filament.admin.ai.legacy-catalog', 'Closure'],
        ['organization/organizations', 'filament.admin.resources.organization.organizations.index', 'App\Filament\Resources\Organization\Organizations\Pages\ListOrganizations'],
        ['organization/organizations/{record}', 'filament.admin.resources.organization.organizations.view', 'App\Filament\Resources\Organization\Organizations\Pages\ViewOrganization'],
        ['estimate-pipeline-control', 'filament.admin.pages.estimate-pipeline-control', 'App\Filament\Pages\EstimatePipelineControlPage'],
        ['cleanup', 'filament.admin.pages.cleanup', 'App\Filament\Pages\CleanupPage'],
        ['pipeline-settings', 'filament.admin.pages.pipeline-settings', 'App\Filament\Pages\PipelineSettingsPage'],
        ['procurement/documents', 'filament.admin.resources.procurement.documents.index', 'App\Filament\Resources\Procurement\Documents\Pages\ListDocuments'],
        ['procurement/documents/{record}', 'filament.admin.resources.procurement.documents.view', 'App\Filament\Resources\Procurement\Documents\Pages\ViewDocument'],
        ['procurement/estimates/{estimate}/download', 'filament.admin.procurement.estimates.download', 'App\Http\Controllers\Procurement\DownloadEstimateController'],
        ['procurement/documents/{document}/download', 'filament.admin.procurement.documents.download', 'App\Http\Controllers\Procurement\DownloadDocumentController'],
        ['procurement/ai/execution-targets', 'filament.admin.resources.procurement.ai.execution-targets.index', 'ControLlm\Filament\Resources\ExecutionTargets\Pages\ListExecutionTargets'],
        ['procurement/ai/llm-accounts', 'filament.admin.resources.procurement.ai.llm-accounts.index', 'ControLlm\Filament\Resources\LlmAccounts\Pages\ListLlmAccounts'],
        ['procurement/ai/llm-accounts/create', 'filament.admin.resources.procurement.ai.llm-accounts.create', 'ControLlm\Filament\Resources\LlmAccounts\Pages\CreateLlmAccount'],
        ['procurement/ai/llm-accounts/{record}', 'filament.admin.resources.procurement.ai.llm-accounts.view', 'ControLlm\Filament\Resources\LlmAccounts\Pages\ViewLlmAccount'],
        ['procurement/ai/llm-accounts/{record}/edit', 'filament.admin.resources.procurement.ai.llm-accounts.edit', 'ControLlm\Filament\Resources\LlmAccounts\Pages\EditLlmAccount'],
        ['procurement/ai/llm-models', 'filament.admin.resources.procurement.ai.llm-models.index', 'ControLlm\Filament\Resources\LlmModels\Pages\ListLlmModels'],
        ['procurement/ai/llm-models/create', 'filament.admin.resources.procurement.ai.llm-models.create', 'ControLlm\Filament\Resources\LlmModels\Pages\CreateLlmModel'],
        ['procurement/ai/llm-models/{record}/edit', 'filament.admin.resources.procurement.ai.llm-models.edit', 'ControLlm\Filament\Resources\LlmModels\Pages\EditLlmModel'],
        ['procurement/ai/llm-routing-policies', 'filament.admin.resources.procurement.ai.llm-routing-policies.index', 'ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ListLlmRoutingPolicies'],
        ['procurement/ai/llm-routing-policies/create', 'filament.admin.resources.procurement.ai.llm-routing-policies.create', 'ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\CreateLlmRoutingPolicy'],
        ['procurement/ai/llm-routing-policies/{record}', 'filament.admin.resources.procurement.ai.llm-routing-policies.view', 'ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ViewLlmRoutingPolicy'],
        ['procurement/ai/llm-routing-policies/{record}/edit', 'filament.admin.resources.procurement.ai.llm-routing-policies.edit', 'ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\EditLlmRoutingPolicy'],
        ['procurement/ai/parsing-dictionaries', 'filament.admin.resources.procurement.ai.parsing-dictionaries.index', 'App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ListParsingDictionaries'],
        ['procurement/ai/parsing-dictionaries/create', 'filament.admin.resources.procurement.ai.parsing-dictionaries.create', 'App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\CreateParsingDictionary'],
        ['procurement/ai/parsing-dictionaries/{record}', 'filament.admin.resources.procurement.ai.parsing-dictionaries.view', 'App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ViewParsingDictionary'],
        ['procurement/ai/parsing-dictionaries/{record}/edit', 'filament.admin.resources.procurement.ai.parsing-dictionaries.edit', 'App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\EditParsingDictionary'],
        ['procurement/estimates/{record}/compare', 'filament.admin.resources.procurement.estimates.compare', 'App\Filament\Resources\Procurement\Estimates\Pages\CompareEstimateRunsPage'],
        ['workstations', 'filament.admin.resources.workstations.index', 'BrowseHub\Filament\Resources\Workstations\Pages\ListWorkstations'],
        ['workstations/{record}', 'filament.admin.resources.workstations.view', 'BrowseHub\Filament\Resources\Workstations\Pages\ViewWorkstation'],
        ['procurement/process/control-scopes', 'filament.admin.resources.procurement.process.control-scopes.index', 'App\Filament\Resources\Procurement\Process\ControlScopes\Pages\ListControlScopes'],
        ['procurement/process/incidents', 'filament.admin.resources.procurement.process.incidents.index', 'App\Filament\Resources\Procurement\Process\Incidents\Pages\ListIncidents'],
        ['procurement/process/runs/process-runs', 'filament.admin.resources.procurement.process.runs.process-runs.index', 'App\Filament\Resources\Procurement\Process\Runs\Pages\ListProcessRuns'],
        ['procurement/process/work/work-items', 'filament.admin.resources.procurement.process.work.work-items.index', 'App\Filament\Resources\Procurement\Process\Work\Pages\ListWorkItems'],
        ['procurement/platform/parsing-rule-sets', 'filament.admin.resources.procurement.platform.parsing-rule-sets.index', 'App\Filament\Resources\Procurement\Platform\ParsingRuleSets\Pages\ListParsingRuleSets'],
        ['procurement/platform/parsing-rule-sets/create', 'filament.admin.resources.procurement.platform.parsing-rule-sets.create', 'App\Filament\Resources\Procurement\Platform\ParsingRuleSets\Pages\CreateParsingRuleSet'],
        ['procurement/platform/parsing-rule-sets/{record}', 'filament.admin.resources.procurement.platform.parsing-rule-sets.view', 'App\Filament\Resources\Procurement\Platform\ParsingRuleSets\Pages\ViewParsingRuleSet'],
        ['proxyma/attempts', 'filament.admin.pages.proxyma.attempts', 'Proxyma\Filament\Pages\Operations\AttemptsPage'],
        ['proxyma/audit', 'filament.admin.pages.proxyma.audit', 'Proxyma\Filament\Pages\Operations\AuditPage'],
        ['proxyma/bindings', 'filament.admin.pages.proxyma.bindings', 'Proxyma\Filament\Pages\Policy\BindingsPage'],
        ['proxyma/budgets', 'filament.admin.pages.proxyma.budgets', 'Proxyma\Filament\Pages\Budgets\BudgetsPage'],
        ['proxyma/endpoints', 'filament.admin.pages.proxyma.endpoints', 'Proxyma\Filament\Resources\Pages\Endpoints'],
        ['proxyma/health', 'filament.admin.pages.proxyma.health', 'Proxyma\Filament\Pages\Health\HealthPage'],
        ['proxyma/policy-inspector', 'filament.admin.pages.proxyma.policy-inspector', 'Proxyma\Filament\Pages\Policy\PolicyInspector'],
        ['proxyma/profiles', 'filament.admin.pages.proxyma.profiles', 'Proxyma\Filament\Resources\Pages\RouteProfiles'],
        ['proxyma/routes', 'filament.admin.pages.proxyma.routes', 'Proxyma\Filament\Resources\Pages\Routes'],
    ];

    return array_map(
        static fn (array $route): array => ['method' => 'GET|HEAD', 'uri' => 'admin/'.$route[0], 'name' => $route[1], 'action' => $route[2]],
        $routes,
    );
}

test('runtime admin routes exactly match committed resource and role matrix', function (): void {
    $runtimeRoutes = adminRouteInventory();
    $historical = committedAdminRouteInventory();
    $retired = [
        'filament.admin.pages.crawler-proxy-settings',
        'filament.admin.resources.procurement.crawler.proxies.index',
        'filament.admin.resources.procurement.crawler.proxies.create',
        'filament.admin.resources.procurement.crawler.proxies.edit',
        'filament.admin.resources.direct-grants.index',
        'filament.admin.resources.direct-grants.create',
        'filament.admin.pages.doctor-page',
        'filament.admin.resources.roles.index',
        'filament.admin.resources.roles.create',
        'filament.admin.resources.roles.edit',
        'filament.admin.resources.procurement.crawler.source-incidents.index',
        'filament.admin.resources.procurement.crawler.source-circuits.edit',
        'filament.admin.resources.procurement.crawler.source-circuits.index',
        'filament.admin.resources.procurement.crawler.runs.index',
        'filament.admin.resources.procurement.crawler.runs.view',
        'filament.admin.resources.procurement.ai.llm-routes.index',
        'filament.admin.resources.procurement.ai.llm-routes.create',
        'filament.admin.resources.procurement.ai.llm-routes.edit',
    ];
    expect(array_column($historical, 'name'))->toContain(...$retired);
    // Explicit /delta; the frozen historical matrix remains byte-identical.
    $current = array_values(array_filter($historical, static fn (array $route): bool => ! in_array($route['name'], $retired, true)));
    $matrixRoutes = [...$current, ...declaredAdminRouteExtensions()];
    foreach ($matrixRoutes as &$route) {
        if (preg_match('~^admin/procurement/ai/(providers|llm-models|llm-accounts|execution-targets|llm-routing-policies|prompts)(/|$)~', $route['uri'])) {
            $route['uri'] = str_replace('admin/procurement/ai/', 'admin/ai/', $route['uri']);
            $route['name'] = str_replace('resources.procurement.ai.', 'resources.ai.', $route['name']);
            $route['action'] = str_replace('App\\Filament\\Resources\\Procurement\\Ai\\', 'ControLlm\\Filament\\Resources\\', $route['action']);
        }
        if ($route['action'] === 'App\\Filament\\Pages\\PromptCompositionPage') {
            $route['action'] = PromptCompositionPage::class;
        }
    }
    unset($route);
    usort($matrixRoutes, static fn (array $a, array $b): int => [$a['uri'], $a['name']] <=> [$b['uri'], $b['name']]);
    usort($runtimeRoutes, static fn (array $a, array $b): int => [$a['uri'], $a['name']] <=> [$b['uri'], $b['name']]);

    expect($runtimeRoutes)
        ->toHaveCount(91)
        ->toEqual($matrixRoutes)
        ->and(array_column($runtimeRoutes, 'name'))
        ->toHaveCount(count(array_unique(array_column($runtimeRoutes, 'name'))));
});
