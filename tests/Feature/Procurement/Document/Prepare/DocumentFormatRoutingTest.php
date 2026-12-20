<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PreparationResult;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\PrepareSourceRepository;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Services\Procurement\Prepare\Dispatcher\NativeEstimatePrepareStrategy;
use App\Services\Procurement\Prepare\DocumentFormatInspector;
use App\Services\Procurement\Prepare\Strategies\NativeEstimateStrategy;
use App\Services\Procurement\Prepare\Tools\GenericXmlTextExtractor;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Assert;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;

beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

function createRoutingWorkspace(string $bytes, string $filename): array
{
    $fixture = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata($filename, 'application/xml'));
    $source = app(PrepareSourceRepository::class)->get($fixture->input->documentVersionId);
    $lease = FinalizeFixtures::running($fixture->work);
    $reservations = app(PrepareStorageRepository::class)->reserve($lease);
    Assert::assertInstanceOf(PrepareReservations::class, $reservations);
    $ctx = app(ExecutionContextFactory::class)->open($lease);

    $dir = sys_get_temp_dir().'/xml-routing-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    file_put_contents($dir.'/source.xml', $bytes);

    return [$fixture, $source, $reservations, $ctx, $dir];
}

test('не-сметный XML ЕИС (извещение/ООЗ/протокол) публикуется как RepresentationKind::Text (text/plain), а не StructuredXml', function (string $xml): void {
    [$fixture, $source, $reservations, $ctx, $dir] = createRoutingWorkspace($xml, 'notice.xml');

    try {
        $evidence = new DocumentFormatEvidence(
            DocumentFormat::Xml,
            'xml',
            'application/xml',
            NativeEstimatePrepareStrategy::class,
            null,
            null,
        );

        $outcome = app(NativeEstimatePrepareStrategy::class)->execute(
            source: $source,
            evidence: $evidence,
            reservations: $reservations,
            workspaceDir: $dir,
            execution: $ctx,
            deadline: hrtime(true) / 1e9 + 60,
        );

        expect($outcome)->toBeInstanceOf(StageSucceeded::class);
        $result = $outcome->result;
        Assert::assertInstanceOf(PreparedDocument::class, $result);

        expect($result->kind)->toBe(RepresentationKind::Text)
            ->and($result->mime)->toBe('text/plain')
            ->and($result->meta['tool'] ?? null)->toBe('generic-xml-text-extractor')
            ->and($result->meta['xml_kind'] ?? null)->toBe('generic');

        $stored = Storage::disk($result->text->reservation->disk)->get($result->text->reservation->objectKey());
        expect($stored)->toBeString()
            ->and($stored)->not->toBe('')
            ->and($stored)->toContain('0123456789012345678');
    } finally {
        File::deleteDirectory($dir);
    }
})->with([
    'epNotificationEF2020' => [
        <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020 xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
    <commonInfo>
        <purchaseNumber>0123456789012345678</purchaseNumber>
        <purchaseObjectInfo>Поставка строительных материалов</purchaseObjectInfo>
    </commonInfo>
</epNotificationEF2020>
XML,
    ],
    'protocol' => [
        <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epProtocolEF2020Final xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
    <commonInfo>
        <purchaseNumber>0123456789012345678</purchaseNumber>
        <docNumber>П1</docNumber>
    </commonInfo>
</epProtocolEF2020Final>
XML,
    ],
    'ooz' => [
        <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ObjectDescription>
    <Header num="0123456789012345678">
        <Title>Описание объекта закупки</Title>
    </Header>
</ObjectDescription>
XML,
    ],
]);

