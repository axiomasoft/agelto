<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EstimatePipelineControlPage;
use App\Filament\Pages\PipelineSettingsPage;
use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\DatasetExamples\DatasetExampleResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\ParsingDictionaryResource;
use App\Filament\Resources\Procurement\Ai\PromptSuggestions\PromptSuggestionResource;
use App\Filament\Resources\Procurement\Crawler\Crawlers\CrawlerResource;
use App\Filament\Resources\Procurement\Discovery\DocumentDiscoveryResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Health\PlatformChecks\PlatformCheckResource;
use App\Filament\Resources\Procurement\OperationLogs\OperationLogResource;
use App\Filament\Resources\Procurement\Platform\ParsingRuleSets\ParsingRuleSetResource;
use App\Filament\Resources\Procurement\Platform\Platforms\PlatformResource;
use App\Filament\Resources\Procurement\Platform\Registries\RegistryResource;
use App\Filament\Resources\Procurement\Platform\StatusMappings\StatusMappingResource;
use App\Filament\Resources\Procurement\Process\ControlScopes\ControlScopeResource;
use App\Filament\Resources\Procurement\Process\Incidents\IncidentResource;
use App\Filament\Resources\Procurement\Process\Runs\ProcessRunResource;
use App\Filament\Resources\Procurement\Process\Work\WorkItemResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use BrowseHub\Filament\Resources\Workstations\WorkstationResource;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Filament\Resources\Providers\ProviderResource;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Proxyma\Filament\Resources\Pages\Endpoints;
use Proxyma\Filament\Resources\Pages\RouteProfiles;
use Proxyma\Filament\Resources\Pages\Routes;

test('назначает всем обнаруженным ресурсам осмысленные русские navigation labels', function () {
    $panel = Filament::getPanel('admin');
    $resources = collect($panel->getResources())
        ->filter(static fn (string $resource): bool => str_starts_with($resource, 'App\\Filament\\Resources\\')
            || str_starts_with($resource, 'ControLlm\\Filament\\Resources\\')
            || str_starts_with($resource, 'BrowseHub\\Filament\\Resources\\'))
        ->values();

    $expected = [
        ProcurementResource::class => ['Закупки', 'Список закупок', 10],
        DocumentDiscoveryResource::class => ['Закупки', 'Находки Документов', 16],
        DocumentResource::class => ['Закупки', 'Документы закупок', 15],
        EstimateResource::class => ['Закупки', 'Сметы', 20],
        OrganizationResource::class => ['Закупки', 'Организации', 25],
        AnalysisResource::class => ['Закупки', 'Анализ документов', 30],
        PlatformResource::class => ['Площадки', 'Площадки', 10],
        RegistryResource::class => ['Площадки', 'Реестры площадок', 20],
        StatusMappingResource::class => ['Площадки', 'Статусы площадок', 30],
        PlatformCheckResource::class => ['Сбор и обработка', 'Проверки площадок', 55],
        ParsingRuleSetResource::class => ['Площадки', 'Правила чтения', 50],
        CrawlerResource::class => ['Сбор и обработка', 'Настройки сбора', 10],
        FixtureResource::class => ['ИИ · Качество', 'Эталонные документы', 10],
        DatasetExampleResource::class => ['ИИ · Качество', 'Эталонные ответы', 20],
        ExecutionTargetResource::class => ['ИИ · Подключения', 'Модели по аккаунтам', 40],
        ProviderResource::class => ['ИИ · Подключения', 'Провайдеры', 10],
        LlmModelResource::class => ['ИИ · Подключения', 'Модели', 20],
        LlmAccountResource::class => ['ИИ · Подключения', 'Аккаунты и квоты', 30],
        LlmRoutingPolicyResource::class => ['ИИ · Маршрутизация', 'Правила выбора модели', 10],
        PromptResource::class => ['ИИ · Инструкции', 'Инструкции', 10],
        ParsingDictionaryResource::class => ['ИИ · Инструкции', 'Словари парсинга', 30],
        PromptSuggestionResource::class => ['ИИ · Инструкции', 'Правки инструкций', 40],
        OperationLogResource::class => ['Сбор и обработка', 'Журнал обработки', 60],
        ControlScopeResource::class => ['Сбор и обработка', 'Паузы обработки', 50],
        IncidentResource::class => ['Сбор и обработка', 'Сбои', 40],
        ProcessRunResource::class => ['Сбор и обработка', 'Запуски', 20],
        WorkItemResource::class => ['Сбор и обработка', 'Очередь задач', 30],
        WorkstationResource::class => ['Прокси', 'Браузерные узлы', 50],
    ];

    expect($resources->all())->toHaveCount(count($expected));

    foreach ($resources as $resource) {
        expect($expected)->toHaveKey($resource)
            ->and($resource::getNavigationGroup()?->getLabel())->toBe($expected[$resource][0])
            ->and($resource::getNavigationLabel())->toBe($expected[$resource][1])
            ->and($resource::getNavigationSort())->toBe($expected[$resource][2])
            ->and($resource::getModelLabel())->not->toBe('')
            ->and($resource::getPluralModelLabel())->not->toBe('');
    }
});

test('фиксирует точный порядок групп и application pages', function (): void {
    $groups = array_values(array_map(
        static fn (NavigationGroup|string $group): ?string => $group instanceof NavigationGroup
            ? $group->getLabel()
            : $group,
        Filament::getPanel('admin')->getNavigationGroups(),
    ));

    expect($groups)->toBe([
        'Закупки',
        'Площадки',
        'Сбор и обработка',
        'ИИ · Подключения',
        'ИИ · Маршрутизация',
        'ИИ · Инструкции',
        'ИИ · Качество',
        'Прокси',
        'Прокси · Диагностика',
        'Система',
    ])->and(Dashboard::getNavigationLabel())->toBe('Обзор')
        ->and(Dashboard::getNavigationSort())->toBe(-100)
        ->and(Filament::getPanel('admin')->getPages())->toContain(RouteProfiles::class, Endpoints::class, Routes::class)
        ->and(Filament::getPanel('admin')->getPlugin('azguard')->hasEditor('roles'))->toBeFalse()
        ->and(PromptCompositionPage::getNavigationGroup()?->getLabel())->toBe('ИИ · Инструкции')
        ->and(PromptCompositionPage::getNavigationLabel())->toBe('Сборка инструкции')
        ->and(PromptCompositionPage::getNavigationSort())->toBe(20)
        ->and(PipelineSettingsPage::getNavigationGroup()?->getLabel())->toBe('Система')
        ->and(PipelineSettingsPage::getNavigationLabel())->toBe('Настройки пайплайна')
        ->and(PipelineSettingsPage::getNavigationSort())->toBe(10)
        ->and(EstimatePipelineControlPage::getNavigationGroup()?->getLabel())->toBe('Сбор и обработка')
        ->and(EstimatePipelineControlPage::getNavigationLabel())->toBe('Управление парсингом смет')
        ->and(EstimatePipelineControlPage::getNavigationSort())->toBe(5);
});
