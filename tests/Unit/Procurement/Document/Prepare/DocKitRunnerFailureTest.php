<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Support\Facades\Context;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessCore\ToolContext;

final readonly class DocKitFixture
{
    public string $dir;

    public string $input;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/dockit-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->input = $this->dir.'/estimate.pdf';
        file_put_contents($this->input, '%PDF-1.7');
    }

    public function binary(string $body, ?string $name = null): string
    {
        $path = $this->dir.'/'.($name ?? 'doc-kit-'.bin2hex(random_bytes(3)));
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0755);

        return $path;
    }

    public function __destruct()
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }
}

test('отсутствующий бинарь и исчезнувший входной файл возвращают типизированный отказ', function (): void {
    $fixture = new DocKitFixture;
    $runner = new DocKitRunner($fixture->dir.'/absent');
    expect($runner->prepareReferenceBundle($fixture->input))->toBe(DocKitFailure::Unavailable);

    $runner = new DocKitRunner($fixture->binary('echo ok'));
    expect($runner->prepareReferenceBundle($fixture->dir.'/gone.pdf'))->toBe(DocKitFailure::MissingInput);
});

test('зависший doc-kit возвращает Timeout вместо неперехваченного исключения', function (): void {
    $fixture = new DocKitFixture;
    $runner = new DocKitRunner($fixture->binary('exec sleep 5'), timeoutSeconds: 0.3);

    expect($runner->prepareReferenceBundle($fixture->input))->toBe(DocKitFailure::Timeout);
});

test('doc-kit получает остаток бюджета и отбрасывает частичный вывод', function (int $exit, DocKitFailure $expected): void {
    $fixture = new DocKitFixture;
    $binary = $fixture->binary('[ "$DOC_KIT_PDF_TIMEOUT_MS" -gt 0 ] && [ "$DOC_KIT_PDF_TIMEOUT_MS" -le 3000 ] || exit 1; echo partial; exit '.$exit);
    expect((new DocKitRunner($binary, timeoutSeconds: 3))->prepareReferenceBundle($fixture->input))->toBe($expected);
})->with([[20, DocKitFailure::Timeout], [21, DocKitFailure::Timeout], [4, DocKitFailure::MalformedOutput], [127, DocKitFailure::Unavailable]]);

test('неподтверждённая остановка Poppler не разрешает очистку рабочего каталога', function (): void {
    $fixture = new DocKitFixture;
    $runner = new DocKitRunner($fixture->binary('exit 22'));
    $root = PipelineTemporaryFile::createDirectory('pdf_proof_');
    $previous = config('documents.temporary_directory');
    try {
        config(['documents.temporary_directory' => $root]);
        expect(fn () => $runner->prepareReferenceBundle($fixture->input))->toThrow(ToolCleanupUnconfirmed::class);
        $directories = glob($root.'/dockit_*');
        expect($directories)->toHaveCount(1)
            ->and(PrepareWorkspace::directoryHasActiveTools($directories[0]))->toBeTrue()
            ->and(glob($directories[0].'/tool-*.stopped'))->toBeEmpty()
            ->and(file_get_contents(glob($directories[0].'/tool-*.active')[0]))->toBe('unconfirmed');
    } finally {
        config(['documents.temporary_directory' => $previous]);
        PipelineTemporaryFile::deleteDirectory($root);
    }
});

