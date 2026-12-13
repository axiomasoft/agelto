<?php

declare(strict_types=1);

use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\PdfPageTextReader;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Tests\Support\ProcessCore\FakePrepareTools;
use Tests\Support\ProcessCore\ToolContext;

pest()->group('pdf-preparation-coverage');

beforeEach(function (): void {
    $this->workspace = PipelineTemporaryFile::createDirectory('text_pages_');
    $this->pdf = $this->workspace.'/input.pdf';
    file_put_contents($this->pdf, '%PDF-1.4');
    $this->tools = FakePrepareTools::instance();
    $this->reader = new PdfPageTextReader(new BoundedToolProcess, app(PreparePolicy::class), $this->workspace,
        ToolContext::make(), Monotonic::seconds() + 15);
});

afterEach(function (): void {
    FakePrepareTools::cleanup();
    PipelineTemporaryFile::deleteDirectory($this->workspace);
});

test('границы порций сохраняют пустые страницы и разрезанный UTF-8 без повторов', function (bool $trailing): void {
    $this->tools->configure('pdftotext_bin', <<<'PY'
assert "-f" not in args
sys.stdout.buffer.write(b"\f" + b"x" * 65534 + b"\f\f" + b"y" * 65534 + "Я\n".encode() + (b"\f" if data["end"] else b""))
PY, ['end' => $trailing]);

    expect($this->reader->read($this->pdf, 4))->toBe(['', str_repeat('x', 65534), '', str_repeat('y', 65534)."Я\n"])
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(1)
        ->and(glob($this->workspace.'/*.active'))->toBe([]);
})->with([true, false]);

test('неверное число страниц вызывает повтор с точными границами и очисткой всех разделителей', function (string $batch): void {
    $this->tools->configure('pdftotext_bin', <<<'PY'
if "-f" in args:
    page = args[args.index("-f") + 1]
    assert args[args.index("-l") + 1] == page
    sys.stdout.write("стр\f" + page + "\f\f" if page == "1" else "")
else:
    sys.stdout.write(data["batch"])
PY, ['batch' => $batch]);

    expect($this->reader->read($this->pdf, 2))->toBe(['стр1', ''])
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(3);
})->with(['недостаточно' => "a\f", 'лишняя пустая' => "a\fb\f\f", 'лишняя с текстом' => "a\fb\fc"]);

test('суммарный лимит повтора считает удалённые разделители и не запускает лишнюю страницу', function (): void {
    config(['documents.prepare.artifact_bytes' => 100]);
    $reader = new PdfPageTextReader(new BoundedToolProcess, app(PreparePolicy::class), $this->workspace, null, Monotonic::seconds() + 15);
    $this->tools->configure('pdftotext_bin', 'sys.stdout.write("\f" * 100 if "-f" in args else "x")');

    expect(fn () => $reader->read($this->pdf, 2))->toThrow(ToolFailed::class, 'tool_output_limit')
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(2)
        ->and(glob($this->workspace.'/*.active'))->toBe([]);
});

test('повтор склеивает части одной страницы без потери граничных байтов', function (): void {
    $this->tools->configure('pdftotext_bin', <<<'PY'
if "-f" not in args:
    sys.stdout.write("x")
elif args[args.index("-f") + 1] == "1":
    sys.stdout.buffer.write(b"y" * 65535 + b"\f\f" + "Я\n\f".encode())
else:
    sys.stdout.write("0\f")
PY);

    expect($this->reader->read($this->pdf, 2))->toBe([str_repeat('y', 65535)."Я\n", '0'])
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(3);
});

test('ошибка после вывода текста прерывает повтор до следующей страницы и снимает маркер', function (): void {
    $this->tools->configure('pdftotext_bin', <<<'PY'
sys.stdout.buffer.write(b"y" * 65536 + b"\f")
if "-f" in args:
    sys.exit(1)
PY);

    expect(fn () => $this->reader->read($this->pdf, 2))->toThrow(ToolFailed::class, 'page_ocr_error')
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(2)
        ->and(glob($this->workspace.'/*.active'))->toBe([]);
});

test('постраничное чтение четырёх МиБ текста не держит в памяти вторую полную копию вывода', function (): void {
    $this->tools->configure('pdftotext_bin', 'sys.stdout.buffer.write((b"x" * 65535 + b"\f") * 64)');
    memory_reset_peak_usage();
    $baseline = memory_get_usage();
    $pages = $this->reader->read($this->pdf, 64);
    $growth = memory_get_peak_usage() - $baseline;

    expect($pages)->toHaveCount(64)
        ->and(array_unique(array_map(strlen(...), $pages)))->toBe([65535])
        ->and($growth)->toBeLessThan(7 * 1024 * 1024)
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(1);
});

test('превышение остатка лимита на второй странице повтора прерывает чтение', function (): void {
    config(['documents.prepare.artifact_bytes' => 100]);
    $reader = new PdfPageTextReader(new BoundedToolProcess, app(PreparePolicy::class), $this->workspace, null, Monotonic::seconds() + 15);
    $this->tools->configure('pdftotext_bin', <<<'PY'
if "-f" not in args:
    sys.stdout.write("x")
elif args[args.index("-f") + 1] == "1":
    sys.stdout.write("a" * 59 + "\f")
else:
    sys.stdout.write("b" * 40 + "\f")
PY);

    $caught = null;
    try {
        $reader->read($this->pdf, 2);
    } catch (ToolFailed $exception) {
        $caught = $exception;
    }

    expect($caught?->reason)->toBe('tool_output_limit')
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(3)
        ->and(glob($this->workspace.'/*.active'))->toBe([]);
});

test('превышение лимита на общем чтении не запускает постраничный повтор', function (): void {
    config(['documents.prepare.artifact_bytes' => 100]);
    $reader = new PdfPageTextReader(new BoundedToolProcess, app(PreparePolicy::class), $this->workspace, null, Monotonic::seconds() + 15);
    $this->tools->configure('pdftotext_bin', 'sys.stdout.write("a" * 101)');

    $caught = null;
    try {
        $reader->read($this->pdf, 2);
    } catch (ToolFailed $exception) {
        $caught = $exception;
    }

    expect($caught?->reason)->toBe('tool_output_limit')
        ->and($this->tools->calls('pdftotext_bin'))->toHaveCount(1)
        ->and(glob($this->workspace.'/*.active'))->toBe([]);
});
