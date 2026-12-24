<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Prepare\DocxStructure;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\OcrConverter;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Prepare\Tools\PdfBatchArtifact;
use App\Services\Procurement\Prepare\Tools\PdfPageGeometry;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Prepare\Tools\SpreadsheetSheetHeaderReader;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use Tests\Support\ProcessCore\ToolContext;

function extractCorpusDocument(string $path, string $format, string $dir, array &$result): array
{
    $ctx = ToolContext::make();
    $deadline = hrtime(true) / 1e9 + 230;
    if (in_array($format, ['xls', 'xlsx'], true)) {
        $renderer = app(TextGridRenderer::class);
        $headers = $format === 'xlsx'
            ? app(SpreadsheetSheetHeaderReader::class)->listXlsxSheetHeaders($path)
            : $renderer->listXlsSheetHeaders($path, execution: $ctx);
        $result['sheets_expected'] = $headers === null ? null : count($headers);
        $result['hidden'] = $headers === null ? null : count(array_filter($headers, static fn ($sheet) => $sheet['state'] !== 'visible'));
        $rendered = $renderer->render($path, $format, execution: $ctx, allowRust: false);
        if (! $rendered) {
            throw new UnexpectedValueException('grid_unavailable');
        }
        $manifest = $rendered['workbook_manifest'];
        $sourceSheets = $manifest['source_sheets'] ?? [];
        $result['inventory'] = count($sourceSheets);
        $result['additional_sheets_with_values'] = count(array_filter($sourceSheets, static fn ($sheet) => $sheet['extra'] !== []));
        $result['extra'] = array_sum(array_map('count', array_column($sourceSheets, 'extra')));
        $result['formulas'] = array_sum(array_map('count', array_column($sourceSheets, 'formulas')));
        if (array_any($sourceSheets, static fn ($sheet) => $sheet['truncated'])) {
            $result['gaps'][] = 'sheet_limit';
        }
        $result['sheets'] = $rendered['sheets'];
        $result['grid_rows'] = $rendered['rows'];
        $result['merges'] = array_sum(array_map('count', $manifest['grid_merges']));
        if ($headers === null || array_column($headers, 'name') !== array_column($sourceSheets, 'name') || array_column($headers, 'state') !== array_column($sourceSheets, 'state')) {
            $result['gaps'][] = 'sheet_inventory';
        }

        return [RepresentationKind::TextGrid, $rendered['text'], ['workbook_manifest' => $manifest]];
    }

    if (in_array($format, ['gsfx', 'gge'], true)) {
        $parsed = app(NativeEstimateParser::class)->parseLocal($path, $format, execution: $ctx);
        $result['entries'] = count($parsed['entries']);
        $result['native_positions'] = $parsed['positions'];

        $meta = $parsed['meta'];
        $meta['has_attachments'] = array_any($parsed['entries'], static fn ($entry): bool => str_starts_with($entry->path, 'Attachments/'));
        if ($meta['has_attachments']) {
            $result['gaps'][] = 'attachments';
        }

        return [$parsed['kind'], $parsed['json'], $meta];
    }

    $geometry = [];
    if ($format === 'pdf') {
        $tools = app(PageBatchOcr::class);
        $count = $tools->pageCount($path, $dir, $ctx, $deadline);
        $result['pages_expected'] = $count;
        $pages = [];
        $stream = fopen('php://memory', 'w+b');
        $remaining = PdfPageGeometry::MAX_WORDS;
        try {
            for ($start = 0; $start < $count; $start += 4) {
                $batch = $tools->batch($path, $dir, new PrepareRange($start, min($start + 4, $count)), $ctx, $deadline);
                $blob = PdfBatchArtifact::encode($batch);
                fwrite($stream, $blob);
                PdfBatchArtifact::extract($stream, strlen($blob), $geometry, $remaining);
                array_push($pages, ...$batch->pages);
            }
            rewind($stream);
            $text = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    } else {
        $image = $format === 'jpg';
        if ($image) {
            $pdf = $dir.'/image.pdf';
            app(OcrConverter::class)->run($path, $pdf, $dir.'/sidecar.txt', requirePdfChainTail: false, execution: $ctx);
        } elseif (in_array($format, ['rtf', 'doc', 'docx'], true)) {
            $pdf = app(LibreOfficeConverter::class)->toPdf($path, $dir, execution: $ctx);
        } else {
            throw new UnexpectedValueException('unknown_format');
        }
        $read = app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, $ctx, $deadline, ! $image, $image ? PageTextStatus::OcrText : PageTextStatus::NativeText);
        $text = $read['text'];
        $pages = $read['pages'];
        $geometry = $read['page_geometry'] ?? [];
        $result['pages_expected'] = $read['page_count'];
    }
    if (in_array('qpdf_warning', array_column($pages, 'evidence'), true)) {
        $result['gaps'][] = 'qpdf_warning';
    }
    $result['pages'] = count($pages);
    $result['page_status'] = array_count_values(array_map(static fn ($p) => $p->status->value, $pages));
    $quality = isset($result['page_status']['ocr_text']) ? 'ocr_high' : 'native';
    if (array_column($pages, 'page') !== range(1, $result['pages_expected']) || array_any($pages, static fn ($p) => ! $p->status->covered())) {
        $result['gaps'][] = 'page_coverage';
        $quality = 'ocr_low';
    }

    $result['geometry_pages'] = count($geometry);
    if (count($geometry) !== count($pages)) {
        $result['gaps'][] = 'geometry_missing';
    }

    $meta = ['page_geometry' => $geometry, 'page_count' => $result['pages_expected'], 'ocr_quality' => $quality, 'prepare_pages' => $pages];
    if ($format === 'docx' && ! getenv('UNIVERSAL_BASELINE')) {
        $meta['docx_structure'] = DocxStructure::read($path);
    }

    return [RepresentationKind::Text, $text, $meta];
}
