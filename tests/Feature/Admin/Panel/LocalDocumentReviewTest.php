<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\ControlScopePermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Fixture\FixtureManifestReader;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

use function Pest\Laravel\actingAs;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    config(['filesystems.default' => 'local', 'intel.ir.enabled' => true, 'intel.ir.storage' => 'inline_zstd']);
    Http::preventStrayRequests();
    DB::connection()->setTransactionManager(app('db.transactions'));
    $actor = User::factory()->create();
    foreach ([DocumentPermission::ViewAny, DocumentPermission::View, AnalysisPermission::Create, AnalysisPermission::View, EstimatePermission::View] as $permission) {
        $actor->grantPermission($permission);
    }
    actingAs($actor);
});

test('разовая проверка переименованного документа корпуса удаляет временные файлы и не создаёт закупку', function (): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $entry = collect($entries)->firstWhere('code', 'EST-XLSX-KS2-003');
    $source = CorpusSource::open(config('ai.fixtures.source_dir'), $entry['source_path'], $entry['size_bytes'], $entry['sha256']);
    $audit = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$audit): void {
        if (str_starts_with($event->message, 'document.local_review.')) {
            $audit[$event->message] = $event->context;
        }
    });
    $before = [Document::count(), DocumentVersion::count(), Fixture::count()];
    Livewire::test(ListDocuments::class)
        ->callAction('reviewUpload', ['source' => UploadedFile::fake()->createWithContent('sensitive.pdf', file_get_contents($source->path))])
        ->assertHasNoActionErrors();
    expect($audit)->toHaveKey('document.local_review.finished')
        ->and($audit['document.local_review.finished']['actor_id'])->toBe(auth()->id())
        ->and($audit['document.local_review.finished']['source'])->toBe('upload')
        ->and(json_encode($audit))->not->toContain('sensitive')
        ->and([Document::count(), DocumentVersion::count(), Fixture::count()])->toBe($before)
        ->and(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([])
        ->and(DB::table('llm_provider_calls')->count())->toBe(0);
    Http::assertNothingSent();
});

test('чтение доступно только по квитанции текущей версии из каталога', function (): void {
    $version = DocumentVersion::factory()->create();
    $view = Livewire::test(ViewDocument::class, ['record' => $version->document_id]);
    $view->assertActionHidden('resumeRegion');
    $view->callAction('reviewStored')->assertNotified('Не удалось проверить документ');
    $text = "[page:1]\n1 | Покрытие | м2 | 12,00";
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    expect(app(DocumentIrProof::class)->publish($version->id, $version->content_hash, hash('sha256', $text), $ir))->toBeTrue();
    $view->callAction('reviewStored')->assertNotified('Нужна ручная проверка');
    Http::assertNothingSent();
});

test('проверка закрыта без права запуска или чтения', function (): void {
    $version = DocumentVersion::factory()->create();
    $actor = auth()->user();
    $actor->revokePermission(AnalysisPermission::Create);
    Livewire::test(ListDocuments::class)->assertActionHidden('reviewUpload');
    Livewire::test(ViewDocument::class, ['record' => $version->document_id])->assertActionHidden('reviewStored');
    $actor->grantPermission(AnalysisPermission::Create);
    $actor->revokePermission(AnalysisPermission::View);
    Livewire::test(ListDocuments::class)->assertActionHidden('reviewUpload');
    Livewire::test(ViewDocument::class, ['record' => $version->document_id])->assertActionHidden('reviewStored');
    Http::assertNothingSent();
});

test('действие после отзыва прав не читает слепок', function (): void {
    $version = DocumentVersion::factory()->create();
    $view = Livewire::test(ViewDocument::class, ['record' => $version->document_id])->mountAction('reviewStored');
    auth()->user()->revokePermission(AnalysisPermission::Create);
    $view->callMountedAction()->assertForbidden();
    Http::assertNothingSent();
});

test('разовую загрузку нельзя выполнить после отзыва прав или через внешний диск', function (): void {
    config(['livewire.temporary_file_upload.disk' => 's3']);
    Livewire::test(ListDocuments::class)->assertActionHidden('reviewUpload');
    config(['livewire.temporary_file_upload.disk' => 'local']);
    $list = Livewire::test(ListDocuments::class)->mountAction('reviewUpload');
    auth()->user()->revokePermission(EstimatePermission::View);
    $list->callMountedAction()->assertForbidden();
    Http::assertNothingSent();
});

test('текстовая таблица независимо от имени попадает на проверку без вызова модели', function (): void {
    Livewire::test(ListDocuments::class)
        ->callAction('reviewUpload', ['source' => UploadedFile::fake()->createWithContent('таблица.xlsx', "Работа;Количество;Цена\nМонтаж;17,50;100\n")])
        ->assertNotified('Нужна ручная проверка');
    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([]);
    Http::assertNothingSent();
});

