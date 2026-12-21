<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\PreparationResult;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Prepare\LibreOfficeRetryPolicy;
use App\Services\Procurement\Prepare\Strategies\WordStrategy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessCore\FakePrepareTools;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\ProcessCore\ToolContext;

beforeEach(fn () => StoredDocumentFixtures::reset());

afterEach(fn () => FakePrepareTools::cleanup());

test('бинарный OLE2 reproducer и RTF-as-.doc конвертируются в PDF под полной песочницей', function (string $fixture, string $expectedText): void {
    $dir = PipelineTemporaryFile::createDirectory('h2b_doc_');
    try {
        $source = $dir.'/source.doc';
        copy(base_path('tests/Fixtures/Documents/Prepare/'.$fixture), $source);
        $ctx = ToolContext::make();

        $pdf = app(LibreOfficeConverter::class)->toPdf($source, $dir, execution: $ctx);
        expect(is_file($pdf))->toBeTrue()
            ->and(file_get_contents($pdf, false, null, 0, 4))->toBe('%PDF');

        $result = app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, $ctx, Monotonic::seconds() + 45);
        expect($result['page_count'])->toBeGreaterThan(0)
            ->and($result['text'])->toContain('[page:1]', $expectedText)
            ->and(glob($dir.'/*.active'))->toBe([]);
    } finally {
        PipelineTemporaryFile::deleteDirectory($dir);
    }
})->with([
    'OLE2 libswlo Signal 11 reproducer' => ['reproducer-table-header.doc', 'Test body text'],
    'RTF-as-.doc с кириллицей' => ['rtf-as-doc.doc', 'Тестовый документ сметы'],
]);

test('libreoffice_export.py устраняет Signal 11 при выходе и на ошибке save_as после инициализации libmergedlo', function (): void {
    $kit = '/usr/lib/libreoffice/program/libmergedlo.so';
    expect(is_file($kit))->toBeTrue();

    $dir = PipelineTemporaryFile::createDirectory('h2b_sig11_');
    try {
        $source = $dir.'/reproducer.doc';
        copy(base_path('tests/Fixtures/Documents/Prepare/reproducer-table-header.doc'), $source);

        $exporterCode = (string) file_get_contents(app_path('Services/Procurement/Prepare/Tools/libreoffice_export.py'));
        $withoutOsExit = $dir.'/no_os_exit.py';
        file_put_contents($withoutOsExit, str_replace('os._exit(0)', 'pass', $exporterCode));

        $env = [
            'PATH' => (string) getenv('PATH'),
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
            'TMPDIR' => $dir,
            'HOME' => $dir,
            'XDG_CONFIG_HOME' => $dir.'/.config',
            'XDG_CACHE_HOME' => $dir.'/.cache',
            'SAL_USE_VCLPLUGIN' => 'svp',
            'OMP_THREAD_LIMIT' => '1',
        ];

        $baseline = new Process(['python3', $withoutOsExit, $kit, $source, $dir.'/baseline.pdf', 'pdf'], $dir, $env);
        $baseline->setTimeout(30);
        try {
            $baseline->run();
            $baselineFailedWithSig11 = str_contains($baseline->getErrorOutput(), 'Signal 11');
        } catch (Throwable) {
            $baselineFailedWithSig11 = str_contains($baseline->getErrorOutput(), 'Signal 11');
        }
        expect($baselineFailedWithSig11)->toBeTrue();

        $fixed = new Process(['python3', app_path('Services/Procurement/Prepare/Tools/libreoffice_export.py'), $kit, $source, $dir.'/fixed.pdf', 'pdf'], $dir, $env);
        $fixed->setTimeout(30);
        $fixed->run();
        expect($fixed->getExitCode())->toBe(0)
            ->and(is_file($dir.'/fixed.pdf'))->toBeTrue()
            ->and(file_get_contents($dir.'/fixed.pdf', false, null, 0, 4))->toBe('%PDF')
            ->and($fixed->getErrorOutput())->not->toContain('Signal 11');

        // Ошибка save_as после загрузки reproducer-документа не должна превращаться в Signal 11.
        file_put_contents($dir.'/not-a-dir', 'block');
        $failedExport = new Process(['python3', app_path('Services/Procurement/Prepare/Tools/libreoffice_export.py'), $kit, $source, $dir.'/not-a-dir/out.pdf', 'pdf'], $dir, $env);
        $failedExport->setTimeout(30);
        $failedExport->run();
        expect($failedExport->getExitCode())->toBe(1)
            ->and($failedExport->getErrorOutput())->not->toContain('Signal 11')
            ->and(trim($failedExport->getErrorOutput()))->not->toBe('');
    } finally {
        PipelineTemporaryFile::deleteDirectory($dir);
    }
});

