<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Schemas\ProcurementInfolist;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Procurement;
use App\Models\User;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Component as LivewireComponent;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * @param  list<string>  $tags
 * @return array<string, mixed>
 */
function packageViewScreeningResult(
    string $summary,
    AiDocumentType $documentType = AiDocumentType::TechSpec,
    ScreeningDisposition $disposition = ScreeningDisposition::Retain,
    ScreeningDecisionReason $reason = ScreeningDecisionReason::KnownTypeNoAnalyzer,
    array $tags = ['тз'],
): array {
    return [
        'schema_version' => 2,
        'screening' => [
            'confidence' => 0.91,
            'summary' => $summary,
            'estimate_cardinality' => EstimateCardinality::None->value,
            'tags' => $tags,
            'classification_note' => $documentType === AiDocumentType::Unknown ? 'Не определён' : null,
            'page_count_estimate' => 3,
        ],
        'decision' => [
            'disposition' => $disposition->value,
            'reason' => $reason->value,
            'extraction_dispatched' => false,
        ],
    ];
}

function attachVerifiedVersionForView(Document $document): DocumentVersion
{
    $version = DocumentVersion::factory()->for($document)->create();
    DB::table('prc_document_blobs')->where('id', $version->blob_id)->update([
        'verified_at' => now(),
        'evicted_at' => null,
        'deletion_marked_at' => null,
    ]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    return $version;
}

test('блок Что разобрано показывает раскладку Zero Silent Loss, предупреждение на сбой, пометку предварительно по скринингу и курсор по 20 строк', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();

    // 1. Предварительный скрининг ТЗ (analyzed)
    $docTz = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Документ-ТЗ-01',
        'status' => DocumentStatus::Prepared,
    ]);
    $verTz = attachVerifiedVersionForView($docTz);
    $screening = Analysis::factory()->create([
        'document_version_id' => $verTz->id,
        'step' => AnalysisStep::Screening->value,
        'status' => AnalysisStatus::Succeeded->value,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageViewScreeningResult('Поставка кабеля ВВГ'),
    ]);

    // 2. Сбой инструмента (tool_failure -> предупреждение)
    Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Документ-Сбой-02',
        'status' => DocumentStatus::Unprocessable,
        'failed_permanently' => true,
        'unprocessable_reason' => UnprocessableReason::ConversionFailed,
        'last_error' => 'libreoffice_crash',
    ]);

    // 3..22: ещё 20 документов, чтобы всего было 22 и появилась вторая страница (курсор)
    for ($i = 3; $i <= 22; $i++) {
        Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => sprintf('Документ-Очередь-%02d', $i),
            'status' => DocumentStatus::Discovered,
        ]);
    }

    $component = Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertSee('Что разобрано')
        ->assertSee('Всего: 22')
        ->assertSee('Разобрано: 1')
        ->assertSee('Сбой инструмента: 1')
        ->assertSee('Внимание: обнаружен сбой инструмента (1 док.)')
        ->assertSee('предварительно по скринингу')
        ->assertSee('Поставка кабеля ВВГ')
        ->assertSee('1–20 из 22')
        ->assertSee('Документ-ТЗ-01')
        ->assertSee('Открыть анализ #'.$screening->id)
        ->assertDontSee('Документ-Очередь-21')
        ->assertDontSee('Документ-Очередь-22');

    // Переход на следующую страницу курсором
    $component->call('nextPackagePage')
        ->assertSuccessful()
        ->assertSee('21–22 из 22')
        ->assertSee('Документ-Очередь-21')
        ->assertSee('Документ-Очередь-22')
        ->assertDontSee('Документ-ТЗ-01');

    // Возврат назад
    $component->call('previousPackagePage')
        ->assertSuccessful()
        ->assertSee('1–20 из 22')
        ->assertSee('Документ-ТЗ-01');
});

test('прямой Livewire-вызов пагинации пользователем без прав на документы возвращает 403', function (): void {
    $user = User::factory()->create();
    $user->grantPermission(ProcurementPermission::ViewAny);
    $user->grantPermission(ProcurementPermission::View);
    actingAs($user);

    $procurement = Procurement::factory()->create();

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertDontSee('Что разобрано')
        ->call('nextPackagePage')
        ->assertForbidden();

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->call('previousPackagePage')
        ->assertForbidden();
});

