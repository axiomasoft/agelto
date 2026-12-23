<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrIssues;
use App\Repositories\Procurement\Intelligence\Regions\RegionPlanRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\Archive\ZipInventory;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Prepare\XmlInventory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\BlobRetentionFixture;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\ProcessCore\StubPdfTools;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local', 'intel.ir.enabled' => true,
        'intel.ir.region_dispatch' => true, 'documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
});

test('исходный каталог выявляет лист, пропущенный одновременно сеткой и её описью', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'book');
    $output = tempnam(sys_get_temp_dir(), 'grid');
    try {
        file_put_contents($file, gzdecode(file_get_contents(resource_path('corpus/common/sources/MIX-XLSX-001.xlsx.gz'))));
        expect(TextGridRenderer::runSubprocess($file, 'xlsx', 1000, 20000, $output))->toBe(0);
        $grid = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        unlink($file);
        unlink($output);
    }
    $builder = app(DocumentIrBuilder::class);
    $ir = $builder->build(RepresentationKind::TextGrid, $grid['text'], 'xlsx', meta: $grid);
    $gold = json_decode(file_get_contents(resource_path('corpus/common/gold/MIX-XLSX-001.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($ir->meta['gaps'])->toBe([])
        ->and($ir->meta['formula_links'])->toEqualCanonicalizing($gold['links']);

    $bad = $grid;
    $bad['text'] = substr($grid['text'], 0, strrpos($grid['text'], "\n## SHEET:"));
    foreach (['visible_sheets', 'source_sheets', 'grid_merges'] as $key) {
        array_pop($bad['workbook_manifest'][$key]);
    }
    $partial = $builder->build(RepresentationKind::TextGrid, $bad['text'], 'xlsx', meta: $bad);
    // Even in the favourable case of a source identical to prepared bytes,
    // an incomplete inventory must block both routing and eviction.
    $f = new BlobRetentionFixture('ignore', $bad['text'], reversible: true);
    $sha = hash('sha256', $bad['text']);
    $proof = app(DocumentIrProof::class);
    expect($partial->meta['gaps'])->toContain('sheet_catalog_mismatch:3')
        ->and($proof->publish($f->version->id, $sha, $sha, $partial))->toBeTrue()
        ->and($proof->recover($f->version->id, $sha, $sha))->toBe($bad['text'])
        ->and(app(RegionPlanRepository::class)->forVersion($f->version->id, $sha))->toBe([]);
    expect($proof->verifyExisting($f->version->id, $sha, $sha))->toBeTrue();
    $report = coverageIssues($f->version->id);
    expect($report['count'])->toBe(2)
        ->and($report['issues'][0])->toMatchArray(['address' => 'sheet:3', 'code' => 'sheet_catalog_mismatch', 'category' => 'defect']);
    foreach ([1, 2] as $cycle) {
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        $f->assertRetained();
    }
});

test('ZIP с ошибкой CRC сохраняет соседнее вложение и запрещает освобождать родителя', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'archive');
    try {
        file_put_contents($path, gzdecode(file_get_contents(resource_path('corpus/common/sources/ARC-ZIP-001.zip.gz'))));
        $actual = ZipInventory::inspect($path);
        $gold = json_decode(file_get_contents(resource_path('corpus/common/gold/ARC-ZIP-001.json')), true, flags: JSON_THROW_ON_ERROR);
        expect($actual['gaps'])->toBe($gold['gaps'])
            ->and($actual['parts'][3]['same_as'])->toBe('member:1/member:2');
        foreach ($gold['parts'] as $i => $member) {
            expect($actual['parts'][$i])->toMatchArray($member);
        }
        $zip = new ZipArchive;
        $zip->open($path);
        $inner = $zip->getFromIndex(0);
        $zip->close();
    } finally {
        unlink($path);
    }
    $f = new PrepareFixtures($inner, metadata: new SourceDocumentMetadata('inner.zip', 'application/zip', detectedExtension: 'zip'));
    $context = $f->context();
    $outcome = $f->handler(new StubPdfTools(1))->execute($f->input, $context);
    expect($outcome->result)->toBeInstanceOf(ExpandedArchiveResult::class)
        ->and(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $version = $f->input->documentVersionId;
    $row = DB::table('prc_document_version_runtime_states as i')->where('i.document_version_id', $version)->where('i.namespace', 'archive_inventory');
    $inventory = json_decode($row->soleValue('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect(coverageIssues($version)['issues'][0])->toMatchArray(['address' => 'member:1', 'code' => 'crc_mismatch']);
    expect($inventory['coverage'])->toBe('partial')
        ->and($inventory['members'][0])->toMatchArray(['status' => 'crc_mismatch', 'sha256' => null, 'version_id' => null])
        ->and($inventory['members'][1])->toMatchArray(['status' => 'read', 'sha256' => $gold['parts'][2]['sha256']])
        ->and($row->whereRaw(ArchiveInventory::COMPLETE)->exists())->toBeFalse()
        ->and(DB::table('prc_document_versions')->where('parent_version_id', $version)->pluck('archive_entry_path')->all())->toBe(['b.txt']);
});

test('прямые признаки GGE доступны из IR по номеру элемента, включая знак и точность', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'xml');
    try {
        file_put_contents($path, gzdecode(file_get_contents(resource_path('corpus/common/sources/MAT-GGE-001.gge.gz'))));
        $source = app(NativeEstimateParser::class)->parseLocal($path, 'gge');
        $ir = app(DocumentIrBuilder::class)->build($source['kind'], $source['json'], 'gge', meta: $source['meta']);
        $values = iterator_to_array($ir->sourceXml());
        expect($values['/Construction[1]/Object[1]/Estimate[1]/Sections[1]/Section[1]/Items[1]/Item[2]/Material[1]/PriceTotalCur[1]'])->toBe('-0.63')
            ->and(PreparedIrBytes::restore($ir, hash('sha256', $source['json'])))->toBe($source['json']);
        file_put_contents($path, '<!DOCTYPE test><test/>');
        expect(XmlInventory::read($path)['gap'])->toBe('xml_unavailable');
        file_put_contents($path, '<doc>'.str_repeat('<item/>', 17000).'</doc>');
        expect(XmlInventory::read($path)['gap'])->toBe('xml_inventory_limit');
    } finally {
        unlink($path);
    }
});

