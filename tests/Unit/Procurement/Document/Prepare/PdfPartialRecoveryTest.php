<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Prepare\Tools\PdfBatchArtifact;
use App\Services\Procurement\Prepare\Tools\PdfPageGeometry;
use App\Services\Procurement\Prepare\Tools\PdfPageTextReader;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Settings\DocumentAcquisitionSettings;
use Tests\Support\ProcessCore\ToolContext;

/** Независимый PDF из трёх страниц. Нативные строки, подпись над растром и белый лист. */
function makePartialRecoveryPdf(): string
{
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Count 3 /Kids [5 0 R 7 0 R 9 0 R] >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        "<< /Type /XObject /Subtype /Image /Width 2 /Height 2 /ColorSpace /DeviceGray /BitsPerComponent 8 /Length 4 >>\nstream\n\0\xff\xff\0\nendstream",
    ];
    foreach ([
        'BT /F1 12 Tf 16 TL 20 270 Td (NATIVE) Tj T* (ROW) Tj T* (VALUE) Tj T* (305) Tj ET',
        'BT /F1 12 Tf 20 270 Td (BASE 410) Tj ET q 200 0 0 180 20 30 cm /Scan Do Q',
        '',
    ] as $stream) {
        $content = count($objects) + 2;
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << /Font << /F1 3 0 R >> /XObject << /Scan 4 0 R >> >> /Contents '.$content.' 0 R >>';
        $objects[] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
    }
    $pdf = "%PDF-1.4\n";
    $size = count($objects) + 1;
    $xref = "xref\n0 $size\n0000000000 65535 f \n";
    foreach ($objects as $i => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
    }

    return $pdf.$xref."trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
}

test('отказ OCR сохраняет доступные строки и координаты без доказательства покрытия', function (bool $missingRaster): void {
    $settings = (new ReflectionClass(DocumentAcquisitionSettings::class))->newInstanceWithoutConstructor();
    $settings->prepare_max_ocr_pages = 10;
    $settings->prepare_ocr_languages = 'eng';
    $settings->prepare_quality_threshold = 0.5;
    $settings->prepare_artifact_max_bytes = 16777216;
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    config(['ai.tools.ocrmypdf_bin' => $missingRaster ? '/bin/true' : '/bin/false']);
    if ($missingRaster) {
        config(['ai.tools.pdftoppm_bin' => '/bin/true']);
    }
    app(BoundedToolProcess::class)->inWorkspace('ocr_loss_', static function (string $dir) use ($missingRaster): void {
        $path = $dir.'/input.pdf';
        file_put_contents($path, makePartialRecoveryPdf());
        $ctx = ToolContext::make();
        $deadline = hrtime(true) / 1e9 + 45;
        $batch = app(PageBatchOcr::class)->batch($path, $dir, new PrepareRange(0, 3), $ctx, $deadline);
        $body = PdfBatchArtifact::encode($batch);
        $geometry = [];
        $remaining = PdfPageGeometry::MAX_WORDS;
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, $body);
            PdfBatchArtifact::extract($stream, strlen($body), $geometry, $remaining);
            rewind($stream);
            $text = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
        $office = app(PdfTextExtractor::class)->extractAnchoredPages($path, $dir, $ctx, $deadline);
        expect($text)->toBe($batch->anchoredText)->toContain('[page:1]', 'NATIVE', '305', '[page:2]', 'BASE 410', '[page:3]')
            ->and($office['text'])->toBe($text)
            ->and($office['pages'])->toEqual($batch->pages)
            ->and($office['page_geometry'])->toBe($geometry)
            ->and(array_column($batch->pages, 'status'))->toBe([PageTextStatus::NativeText, PageTextStatus::Unrecognized, $missingRaster ? PageTextStatus::Unrecognized : PageTextStatus::ProvedBlank])
            ->and($batch->pages[1]->evidence)->toBe('ocr_failed')
            ->and($geometry[1]['source'])->toBe('native')
            ->and($geometry[1]['words'])->toHaveCount(2)
            ->and(glob($dir.'/batch-*'))->toBe([]);
        if (! $missingRaster) {
            // В принятой первой странице заменено только слово той же длины.
            // Вторую страницу OCR испортил. Её координаты нужны из оригинала.
            $converted = $dir.'/converted.pdf';
            file_put_contents($converted, str_replace(['NATIVE', 'BASE 410'], ['ACCEPT', 'BASE 419'], makePartialRecoveryPdf()));
            $reader = new PdfPageTextReader(app(BoundedToolProcess::class), app(PreparePolicy::class), $dir, $ctx, $deadline);
            $layers = $reader->read($path, 3);
            $layers[0] = str_replace('NATIVE', 'ACCEPT', $layers[0]);
            $selected = $reader->layerGeometry($path, $converted, $layers, ['ocr', 'native', 'blank'], 4);
            expect(array_column($selected, 'page'))->toBe([5, 6, 7])
                ->and(array_column($selected, 'unmapped'))->toBe([0, 0, 0])
                ->and($selected[1]['words'])->toBe($geometry[1]['words']);
        }
        $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'pdf', meta: [
            'prepare_pages' => $batch->pages, 'page_geometry' => $geometry, 'ocr_quality' => 'native',
        ]);
        $read = DocumentIrEnvelope::fromDecoded(json_decode($ir->toCanonicalJson(), true, flags: JSON_THROW_ON_ERROR),
            $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt);
        expect($read->ocrQuality)->toBe(DocumentIrEnvelope::OCR_LOW)
            ->and($read->meta['gaps'])->toContain('ocr_incomplete', 'ocr_failed:2')
            ->and(in_array('ocr_failed:3', $read->meta['gaps'], true))->toBe($missingRaster)
            ->and($read->parts[2]['proved_blank'] ?? false)->toBe(! $missingRaster)
            ->and($read->parts[1]['geometry']['words'])->toHaveCount(2)
            ->and(array_column($read->parts[0]['blocks'], 'text'))->toBe(['NATIVE', 'ROW', 'VALUE', '305'])
            ->and(array_column($read->parts[1]['blocks'], 'text'))->toBe(['BASE 410'])
            ->and(PreparedIrBytes::restore($read, hash('sha256', $text)))->toBeNull()
            ->and((new FlowEstimateParser)->parse($read))->toBe(['items' => [], 'issues' => 1]);
    });
})->with([false, true]);

test('в пробелах IR нет текста сбоя, пропуск координат сохраняет соседние страницы', function (): void {
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\nABC\n[page:2]\n\n", 'pdf', meta: [
        'page_geometry' => [['page' => 1, 'rotation' => 0, 'source' => 'native', 'width' => 300, 'height' => 300, 'words' => [[0, 3, 20, 20, 60, 40]], 'unmapped' => 0]],
        'prepare_pages' => [new PreparePage(1, PageTextStatus::NativeText), new PreparePage(2, PageTextStatus::Failed, 'private path /tmp/sample')],
    ]);
    expect($ir->parts[0]['geometry']['words'])->toHaveCount(1)
        ->and($ir->meta['gaps'])->toContain('missing_geometry:1', 'failed:2', 'ocr_incomplete')
        ->and($ir->toCanonicalJson())->not->toContain('private path');
});

test('лимиты и аварийное завершение сохраняют исходную ошибку', function (?string $reason, int $exit): void {
    $failure = new ToolFailed('limited', $reason, $exit);
    expect(fn () => PdfPageTextReader::assertRecoverableOcrFailure($failure))->toThrow(ToolFailed::class, 'limited');
})->with([['page_timeout', 1], ['tool_output_limit', 1], [null, 137], [null, -9]]);
