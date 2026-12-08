<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EstimatePipelineControlPage;
use App\Filament\Pages\PipelineSettingsPage;
use App\Filament\Pages\PromptCompositionPage;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\DatasetExamples\DatasetExampleResource;
use App\Filament\Resources\Procurement\Ai\ExecutionTargets\ExecutionTargetResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use App\Filament\Resources\Procurement\Ai\LlmModels\LlmModelResource;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\LlmRoutingPolicyResource;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\ParsingDictionaryResource;
use App\Filament\Resources\Procurement\Ai\Prompts\PromptResource;
use App\Filament\Resources\Procurement\Ai\PromptSuggestions\PromptSuggestionResource;
use App\Filament\Resources\Procurement\Ai\Providers\ProviderResource;
use App\Filament\Resources\Procurement\Crawler\Crawlers\CrawlerResource;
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
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Proxyma\Filament\Resources\Pages\Endpoints;
use Proxyma\Filament\Resources\Pages\RouteProfiles;
use Proxyma\Filament\Resources\Pages\Routes;

test('назначает всем обнаруженным ресурсам осмысленные русские navigation labels', function () {
    $panel = Filament::getPanel('admin');
    $resources = collect($panel->getResources())
        ->filter(static fn (string $resource): bool => str_starts_with($resource, 'App\\Filament\\Resources\\'))
        ->values();

    $expected = [
        ProcurementResource::class => ['Закупки', 'Реестр закупок', 10],
        DocumentResource::class => ['Закупки', 'Документы закупок', 15],
        EstimateResource::class => ['Закупки', 'Сметы', 20],
        AnalysisResource::class => ['Закупки', 'Анализ документов', 30],
        PlatformResource::class => ['Площадки', 'Площадки', 10],
        RegistryResource::class => ['Площадки', 'Реестры закупок', 20],
        StatusMappingResource::class => ['Площадки', 'Статусы площадок', 30],
        PlatformCheckResource::class => ['Площадки', 'Проверки площадок', 40],
        ParsingRuleSetResource::class => ['Площадки', 'Правила чтения', 50],
        CrawlerResource::class => ['Сбор и обработка', 'Настройки сбора', 10],
        FixtureResource::class => ['Настройка ИИ', 'Эталонные документы', 55],
        DatasetExampleResource::class => ['Настройка ИИ', 'Эталонные ответы', 58],
        ExecutionTargetResource::class => ['Настройка ИИ', 'Доступные агенты', 60],
        ProviderResource::class => ['Настройка ИИ', 'Провайдеры ИИ', 10],
        LlmModelResource::class => ['Настройка ИИ', 'Каталог моделей ИИ', 15],
        LlmAccountResource::class => ['Настройка ИИ', 'Аккаунты и квоты ИИ', 20],
        LlmRoutingPolicyResource::class => ['Настройка ИИ', 'Политики маршрутизации', 25],
        PromptResource::class => ['Настройка ИИ', 'Инструкции', 30],
        ParsingDictionaryResource::class => ['Настройка ИИ', 'Словари парсинга', 45],
        PromptSuggestionResource::class => ['Настройка ИИ', 'Правки инструкций', 50],
        OperationLogResource::class => ['Сбор и обработка', 'Журнал обработки', 60],
        ControlScopeResource::class => ['Сбор и обработка', 'Паузы обработки', 50],
        IncidentResource::class => ['Сбор и обработка', 'Сбои', 40],
        ProcessRunResource::class => ['Сбор и обработка', 'Запуски', 20],
        WorkItemResource::class => ['Сбор и обработка', 'Очередь задач', 30],
    ];

    expect($resources->all())->toHaveCount(count($expected));

    foreach ($resources as $resource) {
        expect($expected)->toHaveKey($resource)
            ->and($resource::getNavigationGroup())->toBe($expected[$resource][0])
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
        'Настройка ИИ',
        'Прокси',
        'Прокси · Диагностика',
        'Система',
    ])->and(Dashboard::getNavigationLabel())->toBe('Обзор')
        ->and(Dashboard::getNavigationSort())->toBe(-100)
        ->and(Filament::getPanel('admin')->getPages())->toContain(RouteProfiles::class, Endpoints::class, Routes::class)
        ->and(Filament::getPanel('admin')->getPlugin('azguard')->hasEditor('roles'))->toBeFalse()
        ->and(PromptCompositionPage::getNavigationGroup())->toBe('Настройка ИИ')
        ->and(PromptCompositionPage::getNavigationLabel())->toBe('Сборка инструкции')
        ->and(PromptCompositionPage::getNavigationSort())->toBe(40)
        ->and(PipelineSettingsPage::getNavigationGroup())->toBe('Система')
        ->and(PipelineSettingsPage::getNavigationLabel())->toBe('Настройки пайплайна')
        ->and(PipelineSettingsPage::getNavigationSort())->toBe(10)
        ->and(EstimatePipelineControlPage::getNavigationGroup())->toBe('Сбор и обработка')
        ->and(EstimatePipelineControlPage::getNavigationLabel())->toBe('Управление парсингом смет')
        ->and(EstimatePipelineControlPage::getNavigationSort())->toBe(15);
});