test('отказ парсера не оставляет разовую загрузку на диске', function (): void {
    Livewire::test(ListDocuments::class)
        ->callAction('reviewUpload', ['source' => UploadedFile::fake()->createWithContent('bad.xlsx', "\x00\x01invalid\xFF")])
        ->assertNotified('Не удалось проверить документ');
    expect(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([]);
    Http::assertNothingSent();
});

test('вместо разовой загрузки нельзя подставить путь с локального диска', function (): void {
    Storage::disk('local')->put('private-test.bin', 'unrelated');
    Livewire::test(ListDocuments::class)
        ->callAction('reviewUpload', ['source' => 'private-test.bin'])
        ->assertHasActionErrors(['source']);
    expect(Storage::disk('local')->get('private-test.bin'))->toBe('unrelated');
    Http::assertNothingSent();
});

test('разовая загрузка RTF через LibreOffice извлекает строку и оставляет её на проверку', function (): void {
    $audit = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$audit): void {
        if ($event->message === 'document.local_review.finished') {
            $audit = $event->context;
        }
    });
    $encoded = iconv('UTF-8', 'Windows-1251', '1 Монтаж шт 17');
    $rtf = '{\rtf1\ansi\ansicpg1251 '.preg_replace_callback('/[\x80-\xFF]/', static fn ($m) => "\\'".bin2hex($m[0]), $encoded).'}';
    Livewire::test(ListDocuments::class)
        ->callAction('reviewUpload', ['source' => UploadedFile::fake()->createWithContent('текст.rtf', $rtf)])
        ->assertNotified('Нужна ручная проверка');
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\n1 Монтаж шт 17", 'rtf');
    $expected = (new LocalDocumentReview)->review($ir);
    expect($expected['positions'])->toBe(1)
        ->and($audit['digest'])->toBe($expected['digest'])
        ->and(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([]);
    Http::assertNothingSent();
});

test('разовая загрузка DOCX использует преобразование таблицы без создания версии', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'docx-');
    try {
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        $zip->addFromString('[Content_Types].xml', <<<'XML'
        <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
            <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
            <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
        </Types>
        XML);
        $zip->addFromString('_rels/.rels', <<<'XML'
        <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
          <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
        </Relationships>
        XML);
        $zip->addFromString('word/document.xml', <<<'XML'
        <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>
          <w:tbl><w:tblGrid><w:gridCol w:w="8000"/></w:tblGrid>
          <w:tr><w:tc><w:p><w:r><w:t>1 Монтаж шт 17</w:t></w:r></w:p></w:tc></w:tr></w:tbl>
        </w:body></w:document>
        XML);
        $zip->close();
        $before = DocumentVersion::count();
        Livewire::test(ListDocuments::class)
            ->callAction('reviewUpload', ['source' => UploadedFile::fake()->createWithContent('таблица.dat', file_get_contents($path))])
            ->assertNotified('Нужна ручная проверка');
        expect(DocumentVersion::count())->toBe($before)
            ->and(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'))->toBe([]);
        Http::assertNothingSent();
    } finally {
        unlink($path);
    }
});

test('общий расход и карантин видит только оператор с доступом к областям управления', function (): void {
    $actor = auth()->user();
    Livewire::test(ListDocuments::class)->assertActionHidden('storageReport');
    $actor->grantPermission(ControlScopePermission::ViewAny);
    Livewire::test(ListDocuments::class)->callAction('storageReport')->assertNotified('Хранилище документов');
    $actor->revokePermission(ControlScopePermission::ViewAny);
    Livewire::test(ListDocuments::class)->assertActionHidden('storageReport');
    Http::assertNothingSent();
});

test('закрытая копия доступна в панели только для проверки и не попадает в аудит', function (): void {
    config(['intel.ir.private_preparations' => true]);
    $version = DocumentVersion::factory()->create();
    $text = "[page:1]\nПроверка private@example.org\n";
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    expect(app(DocumentIrProof::class)->publish($version->id, $version->content_hash, hash('sha256', $text), $ir, $text))->toBeFalse();
    $audit = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$audit): void {
        if (str_starts_with($event->message, 'document.local_review.')) {
            $audit[$event->message] = $event->context;
        }
    });
    $view = Livewire::test(ViewDocument::class, ['record' => $version->document_id]);
    $view->callAction('reviewStored')->assertNotified('Частичная проверка закрытой копии')
        ->assertDontSee('private@example.org');
    expect($audit['document.local_review.finished']['status'])->toBe('private_review')
        ->and($audit['document.local_review.finished']['digest'])->toBeNull()
        ->and(json_encode($audit))->not->toContain('private@example.org');
    config(['intel.ir.private_preparations' => false]);
    $view->callAction('reviewStored')->assertNotified('Не удалось проверить документ');
    Http::assertNothingSent();
});
