<?php

declare(strict_types=1);
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Prepare\Tools\PdfPageTextReader;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessCore\ToolContext;

pest()->group('pdf-preparation-coverage', 'execution-deadlines');
beforeEach(function (): void {
    $this->dir = storage_path('app/testing/tool-'.bin2hex(random_bytes(6)));
    mkdir($this->dir, 0700, true);
});
afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

test('реальный OCR сохраняет native и scanned текст, пустая skip страница exit0 остаётся unrecognized', function (): void {
    $tools = app(PageBatchOcr::class);
    $ctx = ToolContext::make();
    $source = resource_path('corpus/estimates/samples/EST-PDF-MIXED-001.pdf');
    $stagedSource = $this->dir.'/input.pdf';
    copy($source, $stagedSource);
    $workspace = $this->dir.'/work';
    mkdir($workspace, 0700);
    $deadline = hrtime(true) / 1e9 + 45;
    expect($tools->pageCount($stagedSource, $workspace, $ctx, $deadline))->toBe(3);
    $batch = $tools->batch($stagedSource, $workspace, new PrepareRange(0, 3), $ctx, $deadline);
    expect($batch->anchoredText)->toContain('[page:1]', 'NATIVE ANCHOR ONE', '[page:2]', 'SCANNED ANCHOR TWO', '[page:3]')
        ->and(array_map(fn ($p) => $p->status, $batch->pages))->toBe([PageTextStatus::NativeText, PageTextStatus::OcrText, PageTextStatus::ProvedBlank])
        ->and($batch->pages[2]->evidence)->toContain('raster_blank:')
        ->and(glob($workspace.'/*.active'))->toBe([])
        ->and(glob($workspace.'/*.sidecar'))->toBe([]);
});

test('исчерпание бюджета OCR не исключает цифровую страницу и доказанный пробел', function (): void {
    $tools = app(PageBatchOcr::class);
    $batch = $tools->batch(resource_path('corpus/estimates/samples/EST-PDF-MIXED-001.pdf'), $this->dir,
        new PrepareRange(0, 3, ocrBudget: 0), ToolContext::make(), hrtime(true) / 1e9 + 45);
    expect(array_map(fn ($p) => $p->status, $batch->pages))
        ->toBe([PageTextStatus::NativeText, PageTextStatus::NotAttempted, PageTextStatus::ProvedBlank])
        ->and($batch->anchoredText)->toContain('NATIVE ANCHOR ONE')->not->toContain('SCANNED ANCHOR TWO')
        ->and(glob($this->dir.'/*.sidecar'))->toBe([]);
});

test('stalled tool и TERM resistant descendants ограничены hard deadline, вся группа stopped и reaped', function (): void {
    $started = hrtime(true);
    $caught = null;
    try {
        (new BoundedToolProcess)->run(['python3', base_path('tests/Support/ProcessCore/tool-tree.py'), $this->dir], $this->dir, ToolContext::make(), hrtime(true) / 1e9 + .3);
    } catch (ToolFailed $exception) {
        $caught = $exception;
    }
    expect($caught)->toBeInstanceOf(ToolFailed::class)
        ->and($caught->reason)->toBe('page_timeout')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5)
        ->and(glob($this->dir.'/*.active'))->toBe([]);
    foreach (explode(' ', file_get_contents($this->dir.'/pids')) as $pid) {
        expect(posix_kill((int) $pid, 0))->toBeFalse();
    }
});

test('lease loss прерывает tool и подтверждает cleanup до возврата typed исключения', function (): void {
    // The lease is lost only once the tool has written its pids: on a loaded host the supervisor can be stopped
    // before python started, and then there is no process whose cleanup the test could check.
    $started = fn (): bool => str_contains((string) @file_get_contents($this->dir.'/pids'), ' ');
    expect(fn () => (new BoundedToolProcess)->run(['python3', base_path('tests/Support/ProcessCore/tool-tree.py'), $this->dir], $this->dir, ToolContext::make($started), hrtime(true) / 1e9 + 20))->toThrow(LeaseLost::class);
    expect(glob($this->dir.'/*.active'))->toBe([]);
    foreach (explode(' ', file_get_contents($this->dir.'/pids')) as $pid) {
        expect(posix_kill((int) $pid, 0))->toBeFalse();
    }
});

test('SIGKILL PHP worker оставляет independent wrapper который завершает orphan tool group и пишет cleanup receipt', function (): void {
    $worker = new Process(['php', base_path('tests/Support/ProcessCore/tool-worker.php'), $this->dir]);
    $worker->start();
    $end = hrtime(true) + 3_000_000_000;
    while (! is_file($this->dir.'/pids') && hrtime(true) < $end) {
        usleep(20000);
    }
    expect(is_file($this->dir.'/pids'))->toBeTrue();
    $worker->signal(SIGKILL);
    $worker->wait();
    // Worker death alone is not cleanup evidence: active marker remains and tmp cannot be released.
    expect(glob($this->dir.'/*.active'))->not->toBe([]);
    $end = hrtime(true) + 5_000_000_000;
    while (glob($this->dir.'/*.active') !== [] && hrtime(true) < $end) {
        usleep(20000);
    }
    expect(glob($this->dir.'/*.active'))->toBe([]);
    foreach (explode(' ', file_get_contents($this->dir.'/pids')) as $pid) {
        expect(posix_kill((int) $pid, 0))->toBeFalse();
    }
});