test('legacy NativeEstimateStrategy пишет только Text (text/plain) для не-сметного XML и идемпотентна при повторном запуске', function (): void {
    Storage::fake('s3');
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020>
    <commonInfo>
        <purchaseNumber>0999888777666555444</purchaseNumber>
        <purchaseObjectInfo>Ремонт кровли</purchaseObjectInfo>
    </commonInfo>
</epNotificationEF2020>
XML;

    $document = Document::factory()->create(['extension' => 'xml']);
    $path = 'documents/eis-notice.xml';
    Storage::disk('s3')->put($path, $xml);
    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'filename' => 'eis-notice.xml',
        'extension' => 'xml',
        'mime' => 'application/xml',
        'disk' => 's3',
        'storage_path' => $path,
        'size_bytes' => strlen($xml),
    ]);

    $strategy = app(NativeEstimateStrategy::class);
    expect($strategy->process($document, $version))->toBe(PreparationResult::ReadyForScreening);

    $reps = DocumentRepresentation::query()->where('document_version_id', $version->id)->get();
    expect($reps)->toHaveCount(1)
        ->and($reps->first()->kind)->toBe(RepresentationKind::Text)
        ->and($reps->first()->mime)->toBe('text/plain');

    $textContent = Storage::disk('s3')->get($reps->first()->storage_path);
    expect($textContent)->toContain('0999888777666555444')
        ->and($textContent)->toContain('Ремонт кровли');

    // Повторный запуск идемпотентен
    expect($strategy->process($document, $version))->toBe(PreparationResult::ReadyForScreening)
        ->and(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(1);
});

test('DocumentFormatInspector принимает не-сметный XML с UTF-8 BOM, ведущими пробелами, Windows-1251 и UTF-16LE', function (string $bytes): void {
    Storage::fake('s3');
    $document = Document::factory()->create(['extension' => 'xml']);
    $path = 'documents/encoded-notice.xml';
    Storage::disk('s3')->put($path, $bytes);

    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'filename' => 'encoded-notice.xml',
        'extension' => 'xml',
        'mime' => 'application/xml',
        'disk' => 's3',
        'storage_path' => $path,
        'size_bytes' => strlen($bytes),
    ]);

    $evidence = app(DocumentFormatInspector::class)->inspect($version);

    expect($evidence->reason)->toBeNull()
        ->and($evidence->format)->toBe(DocumentFormat::Xml)
        ->and($evidence->strategy)->toBe(NativeEstimateStrategy::class);
})->with([
    'utf8_bom_leading_whitespace' => ["\xEF\xBB\xBF   \n<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Notice><Title>Извещение</Title></Notice>"],
    'windows_1251' => [mb_convert_encoding("<?xml version=\"1.0\" encoding=\"windows-1251\"?>\n<Notice><Title>Извещение ЕИС</Title></Notice>", 'Windows-1251', 'UTF-8')],
    'utf16le_bom' => ["\xFF\xFE".mb_convert_encoding("<?xml version=\"1.0\" encoding=\"UTF-16\"?>\n<Notice><Title>Извещение</Title></Notice>", 'UTF-16LE', 'UTF-8')],
]);

test('сметные XML (.gge / GrandSmetaXml) сохраняют RepresentationKind::StructuredXml', function (string $kind): void {
    $xml = match ($kind) {
        'gge_xml' => (string) file_get_contents(resource_path('corpus/estimates/samples/EST-GGE-RIM-001.gge')),
        'grand_smeta_xml' => <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<Document ProgramVersion="GRAND-Smeta 2024.1">
    <Properties>
        <ObjectName>Тестовый объект</ObjectName>
    </Properties>
    <Chapters>
        <Chapter Caption="Раздел 1">
            <Item SysID="1" Number="1" Code="ГЭСН 01-01-001-01" Caption="Разработка грунта" Units="1000 м3" Quantity="1"/>
        </Chapter>
    </Chapters>
</Document>
XML,
    };
    [$fixture, $source, $reservations, $ctx, $dir] = createRoutingWorkspace($xml, 'estimate.xml');

    try {
        $evidence = new DocumentFormatEvidence(
            DocumentFormat::Xml,
            'xml',
            'application/xml',
            NativeEstimatePrepareStrategy::class,
            null,
            null,
        );

        $outcome = app(NativeEstimatePrepareStrategy::class)->execute(
            source: $source,
            evidence: $evidence,
            reservations: $reservations,
            workspaceDir: $dir,
            execution: $ctx,
            deadline: hrtime(true) / 1e9 + 60,
        );

        expect($outcome)->toBeInstanceOf(StageSucceeded::class);
        $result = $outcome->result;
        Assert::assertInstanceOf(PreparedDocument::class, $result);

        expect($result->kind)->toBe(RepresentationKind::StructuredXml)
            ->and($result->mime)->toBe('application/json');
    } finally {
        File::deleteDirectory($dir);
    }
})->with(['gge_xml', 'grand_smeta_xml']);

