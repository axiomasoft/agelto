<?php

declare(strict_types=1);

use BrowseHub\Filament\Resources\Workstations\WorkstationResource;
use BrowseHub\Filament\Widgets\WorkstationsOverviewWidget;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Filament\Resources\Providers\ProviderResource;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use Filament\Resources\Pages\CreateRecord;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Proxyma\Filament\Pages\Budgets\BudgetsPage;
use Proxyma\Filament\Pages\Health\HealthPage;
use Proxyma\Filament\Pages\Operations\AttemptsPage;
use Proxyma\Filament\Pages\Operations\AuditPage;
use Proxyma\Filament\Pages\Policy\BindingsPage;
use Proxyma\Filament\Pages\Policy\PolicyInspector;
use Proxyma\Filament\Resources\Pages\Endpoints;
use Proxyma\Filament\Resources\Pages\RouteProfiles;
use Proxyma\Filament\Resources\Pages\Routes;

return [

    'guard_panel' => 'admin',

    'manages' => null,

    'enforce' => true,

    'definitions' => 'enums',

    'authority' => 'grants',

    'abilities' => [
        'view_any',
        'view',
        'create',
        'update',
        'delete',
        'delete_any',
        'force_delete',
        'force_delete_any',
        'restore',
        'restore_any',
        'replicate',
        'reorder',
    ],

    'exclude' => [
        'resources' => [
            // Ресурсы пакетов передают решения AzGuard через Authorizer приложения.
            WorkstationResource::class,
            ProviderResource::class,
            LlmModelResource::class,
            LlmAccountResource::class,
            LlmRoutingPolicyResource::class,
            ExecutionTargetResource::class,
            PromptResource::class,
        ],
        'pages' => [
            CreateRecord::class,
            PromptCompositionPage::class,
            // Proxyma проверяет чтение и мутации через собственный UiAuthorizer.
            Endpoints::class,
            Routes::class,
            RouteProfiles::class,
            BindingsPage::class,
            PolicyInspector::class,
            BudgetsPage::class,
            HealthPage::class,
            AttemptsPage::class,
            AuditPage::class,
        ],
        'widgets' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
            // На mount и hydrate права обоих виджетов проверяет AdminPanelProvider.
            WorkstationsOverviewWidget::class,
            LlmSpendChartWidget::class,
        ],
    ],

];
