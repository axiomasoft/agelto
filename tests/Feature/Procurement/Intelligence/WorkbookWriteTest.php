<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Intelligence\Ir\WorkbookBlocks;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    config(['intel.ir.enabled' => true, 'intel.ir.private_workbooks' => true]);
    $this->book = tempnam(sys_get_temp_dir(), 'xlsx-write-');
    file_put_contents($this->book, gzdecode(file_get_contents(resource_path('corpus/common/sources/MIX-XLSX-001.xlsx.gz'))));
    $zip = new ZipArchive;
    $zip->open($this->book);
    $part = 'xl/worksheets/sheet3.xml';
    $rows = '';
    for ($n = 100; $n <= 6200; $n++) {
        $rows .= '<row r="'.$n.'"><c r="A'.$n.'"><f>B'.$n.'*2</f><v>'.($n * 2).'</v></c></row>';
    }
    $this->sheet = str_replace('</sheetData>', $rows.'</sheetData>', $zip->getFromName($part));
    $zip->addFromString($part, $this->sheet);
    $zip->close();
    $this->index = XlsxCellIndex::build($this->book);
    $this->sha = hash_file('sha256', $this->book);
    $this->envelope = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, '', 'xlsx', meta: [
        'workbook_manifest' => ['cell_index' => $this->index],
    ]);
    expect(app(DocumentIrStore::class)->put($this->sha, $this->envelope))->toBeTrue();
    $this->blocks = WorkbookBlocks::forEnvelope($this->sha, $this->envelope);
});

afterEach(function (): void {
    if (is_file($this->book)) {
        unlink($this->book);
    }
});

test('после остановок сохраняет подтверждённые блоки ячеек и XML без частичной публикации', function (): void {
    $written = [];
    $stage = static function ($stream, $n) use (&$written): void {
        expect(DB::connection('intel')->transactionLevel())->toBe(0);
        $key = "$stream:$n";
        expect($written)->not->toHaveKey($key);
        $written[$key] = true;
        if (in_array($key, ['cells:2', 'xml:1'], true)) {
            throw new RuntimeException('Interrupted.');
        }
    };
    foreach (['cells:2', 'xml:1'] as $last) {
        expect(fn () => $this->blocks->persist($this->book, $this->index, $stage))->toThrow(RuntimeException::class, 'Interrupted.');
        DB::purge('intel');
        expect(array_key_last($written))->toBe($last)
            ->and(DB::connection('intel')->table('intel_workbook_staging')->count())->toBe(count($written))
            ->and(fn () => $this->blocks->directory())->toThrow(RuntimeException::class, 'Workbook block unavailable.');
    }
    $pending = DB::connection('intel')->table('intel_workbook_staging')->where('stream', 'cells')->orderBy('ordinal')->pluck('ciphertext')->all();
    $this->blocks->persist($this->book, $this->index, $stage);
    $this->blocks->persist($this->book, $this->index, $stage);
    $directory = $this->blocks->directory();
    $sheet = collect($directory['parts'])->where('name', 'xl/worksheets/sheet3.xml')->sole();
    $actual = DB::connection('intel')->table('intel_workbook_blocks')->where('stream', 'cells')->orderBy('ordinal')->pluck('ciphertext')->all();
    expect($actual)->toBe($pending)
        ->and(DB::connection('intel')->table('intel_workbook_staging')->count())->toBe(0)
        ->and($directory['index'])->toBe($this->index)
        ->and(implode('', iterator_to_array($this->blocks->xml($sheet))))->toBe($this->sheet);
    $n = count($this->index['blocks']) - 1;
    expect($this->blocks->cells($n, $this->index['blocks'][$n]))->toContain('[3,"A6200","n","0","B6200*2","12400",null]');
});

test('повреждение уже проверенного блока отменяет замену до восстановления из неизменённого файла', function (): void {
    $this->blocks->persist($this->book, $this->index);
    $active = DB::connection('intel')->table('intel_workbook_blocks')->where('stream', 'cells')->where('ordinal', 0);
    $before = $active->soleValue('ciphertext');
    $corrupt = static function ($stream, $n): void {
        if ($stream === 'directory' && $n === 0) {
            $pending = DB::connection('intel')->table('intel_workbook_staging')->where('stream', 'cells');
            (clone $pending)->where('ordinal', 0)->update(['ciphertext' => $pending->where('ordinal', 1)->value('ciphertext')]);
        }
    };
    expect(fn () => $this->blocks->persist($this->book, $this->index, $corrupt, restart: true))
        ->toThrow(RuntimeException::class, 'Workbook staging changed.')
        ->and($active->soleValue('ciphertext'))->toBe($before)
        ->and(fn () => $this->blocks->persist($this->book, $this->index))->toThrow(RuntimeException::class, 'Workbook block binding failed.')
        ->and($this->blocks->directory()['index'])->toBe($this->index);
    $body = file_get_contents($this->book);
    file_put_contents($this->book, $body.'!');
    expect(fn () => $this->blocks->persist($this->book, $this->index, restart: true))->toThrow(RuntimeException::class, 'Workbook source mismatch.')
        ->and($active->soleValue('ciphertext'))->toBe($before);
    file_put_contents($this->book, $body);
    $this->blocks->persist($this->book, $this->index, restart: true);
    expect($active->soleValue('ciphertext'))->not->toBe($before)
        ->and($this->blocks->directory()['index'])->toBe($this->index);
});

test('смена конверта и отзыв исключают продолжение и удаляют неподтверждённые части при отзыве', function (): void {
    $stop = static fn () => throw new RuntimeException('Interrupted.');
    expect(fn () => $this->blocks->persist($this->book, null, $stop))->toThrow(RuntimeException::class, 'Interrupted.');
    $staged = DB::connection('intel')->table('intel_workbook_staging');
    $stale = new WorkbookBlocks($this->sha, str_repeat('0', 64));
    expect(fn () => $stale->persist($this->book, null, restart: true))->toThrow(RuntimeException::class, 'Stale workbook snapshot.')
        ->and($staged->count())->toBe(1);
    $revoke = fn () => app(DocumentIrStore::class)->redact($this->sha);
    expect(fn () => $this->blocks->persist($this->book, null, $revoke))->toThrow(RuntimeException::class, 'Stale workbook snapshot.')
        ->and($staged->count())->toBe(0)
        ->and(DB::connection('intel')->table('intel_workbook_blocks')->count())->toBe(0)
        ->and(fn () => $this->blocks->persist($this->book, null))->toThrow(RuntimeException::class, 'Stale workbook snapshot.');
});

test('каталог крупнее одного кадра читается целиком и обнаруживает пропуск последней части', function (): void {
    $zip = new ZipArchive;
    $zip->open($this->book);
    for ($i = 0; $i < 500; $i++) {
        $zip->addFromString('xl/'.str_repeat('x', 420).$i.'.xml', '<fixture/>');
    }
    $zip->close();
    $sha = hash_file('sha256', $this->book);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, '', 'xlsx');
    app(DocumentIrStore::class)->put($sha, $ir);
    $storage = WorkbookBlocks::forEnvelope($sha, $ir);
    $storage->persist($this->book, null);
    $parts = DB::connection('intel')->table('intel_workbook_blocks')->where('content_sha256', $sha)->where('stream', 'directory');
    expect($parts->count())->toBeGreaterThan(2)
        ->and(count($storage->directory()['parts']))->toBeGreaterThan(500);
    $parts->where('ordinal', $parts->max('ordinal'))->delete();
    expect(fn () => $storage->directory())->toThrow(RuntimeException::class, 'Workbook block unavailable.');
});