test('HTML и XSS в названии документа и сводке скрининга строго экранируются, битый JSON не утекает', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();

    $xssDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => '<script>alert("title-xss")</script>',
        'status' => DocumentStatus::Prepared,
    ]);
    $xssVer = attachVerifiedVersionForView($xssDoc);
    Analysis::factory()->create([
        'document_version_id' => $xssVer->id,
        'step' => AnalysisStep::Screening->value,
        'status' => AnalysisStatus::Succeeded->value,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageViewScreeningResult('<img src=x onerror=alert(1)>'),
    ]);

    $brokenDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Документ с битым JSON',
        'status' => DocumentStatus::Prepared,
    ]);
    $brokenVer = attachVerifiedVersionForView($brokenDoc);
    Analysis::factory()->create([
        'document_version_id' => $brokenVer->id,
        'step' => AnalysisStep::Screening->value,
        'status' => AnalysisStatus::Succeeded->value,
        'document_type' => AiDocumentType::Unknown->value,
        'result' => [
            'schema_version' => 2,
            'screening' => ['corrupted_secret_key' => 'RAW_JSON_LEAK_TOKEN'],
            'decision' => ['broken' => true],
        ],
    ]);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertDontSee('<script>alert("title-xss")</script>', escape: false)
        ->assertSee('&lt;script&gt;alert(&quot;title-xss&quot;)&lt;/script&gt;', escape: false)
        ->assertDontSee('<img src=x onerror=alert(1)>', escape: false)
        ->assertSee('Результат сохранён в неподдерживаемом или повреждённом формате.')
        ->assertDontSee('RAW_JSON_LEAK_TOKEN')
        ->assertDontSee('corrupted_secret_key');
});

test('пользователь без права на анализы не видит текст скрининга, счётчик ТЗ и ссылку на анализ', function (): void {
    $user = User::factory()->create();
    $user->grantPermission(ProcurementPermission::ViewAny);
    $user->grantPermission(ProcurementPermission::View);
    $user->grantPermission(DocumentPermission::ViewAny);
    $user->grantPermission(DocumentPermission::View);
    actingAs($user);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Публичный-файл.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = attachVerifiedVersionForView($doc);
    $analysis = Analysis::factory()->create([
        'document_version_id' => $ver->id,
        'step' => AnalysisStep::Screening->value,
        'status' => AnalysisStatus::Succeeded->value,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => packageViewScreeningResult('СЕКРЕТНАЯ_СВОДКА_АНАЛИЗА'),
    ]);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertSee('Что разобрано')
        ->assertSee('Публичный-файл.pdf')
        ->assertDontSee('СЕКРЕТНАЯ_СВОДКА_АНАЛИЗА')
        ->assertDontSee('Со скринингом:')
        ->assertDontSee('Открыть анализ #'.$analysis->id);
});

test('пустая закупка и несохранённая модель Procurement рендерятся без ошибок', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertSee('Что разобрано')
        ->assertSee('Всего: 0')
        ->assertSee('Документы не найдены');

    $livewire = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;

        /** @var array<string, mixed> */
        public array $data = [];
    };

    $schema = ProcurementInfolist::configure(
        Schema::make($livewire)->statePath('data')->record(new Procurement)
    );

    expect($schema->getComponents(withActions: false))->not->toBeEmpty();
});

test('смена головы закупки между рендером и кликом курсора обновляет снимок и сбрасывает на первую страницу', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create(['head_generation' => 1]);

    for ($i = 1; $i <= 22; $i++) {
        Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => sprintf('Пакетный-файл-%02d', $i),
            'status' => DocumentStatus::Discovered,
        ]);
    }

    $component = Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertSee('1–20 из 22');

    // Имитируем смену head_generation закупки до клика курсора
    DB::table('prc_procurements')->where('id', $procurement->id)->update(['head_generation' => 2]);

    $component->call('nextPackagePage')
        ->assertSuccessful()
        ->assertSet('packageHeadChanged', true)
        ->assertSet('packageOffset', 0)
        ->assertSee('Состав пакета изменился — показан обновлённый срез с первой страницы.')
        ->assertSee('1–20 из 22');
});

test('переоткрытие ViewProcurement в новом Livewire видит свежие строки БД', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertSee('Всего: 0');

    Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Свежий-документ-после-обновления.pdf',
        'status' => DocumentStatus::Discovered,
    ]);

    Livewire::test(ViewProcurement::class, ['record' => $procurement->id])
        ->assertSuccessful()
        ->assertSee('Всего: 1')
        ->assertSee('Свежий-документ-после-обновления.pdf');
});