test('реальный tesseract timeout при exit0 не превращает skipped scanned page в пустую complete', function (): void {
    config()->set('documents.prepare.tesseract_timeout_seconds', 0);
    $tools = app(PageBatchOcr::class);
    $ctx = ToolContext::make();
    $batch = $tools->batch(resource_path('corpus/estimates/samples/EST-PDF-MIXED-001.pdf'), $this->dir, new PrepareRange(0, 3), $ctx, hrtime(true) / 1e9 + 45);
    expect($batch->pages[0]->status)->toBe(PageTextStatus::NativeText)
        ->and($batch->pages[1]->status)->toBe(PageTextStatus::Unrecognized)
        ->and($batch->anchoredText)->toContain('[page:1]', 'NATIVE ANCHOR ONE', '[page:2]', '[page:3]');
});

test('PdfTextExtractor проверяет пустые страницы через probeBlankPage и OCR-fallback на EST-PDF-MIXED-001.pdf', function (): void {
    $extractor = app(PdfTextExtractor::class);
    $ctx = ToolContext::make();
    $source = resource_path('corpus/estimates/samples/EST-PDF-MIXED-001.pdf');
    $deadline = hrtime(true) / 1e9 + 45;

    $extracted = $extractor->extractAnchoredPages($source, $this->dir, $ctx, $deadline);

    expect($extracted['page_count'])->toBe(3)
        ->and(array_map(static fn ($p): PageTextStatus => $p->status, $extracted['pages']))
        ->toBe([PageTextStatus::NativeText, PageTextStatus::OcrText, PageTextStatus::ProvedBlank])
        ->and($extracted['pages'][2]->evidence)->toContain('raster_blank:')
        ->and($extracted['text'])->toContain('[page:1]', 'NATIVE ANCHOR ONE', '[page:2]', 'SCANNED ANCHOR TWO', '[page:3]');
});

test('длинный текстовый слой не скрывает скриншот на той же странице', function (): void {
    // Add a native text header to the scanned second page via an incremental PDF revision.
    $pdf = file_get_contents(resource_path('corpus/estimates/samples/EST-PDF-MIXED-001.pdf'));
    expect(preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $previous))->toBe(1);
    $header = 'BT /F1 14 Tf 40 390 Td (NATIVE HEADER ONE) Tj 0 -18 Td (SECOND LINE) Tj 0 -18 Td (THIRD LINE) Tj 0 -18 Td (FOURTH LINE) Tj ET';
    $pageOffset = strlen($pdf);
    $pdf .= "5 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 420] /Resources << /Font << /F1 7 0 R >> /XObject << /I1 6 0 R >> >> /Contents [11 0 R 9 0 R] >>\nendobj\n";
    $streamOffset = strlen($pdf);
    $pdf .= "11 0 obj\n<< /Length ".strlen($header)." >>\nstream\n".$header."\nendstream\nendobj\n";
    $xref = strlen($pdf);
    $pdf .= sprintf("xref\n5 1\n%010d 00000 n \n11 1\n%010d 00000 n \n", $pageOffset, $streamOffset);
    $pdf .= "trailer\n<< /Size 12 /Root 1 0 R /Prev ".$previous[1]." >>\nstartxref\n".$xref."\n%%EOF\n";
    $path = $this->dir.'/mixed.pdf';
    file_put_contents($path, $pdf);
    $tools = app(PageBatchOcr::class);
    $deadline = hrtime(true) / 1e9 + 60;
    $limited = $tools->batch($path, $this->dir, new PrepareRange(1, 2, ocrBudget: 0), ToolContext::make(), $deadline);
    expect($limited->pages[0]->status)->toBe(PageTextStatus::NotAttempted)
        ->and($limited->anchoredText)->toContain('NATIVE HEADER ONE')->not->toContain('SCANNED ANCHOR TWO');
    $full = $tools->batch($path, $this->dir, new PrepareRange(1, 2), ToolContext::make(), $deadline);
    expect($full->anchoredText)->toContain('[page:2]', 'NATIVE HEADER ONE', 'SCANNED ANCHOR TWO')
        ->and($full->pages[0]->status)->toBe(PageTextStatus::OcrText);
    $converted = app(PdfTextExtractor::class)->extractAnchoredPages($path, $this->dir, ToolContext::make(), $deadline);
    expect($converted['pages'][1]->status)->toBe(PageTextStatus::OcrText)
        ->and($converted['text'])->toContain('NATIVE HEADER ONE', 'SCANNED ANCHOR TWO');
});

test('распознавание со сменой цифры в исходном слое не доказывает покрытие', function (): void {
    expect(PdfPageTextReader::preservesLayer('Цена 150', 'Цена 180 Текст из картинки'))->toBeFalse();
    expect(PdfPageTextReader::preservesLayer('Цена 150', 'Цена 150'))->toBeFalse();
});