test('чужой SHA не создаёт слепок и не заменяет проверенную квитанцию', function (): void {
    $text = 'Проверенный источник';
    $sha = hash('sha256', $text);
    $other = hash('sha256', 'Другое содержимое');
    $version = (new BlobRetentionFixture('ignore', $text, reversible: true))->version->id;
    $proof = app(DocumentIrProof::class);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    expect($proof->publish($version, $sha, $sha, $ir))->toBeTrue()
        ->and($proof->publish($version, $other, $sha, $ir))->toBeFalse()
        ->and($proof->verifyExisting($version, $other, $sha))->toBeFalse()
        ->and($proof->recover($version, $other, $sha))->toBeNull()
        ->and($proof->recover($version, $sha, $sha))->toBe($text)
        ->and(DB::connection('intel')->table('intel_document_ir')->where('content_sha256', $other)->exists())->toBeFalse();
});

test('локальный заголовок без каталога ZIP не выдаёт полное вложение', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'archive');
    try {
        file_put_contents($path, gzdecode(file_get_contents(resource_path('corpus/common/sources/ARC-ZIP-002.zip.gz'))));
        $actual = ZipInventory::inspect($path);
        $gold = json_decode(file_get_contents(resource_path('corpus/common/gold/ARC-ZIP-002.json')), true, flags: JSON_THROW_ON_ERROR);
        expect($actual['coverage'])->toBe('partial')
            ->and($actual['gaps'])->toBe($gold['gaps'])
            ->and($actual['parts'])->toEqual($gold['parts']);
    } finally {
        unlink($path);
    }
});

test('встроенные объекты имеют порядковые номера, SHA и признаки пропуска без содержимого и имени', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'objects');
    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        $zip->addFromString('xl/embeddings/private.bin', 'opaque bytes');
        $zip->addFromString('_xmlsignatures/private.xml', 'signature');
        $zip->addFromString('xl/vbaProject.bin', 'macro');
        $zip->addFromString('xl/media/private.png', str_repeat('x', 8388608));
        $zip->close();
        $objects = OfficeObjects::inspect($path, 'xlsx');
    } finally {
        unlink($path);
    }
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, 'Заголовок', 'xlsx', meta: ['office_objects' => $objects]);
    expect($ir->meta['office_objects'][0])->toBe([1, 'embeddings', 12, crc32('opaque bytes'), hash('sha256', 'opaque bytes'), 'read'])
        ->and($ir->meta['office_objects'][1][1])->toBe('_xmlsignatures')
        ->and($ir->meta['office_objects'][2][1])->toBe('vbaproject.bin')
        ->and($ir->meta['office_objects'][3][4])->toBeNull()
        ->and($ir->meta['gaps'])->toContain('embedded_object_unparsed:2', 'embedded_object_limit:5')
        ->and($ir->toCanonicalJson())->not->toContain('private', 'opaque bytes');
    $gsfx = OfficeObjects::gsfx(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'));
    expect(array_column($gsfx, 1))->toBe(['data', 'properties'])
        ->and(array_column($gsfx, 5))->toBe(['read', 'read']);
});

/** @return array<string,mixed> */
function coverageIssues(int $version): array
{
    return json_decode(DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
        ->where('namespace', DocumentIrIssues::KEY)->whereNull('expires_at')->soleValue('payload'), true, flags: JSON_THROW_ON_ERROR);
}

test('для неизвестного формата сохранён адрес всей версии без публикации или раскрытия содержимого', function (): void {
    $bytes = gzdecode(file_get_contents(resource_path('corpus/common/sources/UNKNOWN-BIN-001.bin.gz')));
    $f = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata('unknown.bin', 'application/octet-stream'));
    $context = $f->context();
    $outcome = $f->handler(new StubPdfTools(1))->execute($f->input, $context);
    expect(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $version = $f->input->documentVersionId;
    expect(coverageIssues($version)['issues'][0])->toMatchArray([
        'code' => 'unsupported_format', 'category' => 'unsupported', 'address' => 'bytes:0-7',
    ])->and(DB::table('prc_analysis_regions')->where('document_version_id', $version)->exists())->toBeFalse()
        ->and(DB::table('prc_document_versions')->where('id', $version)->whereRaw("encode(content_hash,'hex')=?", [hash('sha256', $bytes)])->exists())->toBeTrue();
});