test('имитация Signal 11 корректно обрабатывается WordStrategy и LibreOfficeRetryPolicy без маркеров', function (int $exitCode): void {
    $now = new DbInstant(new DateTimeImmutable('2026-01-01T00:00:00Z'));
    $failure = new ToolFailed('Fatal exception: Signal 11', null, $exitCode, 'libreoffice');

    expect(LibreOfficeRetryPolicy::diagnostic($failure))->toBe('process_crash');
    foreach ([30, 120, 600] as $previous => $delay) {
        $deferred = LibreOfficeRetryPolicy::outcome($failure, $previous, $now);
        expect($deferred)->toBeInstanceOf(StageDeferred::class)
            ->and($deferred->reason)->toBe(DeferralReason::ConverterUnavailable)
            ->and($deferred->retryAt->value->getTimestamp() - $now->value->getTimestamp())->toBe($delay);
    }
    $blocked = LibreOfficeRetryPolicy::outcome($failure, 3, $now);
    expect($blocked)->toBeInstanceOf(StageBlocked::class)
        ->and($blocked->reason)->toBe(BlockedReason::DeferralLimit);

    $tools = FakePrepareTools::instance();
    $tools->configure(key: 'soffice_bin', code: 'import sys; sys.stderr.write("Fatal exception: Signal 11\n"); sys.exit(139)');
    $disk = Storage::fake((string) config('documents.disk'));
    $bytes = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\x00", 64);
    $disk->put('documents/broken.doc', $bytes);

    $document = Document::factory()->create(['status' => DocumentStatus::Downloaded]);
    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'disk' => (string) config('documents.disk'),
        'extension' => 'doc',
        'storage_path' => 'documents/broken.doc',
        'content_hash' => hash('sha256', $bytes),
        'size_bytes' => strlen($bytes),
    ]);

    expect(app(WordStrategy::class)->process($document, $version))->toBe(PreparationResult::Unprocessable)
        ->and($document->refresh()->unprocessable_reason)->toBe(UnprocessableReason::ConversionFailed);
})->with([
    'negative signal -11' => [-11],
    'shell signal 139' => [139],
]);

