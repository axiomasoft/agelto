<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Prepare\Tools\PdfBatchArtifact;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

test('подготовка по сигнатуре сохраняет геометрию native и OCR через checkpoint и отдельную БД', function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    config(['intel.ir.enabled' => true, 'intel.ir.storage' => 'inline_zstd']);
    $pdf = file_get_contents(resource_path('corpus/estimates/samples/EST-PDF-MIXED-001.pdf'));
    $sha = hash('sha256', $pdf);
    $f = new PrepareFixtures($pdf, metadata: new SourceDocumentMetadata('wrong.sig', 'application/octet-stream'));
    unset($pdf);
    for ($i = 0; $i < 2; $i++) {
        $ctx = $f->context();
        $result = $f->handler(app(PageBatchOcr::class))->execute($f->input, $ctx);
        expect($result)->toBeInstanceOf($i === 0 ? StagePartial::class : StageSucceeded::class);
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $result)->status)->toBe(CompletionStatus::Applied);
    }

    $rep = DB::table('prc_document_representations')->where('range_key', 'complete')->sole();
    $blank = json_decode($rep->coverage_manifest, true, flags: JSON_THROW_ON_ERROR)['pages'][2];
    expect($blank['status'])->toBe('proved_blank')->and($blank['evidence'])->toStartWith('raster_blank:');
    $prepared = Storage::disk($rep->disk)->get($rep->storage_path);
    expect($prepared)->toContain('NATIVE ANCHOR ONE', 'SCANNED ANCHOR TWO')
        ->and(mb_check_encoding($prepared, 'UTF-8'))->toBeTrue()
        ->and(DB::table('prc_document_representations')->where('range_key', 'pages:0:3')->value('mime'))->toBe(PdfBatchArtifact::MIME);
    $ir = app(DocumentIrStore::class)->get($sha);
    expect($ir)->not->toBeNull()->and($ir->sourceExt)->toBe('pdf')
        ->and(array_column(array_column($ir->parts, 'geometry'), 'source'))->toBe(['native', 'ocr', 'blank']);
    foreach ([0 => 'NATIVE', 1 => 'SCANNED'] as $index => $expected) {
        $part = $ir->parts[$index];
        [$block,$offset,$length,$x1,$y1,$x2,$y2] = $part['geometry']['words'][0];
        expect(substr($part['blocks'][$block]['text'], $offset, $length))->toBe($expected)
            ->and($x1)->toBeLessThan($x2)->and($y1)->toBeLessThan($y2);
    }
    expect(app(DocumentIrProof::class)->recover($f->input->documentVersionId, $sha, hash('sha256', $prepared)))->toBe($prepared);
});

test('подготовка читает текстовую таблицу в неизвестном формате и сохраняет ячейки в intel', function (): void {
    config(['intel.ir.enabled' => true]);
    $bytes = "Номер;Наименование;Количество;Цена\n1;\"Труба; сталь\";17,50;1 250,00\n";
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $f = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata('сведения.dat', 'application/octet-stream'));
    $ctx = $f->context();
    $outcome = $f->handler(app(PageBatchOcr::class))->execute($f->input, $ctx);
    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result)->toBeInstanceOf(PreparedDocument::class)
        ->and($outcome->result->kind)->toBe(RepresentationKind::Text);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $ir = app(DocumentIrStore::class)->get(hash('sha256', $bytes));
    expect($ir->parts[0]['blocks'][1]['cells'][1]['raw'])->toBe('Труба; сталь')
        ->and($ir->parts[0]['blocks'][1]['cells'][2]['decimal'])->toBe('17.50');
});
