<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Support\Files\PipelineTemporaryFile;
use Tests\Support\ProcessCore\ToolContext;
use Webmozart\Assert\Assert;

test('LibreOfficeKit завершает экспорт бинарного DOC с читаемым PDF', function (): void {
    $dir = PipelineTemporaryFile::createDirectory('lo_doc_');
    try {
        $source = $dir.'/source.doc';
        $archive = resource_path('corpus/estimates/sources/EST-DOC-LSR-001.doc.gz');
        file_put_contents($source, Assert::string(gzdecode(Assert::string(file_get_contents($archive)))));
        $ctx = ToolContext::make();
        $pdf = app(LibreOfficeConverter::class)->toPdf($source, $dir, execution: $ctx);
        $result = app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, $ctx, hrtime(true) / 1e9 + 45);

        expect($result['page_count'])->toBeGreaterThan(0)
            ->and($result['text'])->toContain('[page:1]')
            ->and(glob($dir.'/*.active'))->toBe([]);
    } finally {
        PipelineTemporaryFile::deleteDirectory($dir);
    }
});