test('inspect сохраняет рекомендации для таблицы', function (): void {
    $runner = new DocKitRunner;
    $file = resource_path('corpus/estimates/samples/EST-XLSX-GRID-001.xlsx');
    $binary = $runner->binary();
    if ($binary === null) {
        expect($runner->excelPrepare($file, 'xlsx'))->toBe(DocKitFailure::Unavailable);

        return;
    }

    $inspect = new Process([$binary, 'inspect', $file]);
    $report = json_decode($inspect->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($report);
    expect($report['format'])->toBe('xlsx')
        ->and($report['recommended_track'])->toBe('track_2a_hybrid_excel');
});

test('битый документ и мусорный вывод различаются по типу отказа', function (): void {
    $fixture = new DocKitFixture;
    $crashing = new DocKitRunner($fixture->binary('echo "pdftotext failed: Syntax Error" >&2; exit 1'));
    expect($crashing->prepareReferenceBundle($fixture->input))->toBe(DocKitFailure::ExitFailure)
        ->and($crashing->excelPrepare($fixture->input, 'xlsx'))->toBe(DocKitFailure::ExitFailure);

    $blank = new DocKitRunner($fixture->binary('printf "\n"'));
    expect($blank->prepareReferenceBundle($fixture->input))->toBe(DocKitFailure::MalformedOutput);

    $rejected = new DocKitRunner($fixture->binary('echo "partial"; exit 2'));
    expect($rejected->prepareReferenceBundle($fixture->input))->toBe(DocKitFailure::ExitFailure);
});

test('ExecutionContext прерывания LeaseLost и SliceExhausted пробрасываются из DocKitRunner и не маскируются', function (): void {
    $fixture = new DocKitFixture;
    $binary = $fixture->binary('exec sleep 5');
    $runner = new DocKitRunner($binary, timeoutSeconds: 10.0);

    expect(fn () => $runner->prepareReferenceBundle($fixture->input, execution: ToolContext::make(true)))
        ->toThrow(LeaseLost::class);

    $ctx = ToolContext::make(false);
    $sliceClock = new class implements ProcessClock
    {
        private int $calls = 0;

        public function dbNow(): DbInstant
        {
            return new DbInstant(new DateTimeImmutable);
        }

        public function monotonicNs(): int
        {
            return (++$this->calls >= 2) ? 5_000_000_000 : 1_000_000;
        }

        public function sleep(Duration $duration): void {}
    };
    $keeper = new class implements LeaseKeeper
    {
        public function heartbeat(ExecutionLease $lease): LeaseRenewal
        {
            return LeaseRenewal::renewed(new DbInstant(new DateTimeImmutable('+360 seconds')));
        }

        public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
        {
            throw new LogicException('Not used');
        }
    };
    $sliceCtx = new ExecutionContext($ctx->lease(), $keeper, $sliceClock, Duration::seconds(1), Duration::seconds(360), new Duration(100), Duration::seconds(30), Duration::seconds(30));

    expect(fn () => $runner->prepareReferenceBundle($fixture->input, execution: $sliceCtx))
        ->toThrow(SliceExhausted::class);
});

test('prepare-reference передаёт точный лимит и отклоняет лишний байт даже для UTF-8', function (): void {
    $fixture = new DocKitFixture;
    $args = new DocKitRunner($fixture->binary('printf "%s" "$4"'));
    expect($args->prepareReferenceBundle($fixture->input, maxBytes: 13))->toBe('13');

    $runner = new DocKitRunner($fixture->binary('printf "Яя"'));
    expect($runner->prepareReferenceBundle($fixture->input, maxBytes: 4))->toBe('Яя')
        ->and($runner->prepareReferenceBundle($fixture->input, maxBytes: 3))->toBe(DocKitFailure::MalformedOutput);
});

test('DocKitRunner передаёт --trace-id в конец аргументов только поддерживаемому бинарю и пропускает legacy/пустой Context', function (): void {
    $fixture = new DocKitFixture;
    $hadContext = Context::has('trace_id');
    $prevContext = $hadContext ? Context::get('trace_id') : null;

    $echo = 'IFS="|"; printf "%s" "$*"';
    $estimatesKitPath = $fixture->binary($echo, 'agelto-estimates-kit');
    $legacyEcho = $fixture->binary($echo);
    $args = 'prepare-reference|'.realpath($fixture->input).'|--max-bytes|256';

    try {
        Context::forget('trace_id');
        Context::add('trace_id', '01234567-89AB-CDEF-0123-456789ABCDEF');

        $kitRunner = new DocKitRunner($estimatesKitPath);
        expect($kitRunner->prepareReferenceBundle($fixture->input, maxBytes: 256))
            ->toBe($args.'|--trace-id|0123456789abcdef0123456789abcdef');

        $explicitRunner = new DocKitRunner($legacyEcho, supportsTraceIdArg: true);
        expect($explicitRunner->prepareReferenceBundle($fixture->input, maxBytes: 256, traceId: 'FEDCBA9876543210FEDCBA9876543210'))
            ->toBe($args.'|--trace-id|fedcba9876543210fedcba9876543210');

        $legacyRunner = new DocKitRunner($legacyEcho);
        $disabledRunner = new DocKitRunner($estimatesKitPath, supportsTraceIdArg: false);
        expect($legacyRunner->prepareReferenceBundle($fixture->input, maxBytes: 256))->toBe($args)
            ->and($disabledRunner->prepareReferenceBundle($fixture->input, maxBytes: 256))->toBe($args);

        Context::forget('trace_id');
        expect($kitRunner->prepareReferenceBundle($fixture->input, maxBytes: 256))->toBe($args);
    } finally {
        Context::forget('trace_id');
        if ($hadContext) {
            Context::add('trace_id', $prevContext);
        }
    }
});

test('excelPrepare читает --output при exit 0/2/3 и отклоняет exit 1 или сломанный JSON', function (): void {
    $fixture = new DocKitFixture;
    $writeOut = <<<'SH'
out=""
trace=""
prev=""
for a in "$@"; do
  if [ "$prev" = "--output" ]; then out="$a"; fi
  if [ "$prev" = "--trace-id" ]; then trace="$a"; fi
  prev="$a"
done
SH;

    $okBinary = $fixture->binary($writeOut."\n".<<<'SH'
printf '%s' '{"ok":true,"text":"## SHEET: S1\n1\tA","sheets":1,"rows":1,"hidden_structured_sheets":[],"workbook_manifest":{"visible_sheets":[],"candidate_row_candidates":{"total_candidate_rows":0}},"trace":"'"$trace"'"}' > "$out"
exit 0
SH
    );
    $okRunner = new DocKitRunner($okBinary, supportsTraceIdArg: true);
    $ok = $okRunner->excelPrepare($fixture->input, 'xlsx', filterRules: ['exact_ci' => ['RV_DATA']], traceId: '0123456789abcdef0123456789abcdef');
    Assert::assertIsArray($ok);
    expect($ok['ok'])->toBeTrue()
        ->and($ok['text'])->toBe("## SHEET: S1\n1\tA")
        ->and($ok['sheets'])->toBe(1)
        ->and($ok['trace'])->toBe('0123456789abcdef0123456789abcdef');

    $secBinary = $fixture->binary($writeOut."\n".<<<'SH'
printf '%s' '{"ok":false,"kind":"security","code":"zip_xxe","message":"DOCTYPE forbidden","all_non_empty_sheets_service":false}' > "$out"
exit 2
SH
    );
    $sec = (new DocKitRunner($secBinary))->excelPrepare($fixture->input, 'xlsx');
    Assert::assertIsArray($sec);
    expect($sec['ok'])->toBeFalse()
        ->and($sec['kind'])->toBe('security');

    $limitBinary = $fixture->binary($writeOut."\n".<<<'SH'
printf '%s' '{"ok":false,"kind":"limit","code":"max_rows","message":"limit reached","all_non_empty_sheets_service":true}' > "$out"
exit 3
SH
    );
    $limit = (new DocKitRunner($limitBinary))->excelPrepare($fixture->input, 'xlsb');
    Assert::assertIsArray($limit);
    expect($limit['ok'])->toBeFalse()
        ->and($limit['kind'])->toBe('limit')
        ->and($limit['all_non_empty_sheets_service'])->toBeTrue();

    foreach ([['not json', 0], ['[1,2]', 0], ['broken', 2]] as [$invalid, $exit]) {
        $binary = $fixture->binary($writeOut."\n".'echo "'.$invalid.'" > "$out"; exit '.$exit);
        expect((new DocKitRunner($binary))->excelPrepare($fixture->input, 'xlsx'))->toBe(DocKitFailure::MalformedOutput);
    }

    $crashBinary = $fixture->binary('exit 1');
    expect((new DocKitRunner($crashBinary))->excelPrepare($fixture->input, 'xlsx'))->toBe(DocKitFailure::ExitFailure);

    $missingOutBinary = $fixture->binary('exit 0');
    expect((new DocKitRunner($missingOutBinary))->excelPrepare($fixture->input, 'xlsx'))->toBe(DocKitFailure::MalformedOutput);
});