test('XXE (DOCTYPE/ENTITY) жёстко отклоняется без чтения файлов и сети', function (): void {
    $xxe = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE foo [<!ENTITY xxe SYSTEM 'file:///etc/passwd'>]>\n<Notice><Text>&xxe;</Text></Notice>";
    [$fixture, $source, $reservations, $ctx, $dir] = createRoutingWorkspace($xxe, 'xxe.xml');

    try {
        expect(fn () => (new GenericXmlTextExtractor)->extract($dir.'/source.xml'))
            ->toThrow(RuntimeException::class, 'DOCTYPE/ENTITY');

        $evidence = new DocumentFormatEvidence(
            DocumentFormat::Xml,
            'xml',
            'application/xml',
            NativeEstimatePrepareStrategy::class,
            null,
            null,
        );

        $outcome = app(NativeEstimatePrepareStrategy::class)->execute(
            source: $source,
            evidence: $evidence,
            reservations: $reservations,
            workspaceDir: $dir,
            execution: $ctx,
            deadline: hrtime(true) / 1e9 + 60,
        );

        expect($outcome)->toBeInstanceOf(StageSucceeded::class);
        $result = $outcome->result;
        Assert::assertInstanceOf(UnprocessableDocumentResult::class, $result);
        expect($result->reason)->toBe(UnprocessableReason::UnreadableFormat)
            ->and($result->detail)->not->toContain('root:x:0:0');
    } finally {
        File::deleteDirectory($dir);
    }
});

test('битый и усечённый XML переводится в UnprocessableReason::UnreadableFormat', function (): void {
    $broken = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Notice><CommonInfo><PurchaseNumber>123";
    [$fixture, $source, $reservations, $ctx, $dir] = createRoutingWorkspace($broken, 'broken.xml');

    try {
        $evidence = new DocumentFormatEvidence(
            DocumentFormat::Xml,
            'xml',
            'application/xml',
            NativeEstimatePrepareStrategy::class,
            null,
            null,
        );

        $outcome = app(NativeEstimatePrepareStrategy::class)->execute(
            source: $source,
            evidence: $evidence,
            reservations: $reservations,
            workspaceDir: $dir,
            execution: $ctx,
            deadline: hrtime(true) / 1e9 + 60,
        );

        expect($outcome)->toBeInstanceOf(StageSucceeded::class);
        $result = $outcome->result;
        Assert::assertInstanceOf(UnprocessableDocumentResult::class, $result);
        expect($result->reason)->toBe(UnprocessableReason::UnreadableFormat);
    } finally {
        File::deleteDirectory($dir);
    }
});

test('GenericXmlTextExtractor детерминирован и даёт побитово одинаковый text и content_hash', function (): void {
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Notice version="1.0" id="42">
    <Item>Позиция 1</Item>
    <Item>Позиция 2</Item>
</Notice>
XML;
    $tmp = tempnam(sys_get_temp_dir(), 'xml_det_');
    file_put_contents($tmp, $xml);

    try {
        $extractor = new GenericXmlTextExtractor;
        $first = $extractor->extract($tmp);
        $second = $extractor->extract($tmp);

        expect($second)->toBe($first)
            ->and(hash('sha256', $second['text']))->toBe(hash('sha256', $first['text']))
            ->and($first['root_tag'])->toBe('Notice')
            ->and($first['sections'])->toBe(2)
            ->and($first['truncated'])->toBeFalse();
    } finally {
        @unlink($tmp);
    }
});