test('песочница изолирует XDG_*/SAL_USE_VCLPLUGIN внутри workspace и по-прежнему блокирует /tmp и сеть', function (): void {
    $previousConfig = getenv('XDG_CONFIG_HOME');
    $previousCache = getenv('XDG_CACHE_HOME');
    putenv('XDG_CONFIG_HOME=/var/www/.config');
    putenv('XDG_CACHE_HOME=/var/www/.cache');

    $tools = new BoundedToolProcess;
    try {
        $probe = <<<'PY'
import json, os, socket
from pathlib import Path

tmp_blocked = False
try:
    Path('/tmp/agelto_h2b_should_fail').write_text('x')
except PermissionError:
    tmp_blocked = True

net_blocked = False
try:
    socket.socket(socket.AF_INET, socket.SOCK_STREAM).close()
except PermissionError:
    net_blocked = True

print(json.dumps({
    'cwd': os.getcwd(),
    'HOME': os.environ.get('HOME'),
    'TMPDIR': os.environ.get('TMPDIR'),
    'XDG_CONFIG_HOME': os.environ.get('XDG_CONFIG_HOME'),
    'XDG_CACHE_HOME': os.environ.get('XDG_CACHE_HOME'),
    'SAL_USE_VCLPLUGIN': os.environ.get('SAL_USE_VCLPLUGIN'),
    'tmp_blocked': tmp_blocked,
    'net_blocked': net_blocked,
}))
PY;
        $raw = $tools->inWorkspace('h2b_env_', static fn (string $dir): string => $tools->run(
            command: ['python3', '-c', $probe],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 15,
        ));
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        expect($data['HOME'])->toBe($data['cwd'])
            ->and($data['TMPDIR'])->toBe($data['cwd'])
            ->and($data['XDG_CONFIG_HOME'])->toBe($data['cwd'].'/.config')
            ->and($data['XDG_CACHE_HOME'])->toBe($data['cwd'].'/.cache')
            ->and($data['SAL_USE_VCLPLUGIN'])->toBe('svp')
            ->and($data['tmp_blocked'])->toBeTrue()
            ->and($data['net_blocked'])->toBeTrue();
    } finally {
        putenv($previousConfig === false ? 'XDG_CONFIG_HOME' : 'XDG_CONFIG_HOME='.$previousConfig);
        putenv($previousCache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME='.$previousCache);
    }
});

test('параллельная конвертация двух .doc в раздельных workspace не сталкивается на профиле', function (): void {
    $supervisor = app_path('Services/Procurement/Prepare/Tools/tool_supervisor.py');
    $exporterSrc = app_path('Services/Procurement/Prepare/Tools/libreoffice_export.py');
    $kit = '/usr/lib/libreoffice/program/libmergedlo.so';
    $root = PipelineTemporaryFile::createDirectory('h2b_parallel_');

    try {
        $jobs = [];
        foreach ([['w1', 'reproducer-table-header.doc'], ['w2', 'rtf-as-doc.doc']] as [$name, $fixture]) {
            $ws = $root.'/'.$name;
            $ctl = $root.'/'.$name.'_ctl';
            mkdir($ws, 0700, true);
            mkdir($ctl, 0700, true);
            $src = $ws.'/source.doc';
            $dst = $ws.'/source.pdf';
            $exp = $ws.'/libreoffice_export.py';
            copy(base_path('tests/Fixtures/Documents/Prepare/'.$fixture), $src);
            copy($exporterSrc, $exp);

            $receipt = $ctl.'/receipt';
            $process = new Process(
                [
                    'python3', $supervisor, $receipt, '30', '1073741824', '2147483648', '200',
                    "--input-file={$src}",
                    'python3', $exp, $kit, $src, $dst, 'pdf',
                ],
                $ws,
                [
                    'PATH' => (string) getenv('PATH'),
                    'LANG' => 'C.UTF-8',
                    'LC_ALL' => 'C.UTF-8',
                    'TMPDIR' => $ws,
                    'HOME' => $ws,
                    'OMP_THREAD_LIMIT' => '1',
                ],
            );
            $process->setTimeout(40);
            $process->start();
            $jobs[] = [$process, $receipt, $dst, $ws];
        }

        foreach ($jobs as [$process, $receipt, $dst, $ws]) {
            $process->wait();
            $payload = json_decode((string) file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
            expect($payload['stopped'])->toBeTrue()
                ->and($payload['exit'])->toBe(0)
                ->and($payload['reason'])->toBeNull()
                ->and(is_file($dst))->toBeTrue()
                ->and(file_get_contents($dst, false, null, 0, 4))->toBe('%PDF')
                ->and(glob($ws.'/*.active'))->toBe([]);
        }
    } finally {
        PipelineTemporaryFile::deleteDirectory($root);
    }
});
