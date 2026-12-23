<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrIssues;
use App\Repositories\Procurement\Intelligence\Regions\RegionPlanRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionReport;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Intelligence\Ir\ZipDocumentIr;
use App\Services\Procurement\Intelligence\Ir\ZipTreeReader;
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
    $sha = hash('sha256', $inner);
    $proof = app(DocumentIrProof::class);
    $verified = $proof->readableEnvelope($version, $sha);
    $directory = ZipDocumentIr::inventory($verified);
    expect($directory['coverage'])->toBe('partial')
        ->and($directory['parts'][0]['status'])->toBe('crc_mismatch')
        ->and($directory['parts'][1]['sha256'])->toBe($gold['parts'][2]['sha256'])
        ->and($proof->verifiedEnvelope($version, $sha))->toBeNull()
        ->and($proof->recover($version, $sha, $verified->meta['prepared_sha256']))->toBeNull()
        ->and(app(DocumentIrStore::class)->part($sha, 1))->toBe($verified->parts[1]);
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
        $bytes = file_get_contents($path);
        $gold = json_decode(file_get_contents(resource_path('corpus/common/gold/ARC-ZIP-002.json')), true, flags: JSON_THROW_ON_ERROR);
        expect($actual['coverage'])->toBe('partial')
            ->and($actual['gaps'])->toBe($gold['gaps'])
            ->and($actual['parts'])->toEqual($gold['parts']);
    } finally {
        unlink($path);
    }
    $f = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata('broken.zip', 'application/zip', detectedExtension: 'zip'));
    $context = $f->context();
    $outcome = $f->handler(new StubPdfTools(1))->execute($f->input, $context);
    expect(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $version = $f->input->documentVersionId;
    $verified = app(DocumentIrProof::class)->readableEnvelope($version, hash('sha256', $bytes));
    expect(ZipDocumentIr::inventory($verified))->toBe($actual);
});

