<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Tests\Support\ProcessCore\ToolContext;

test('сводная смета из RTF через LibreOffice и Poppler воспроизводится после удаления рабочего каталога', function (): void {
    $edges = [530, 1820, 4780, 5760, 6740, 7720, 8700, 9700];
    $rows = [
        ['№ п/п', 'Номера сметных расчетов и смет', 'Наименование глав, объектов, работ и затрат', 'Сметная стоимость, тыс. руб.', '', '', '', 'Общая сметная стоимость, тыс. руб.'],
        ['', '', '', 'строительных работ', 'монтажных работ', 'оборудования', 'прочих затрат', ''],
        range(1, 8),
        ['', '', 'Глава 1. Территория', '', '', '', '', ''],
        ['1', 'ЛС 01-01', 'Подготовка основания', '15,42', '', '', '', '15,42'],
        ['2', 'ЛС 01-02', 'Установка арматуры и креплений перекрытия', '7,33', '2,50', '', '', '9,83'],
        ['', '', 'Итого по главе 1', '22,75', '2,50', '', '', '25,25'],
        ['3', 'ЛС 02-01', 'Устройство дорог', '7,32', '', '', '', '7,32'],
    ];
    $rtf = '{\rtf1\ansi\ansicpg1251\deff0{\fonttbl{\f0 Arial;}}\f0\fs16 ';
    foreach ($rows as $row) {
        $rtf .= '\trowd\trgaph42\cellx'.implode('\cellx', $edges);
        foreach ($row as $value) {
            $rtf .= '\pard\intbl\qc\fs16 '.$value.'\cell ';
        }
        $rtf .= '\row ';
    }
    $bytes = mb_convert_encoding($rtf.'}', 'Windows-1251', 'UTF-8');
    $dir = PipelineTemporaryFile::createDirectory('summary_');
    try {
        $source = $dir.'/summary.rtf';
        file_put_contents($source, preg_replace_callback('/[\x80-\xFF]/', static fn ($m) => "\\'".bin2hex($m[0]), $bytes));
        $ctx = ToolContext::make();
        $pdf = app(LibreOfficeConverter::class)->toPdf($source, $dir, execution: $ctx);
        $result = app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, $ctx, Monotonic::seconds() + 45);
        expect($result['page_count'])->toBe(1)->and($result['page_geometry'])->toHaveCount(1);
        $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $result['text'], 'rtf', meta: ['page_geometry' => $result['page_geometry']]);
        $local = new LocalDocumentReview;
        $review = $local->review($ir);
        expect($local->file($source))->toBe($review);
        $bytes = $ir->toCanonicalJson();
    } finally {
        PipelineTemporaryFile::deleteDirectory($dir);
    }
    $decoded = DocumentIrEnvelope::fromDecoded(json_decode($bytes, true, flags: JSON_THROW_ON_ERROR),
        $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt);
    $items = (new FlowEstimateParser)->parse($decoded)['items'];
    expect(is_dir($dir))->toBeFalse()
        ->and(array_column($items, 'name'))->toBe(['Подготовка основания', 'Установка арматуры и креплений перекрытия', 'Устройство дорог'])
        ->and(array_column($items, 'total_price_curr'))->toBe(['15.42', '9.83', '7.32'])
        ->and(array_column($items, 'source_position_number'))->toBe(['1', '2', '3'])
        ->and($review['positions'])->toBe(3)
        ->and($review['status'])->toBe('review')
        ->and((new LocalDocumentReview)->review($decoded))->toBe($review);
});
