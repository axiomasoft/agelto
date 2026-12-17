<?php

declare(strict_types=1);

use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Procurements\Pages\ListProcurements;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Services\Procurement\Proxyma\Panel\AgeltoBindingTargetResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Assert;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Infrastructure\Database\PackageSchema;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $user = User::factory()->create();
    $user->assignRole(AnalystRole::class);
    actingAs($user);
});

test('статус закупки возвращает корректный цвет для каждого кейса', function (): void {
    expect(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Bidding))->toBe('info')
        ->and(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Evaluation))->toBe('warning')
        ->and(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Awarded))->toBe('primary')
        ->and(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Completed))->toBe('success')
        ->and(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Cancelled))->toBe('danger')
        ->and(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Unsuccessful))->toBe('danger')
        ->and(AdminPresentation::color(ProcurementStatus::class, ProcurementStatus::Unknown))->toBe('gray');
});

test('реестр закупок показывает колонку Обработка и фильтруется по состоянию карточки, документам и сметам', function (): void {
    $fetched = Procurement::factory()->create(['title' => 'Закупка с карточкой и сметой']);
    $notFetched = Procurement::factory()->create(['title' => 'Закупка без карточки']);

    DB::table('prc_detail_snapshots')->insert([
        'id' => (string) Str::uuid(),
        'procurement_id' => $fetched->id,
        'input_revision' => 1,
        'part_key' => 'eis:published',
        'completeness' => 'complete',
        'result_ref' => '{}',
        'result_ref_schema_version' => 1,
        'created_at' => now(),
    ]);

    $document = Document::factory()->create([
        'procurement_id' => $fetched->id,
        'platform_id' => $fetched->platform_id,
        'title' => 'Смета.xlsx',
    ]);
    $version = DocumentVersion::factory()->for($document)->create();
    Estimate::factory()->create([
        'document_version_id' => $version->id,
        'procurement_id' => $fetched->id,
    ]);

    Livewire::test(ListProcurements::class)
        ->assertTableColumnStateSet('processing', ['Карточка получена', 'Документы: 1', 'Сметы: 1'], record: $fetched)
        ->assertTableColumnStateSet('processing', ['Карточка не получена'], record: $notFetched)
        ->filterTable('detail_state', 'not_fetched')
        ->assertCanSeeTableRecords([$notFetched])
        ->assertCanNotSeeTableRecords([$fetched])
        ->filterTable('detail_state', 'fetched')
        ->assertCanSeeTableRecords([$fetched])
        ->assertCanNotSeeTableRecords([$notFetched])
        ->removeTableFilter('detail_state')
        ->filterTable('has_documents', true)
        ->assertCanSeeTableRecords([$fetched])
        ->assertCanNotSeeTableRecords([$notFetched])
        ->filterTable('has_estimates', true)
        ->assertCanSeeTableRecords([$fetched])
        ->assertCanNotSeeTableRecords([$notFetched]);
});

test('карточка закупки сокращает длинный breadcrumb и строит внешнюю ссылку на ЕИС при пустом detail_url', function (): void {
    $platform = Platform::factory()->create([
        'code' => 'eis',
        'name' => 'Единая информационная система (ЕИС)',
        'base_url' => 'https://zakupki.gov.ru',
        'is_public' => true,
    ]);
    $registry = Registry::factory()->for($platform)->create([
        'code' => 'fz44',
        'settings' => [
            'card_url_templates' => [
                'ea20' => [
                    'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={regNumber}',
                ],
            ],
        ],
    ]);

    $longTitle = str_repeat('Капитальный ремонт здания школы № 12 в муниципальном округе ', 4);
    $procurement = Procurement::factory()->for($registry)->create([
        'platform_id' => $platform->id,
        'source_identity_value' => '0139600004425000019',
        'procedure_type' => 'electronic_auction',
        'detail_url' => null,
        'title' => $longTitle,
    ]);

    $expectedUrl = 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0139600004425000019';
    expect(ProcurementResource::externalCardUrl($procurement))->toBe($expectedUrl);

    $component = Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertActionVisible('openOnPlatform')
        ->assertSeeHtml('href="'.$expectedUrl.'"');

    $page = $component->instance();
    Assert::assertInstanceOf(ViewProcurement::class, $page);
    expect(mb_strlen($page->getBreadcrumb()))->toBeLessThanOrEqual(63);
});

test('таблица документов отображает расширение и фильтрует по нему', function (): void {
    $procurement = Procurement::factory()->create();
    $xlsxDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Локальная смета.xlsx',
    ]);
    $datedDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Извещение от 01.01.2026',
    ]);

    expect($xlsxDoc->extension)->toBe('xlsx')
        ->and($datedDoc->extension)->toBeNull();

    Livewire::test(ListDocuments::class)
        ->assertSee('XLSX')
        ->filterTable('extension', ['xlsx'])
        ->assertCanSeeTableRecords([$xlsxDoc])
        ->assertCanNotSeeTableRecords([$datedDoc]);
});

test('селектор целей Proxyma показывает название площадки и домен вместо сырого source uuid', function (): void {
    Platform::factory()->create([
        'code' => 'eis',
        'name' => 'Единая информационная система в сфере закупок (ЕИС)',
        'base_url' => 'https://zakupki.gov.ru',
        'is_public' => true,
    ]);

    $tenant = app(TenantContextResolver::class)->resolve()->tenant->value;
    $targetsTable = PackageSchema::table('targets');
    if (! Schema::hasTable($targetsTable)) {
        Schema::create($targetsTable, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('tenant_key');
            $table->text('target_key');
            $table->text('canonical_origin');
            $table->text('destination_policy_key');
            $table->bigInteger('revision')->default(1);
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();
        });
    }

    $id = '684bc2e5-52b4-47fd-8afa-6d59e7f9757b';
    DB::table($targetsTable)->insert([
        'id' => $id,
        'tenant_key' => $tenant,
        'target_key' => 'source:'.$id,
        'canonical_origin' => 'https://zakupki.gov.ru:443',
        'destination_policy_key' => 'default',
        'revision' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $resolver = app(AgeltoBindingTargetResolver::class);
    $label = $resolver->label($id);
    $options = $resolver->options('ЕИС');

    expect($label)->toBe('ЕИС · zakupki.gov.ru (#684bc2e5)')
        ->and($label)->not->toContain('source:')
        ->and($options)->toHaveKey($id, 'ЕИС · zakupki.gov.ru (#684bc2e5)');
});
