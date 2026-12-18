<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Guards\Admin\Permissions\Llm\LlmAccountPermission;
use App\Guards\Admin\Permissions\Llm\PromptPermission;
use App\Guards\Admin\Permissions\System\ProxyPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use AzGuard\Filament\AzGuardPlugin;
use BrowseHub\Filament\Resources\Workstations\WorkstationResource;
use BrowseHub\Filament\Support\BrowseHubAccess;
use BrowseHub\Filament\Widgets\WorkstationsOverviewWidget;
use BrowseHub\Infrastructure\Eloquent\ProfileBinding;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Filament\Resources\Providers\ProviderResource;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use Database\Factories\Llm\PromptFactory;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
});

test('строгая панель открывает ресурсы пакетов только с правами соответствующего раздела', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $resources = [
        WorkstationResource::class,
        ProviderResource::class,
        LlmModelResource::class,
        LlmAccountResource::class,
        LlmRoutingPolicyResource::class,
        ExecutionTargetResource::class,
        PromptResource::class,
    ];

    expect(AzGuardPlugin::get('admin')->isEnforced())->toBeTrue();
    $this->actingAs($analyst);
    foreach ($resources as $resource) {
        expect($resource::canViewAny())->toBeFalse();
    }
    $this->get(WorkstationResource::getUrl())->assertForbidden();
    $this->get(ProviderResource::getUrl())->assertForbidden();
    expect((new Dashboard)->getWidgets())->not->toContain(WorkstationsOverviewWidget::class)
        ->and(LlmSpendChartWidget::canView())->toBeTrue();
    Livewire::test(WorkstationsOverviewWidget::class)->assertForbidden();

    $this->actingAs($operator);
    foreach ($resources as $resource) {
        expect($resource::canViewAny())->toBeTrue()
            ->and($resource::canDeleteAny())->toBeFalse();
    }
    expect((new Dashboard)->getWidgets())->toContain(WorkstationsOverviewWidget::class);
    $this->get(WorkstationResource::getUrl())->assertOk();
    $this->get(ProviderResource::getUrl())->assertOk();
});

test('доступ к списку станций отделён от карточки, связей и управляющих действий', function (): void {
    $reader = User::factory()->create();
    $reader->grantPermission(ProxyPermission::ViewAny);
    $this->actingAs($reader);
    $station = new Workstation(['id' => (string) Str::uuid()]);

    expect(WorkstationResource::canViewAny())->toBeTrue()
        ->and(WorkstationResource::canView($station))->toBeFalse()
        ->and($reader->can('viewAny', ProfileBinding::class))->toBeFalse()
        ->and(BrowseHubAccess::canPerform('create'))->toBeFalse()
        ->and(BrowseHubAccess::canPerform('update', $station))->toBeFalse();

    $reader->grantPermission(ProxyPermission::View);
    expect(WorkstationResource::canView($station))->toBeTrue()
        ->and($reader->can('viewAny', ProfileBinding::class))->toBeTrue()
        ->and(BrowseHubAccess::canPerform('update', $station))->toBeFalse();
});

test('право на каталог не открывает сборку промта и виджет затрат', function (): void {
    $reader = User::factory()->create();
    $reader->grantPermission(PromptPermission::ViewAny);
    $reader->grantPermission(LlmAccountPermission::ViewAny);
    $this->actingAs($reader);

    expect(PromptResource::canViewAny())->toBeTrue()
        ->and(LlmAccountResource::canViewAny())->toBeTrue()
        ->and(PromptCompositionPage::canAccess())->toBeFalse()
        ->and(LlmSpendChartWidget::canView())->toBeFalse();
    Livewire::test(LlmSpendChartWidget::class)->assertForbidden();
});

test('ресурс ControLlm применяет политику конкретного промта при правке и удалении', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $this->actingAs($operator);
    $canonical = PromptFactory::new()->create(['is_protected' => true]);
    $local = PromptFactory::new()->create(['is_protected' => false]);

    expect(PromptResource::canEdit($canonical))->toBeFalse()
        ->and(PromptResource::canDelete($canonical))->toBeFalse()
        ->and(PromptResource::canEdit($local))->toBeTrue()
        ->and(PromptResource::canDelete($local))->toBeTrue();
});