test('чтение каталога ZIP не даёт права удалять исходный контейнер и не переносит права другой закупки', function (): void {
    $bytes = gzdecode(file_get_contents(resource_path('corpus/common/sources/MIX-ZIP-001.zip.gz')));
    $f = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata('package.zip', 'application/zip', detectedExtension: 'zip'));
    $context = $f->context();
    $outcome = $f->handler(new StubPdfTools(1))->execute($f->input, $context);
    expect(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $version = $f->input->documentVersionId;
    $sha = hash('sha256', $bytes);
    $proof = app(DocumentIrProof::class);
    $verified = $proof->readableEnvelope($version, $sha);
    $gold = json_decode(file_get_contents(resource_path('corpus/common/gold/MIX-ZIP-001.json')), true, flags: JSON_THROW_ON_ERROR);
    $known = [$gold['parts'][0]['sha256'] => $gold['parts'][0]['target']];
    $row = DB::table('prc_document_version_runtime_states as i')->where('i.namespace', 'archive_inventory')->where('i.document_version_id', $version);
    expect(ZipDocumentIr::inventory($verified, $known)['parts'])->toEqual($gold['parts'])
        ->and(ZipDocumentIr::inventory($verified)['parts'][0]['status'])->toBe('read')
        ->and($verified->toCanonicalJson())->not->toContain($gold['parts'][0]['target'])
        ->and($proof->verifiedEnvelope($version, $sha))->toBeNull()
        ->and($proof->readableEnvelope($version + 1, $sha))->toBeNull()
        ->and((clone $row)->whereRaw(ArchiveInventory::COMPLETE)->exists())->toBeTrue()
        ->and($row->whereRaw(ArchiveInventory::RELEASABLE)->exists())->toBeFalse();

    $store = app(DocumentIrStore::class);
    DocumentIrIssues::failure($version, new RuntimeException('Offline'));
    DocumentIrIssues::archive($version, $verified->parts);
    expect(coverageIssues($version)['stage'])->toBe('storage');
    $proof->verifyExisting($version, $sha, $verified->meta['prepared_sha256']);
    expect(DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
        ->where('namespace', DocumentIrIssues::KEY)->whereNull('expires_at')->exists())->toBeFalse();
    expect($store->put($sha, $verified))->toBeFalse()
        ->and($store->get($sha)->toCanonicalJson())->toBe($verified->toCanonicalJson());
    $store->redact($sha);
    expect($proof->readableEnvelope($version, $sha))->toBeNull()
        ->and($store->put($sha, $verified))->toBeFalse()
        ->and($store->get($sha))->toBeNull();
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

test('дерево отдельных описей ZIP восстанавливается из двух БД и не обходит отзыв вложения', function (): void {
    $bytes = gzdecode(file_get_contents(resource_path('corpus/common/sources/ARC-ZIP-001.zip.gz')));
    $gold = json_decode(file_get_contents(resource_path('corpus/common/gold/ARC-ZIP-001.json')), true, flags: JSON_THROW_ON_ERROR);
    $f = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata('nested.zip', 'application/zip', detectedExtension: 'zip'));
    $context = $f->context();
    $outcome = $f->handler(new StubPdfTools(1))->execute($f->input, $context);
    expect(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $version = $f->input->documentVersionId;
    $sha = hash('sha256', $bytes);
    $nestedSha = $gold['parts'][0]['sha256'];
    $child = DB::table('prc_document_versions')->where('parent_version_id', $version)
        ->whereRaw("encode(content_hash,'hex')=?", [$nestedSha])->soleValue('id');
    $tree = app(ZipTreeReader::class);
    expect($tree->read($version, $sha)['gaps'])->toBe([['address' => 'member:1', 'reason' => 'nested_inventory_unavailable']]);
    $path = tempnam(sys_get_temp_dir(), 'child');
    try {
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $zip->open($path);
        $nested = $zip->getFromIndex(0);
        $zip->close();
        expect(hash('sha256', $nested))->toBe($nestedSha);
        file_put_contents($path, $nested);
        $childIr = ZipDocumentIr::build(ZipInventory::inspect($path));
    } finally {
        unlink($path);
    }
    app(DocumentIrProof::class)->publish($child, $nestedSha, $childIr->meta['prepared_sha256'], $childIr);
    $after = $tree->read($version, $sha);
    expect($after['coverage'])->toBe('partial')
        ->and($after['gaps'])->toBe($gold['gaps'])
        ->and($after['parts'][3]['same_as'])->toBe('member:1/member:2');
    foreach ($gold['parts'] as $i => $member) {
        expect($after['parts'][$i])->toMatchArray($member);
    }
    $document = Document::query()->where('current_version_id', $version)->sole();
    $report = app(RegionReport::class)->read($document);
    expect($report['members'])->toHaveCount(4)
        ->and($report['directory_coverage'])->toBe('partial')
        ->and($report['members'][3]['same_as'])->toBe('member:1/member:2')
        ->and($report['issues'])->toContain(['code' => 'crc_mismatch', 'address' => 'member:1/member:1'])
        ->and(json_encode($report))->not->toContain('nested.zip', 'b.txt', 'sha256', $nestedSha, 'version_id');
    app(DocumentIrStore::class)->redact($nestedSha);
    $revoked = $tree->read($version, $sha);
    expect($revoked['parts'])->toHaveCount(2)
        ->and(app(RegionReport::class)->read($document)['members'])->toHaveCount(2)
        ->and($revoked['gaps'])->toBe([['address' => 'member:1', 'reason' => 'nested_inventory_unavailable']]);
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

test('большая книга сохраняет адреса блоков в intel и требует исходную версию для повтора', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'large');
    $output = tempnam(sys_get_temp_dir(), 'grid');
    try {
        file_put_contents($path, gzdecode(file_get_contents(resource_path('corpus/common/sources/MIX-XLSX-001.xlsx.gz'))));
        $zip = new ZipArchive;
        $zip->open($path);
        $part = 'xl/worksheets/sheet3.xml';
        $xml = $zip->getFromName($part);
        $rows = '';
        for ($n = 101; $n <= 8600; $n++) {
            $rows .= '<row r="'.$n.'"><c r="A'.$n.'"><v>11111111111111.99</v></c></row>';
        }
        $zip->addFromString($part, str_replace('</sheetData>', $rows.'</sheetData>', $xml));
        $zip->close();
        $sha = hash_file('sha256', $path);
        expect(TextGridRenderer::runSubprocess($path, 'xlsx', 10000, 120000, $output))->toBe(0);
        $grid = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        $envelope = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, $grid['text'], 'xlsx', meta: $grid);
        $store = app(DocumentIrStore::class);
        expect($envelope->meta['gaps'])->toContain('cell_source_required')
            ->and(fn () => $store->put(str_repeat('a', 64), $envelope))->toThrow(InvalidArgumentException::class)
            ->and($store->put($sha, $envelope))->toBeTrue();
        $fixture = new BlobRetentionFixture('expanded', file_get_contents($path), reversible: true);
        $version = $fixture->version->id;
        app(DocumentIrProof::class)->verifyExisting($version, $sha, hash('sha256', $grid['text']));
        $reader = app(CurrentDocumentIr::class);
        $index = $store->get($sha)->meta['cell_index'];
        $last = count($index['blocks']) - 1;
        $delivered = [];
        $reader->replayCells($version, $sha, $path, $last, static function (int $block, string $stream) use (&$delivered): void {
            $delivered[$block] = $stream;
        });
        expect(array_keys($delivered))->toBe([$last])
            ->and($delivered[$last])->toContain('[3,"A8600","n","0",null,"11111111111111.99",null]');
        $delivered = [];
        $revoke = static function (int $block, string $data) use ($fixture, &$delivered): void {
            $delivered[] = $block;
            app(IntelTakedownRepository::class)->recordTakedown($fixture->document->procurement_id, now()->startOfMonth()->toDateString());
        };
        expect(fn () => $reader->replayCells($version, $sha, $path, 0, $revoke))->toThrow(RuntimeException::class, 'Workbook receipt revoked.')
            ->and($delivered)->toBe([0])
            ->and(fn () => $reader->replayCells($version, $sha, $path, 1, $revoke))->toThrow(RuntimeException::class, 'Workbook index unavailable.');
    } finally {
        unlink($path);
        unlink($output);
    }
});
