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
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use Illuminate\Support\Facades\Context;
use Tests\Support\ProcessCore\ToolContext;

/** Подменяет `agelto-doc-kit` shell-скриптом, чтобы детерминированно воспроизвести отказы. */
function makeFakeDocKitBinary(string $dir, string $body): string
{
    $path = $dir.'/doc-kit-'.bin2hex(random_bytes(3));
    file_put_contents($path, "#!/bin/sh\n{$body}\n");
    chmod($path, 0755);

    return $path;
}

beforeEach(function (): void {
    $this->docKitDir = sys_get_temp_dir().'/dockit-'.bin2hex(random_bytes(4));
    mkdir($this->docKitDir);
    $this->docKitInput = $this->docKitDir.'/estimate.pdf';
    file_put_contents($this->docKitInput, '%PDF-1.7');
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->docKitDir.'/*') ?: []);
    rmdir($this->docKitDir);
});

test('отсутствующий бинарь и исчезнувший входной файл возвращают типизированный отказ', function (): void {
    $runner = new DocKitRunner($this->docKitDir.'/absent');
    expect($runner->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::Unavailable);

    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo ok'));
    expect($runner->inspect($this->docKitDir.'/gone.pdf'))->toBe(DocKitFailure::MissingInput);
});

test('зависший doc-kit возвращает Timeout вместо неперехваченного исключения', function (): void {
    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'exec sleep 5'), timeoutSeconds: 0.3);

    expect($runner->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::Timeout);
});

test('битый документ и мусорный вывод различаются по типу отказа', function (): void {
    $crashing = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "pdftotext failed: Syntax Error" >&2; exit 1'));
    expect($crashing->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::ExitFailure)
        ->and($crashing->inspect($this->docKitInput))->toBe(DocKitFailure::ExitFailure);

    $garbage = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "not json"'));
    expect($garbage->inspect($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);

    $list = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "[1,2]"'));
    expect($list->inspect($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);

    $blank = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'printf "\n"'));
    expect($blank->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);
});

test('код выхода 2 у validate-estimate возвращается как валидный отчёт, а exit 1 и невалидный JSON отклоняются', function (): void {
    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo \'{"ok": false, "errors": ["sum mismatch"]}\'; exit 2'));
    expect($runner->validateEstimateJson($this->docKitInput))->toBe(['ok' => false, 'errors' => ['sum mismatch']]);

    $failing = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo \'{"ok": false}\'; exit 1'));
    expect($failing->validateEstimateJson($this->docKitInput))->toBe(DocKitFailure::ExitFailure);

    $malformed = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "broken"; exit 2'));
    expect($malformed->validateEstimateJson($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);
});

test('ExecutionContext прерывания LeaseLost и SliceExhausted пробрасываются из DocKitRunner и не маскируются', function (): void {
    $binary = makeFakeDocKitBinary($this->docKitDir, 'exec sleep 5');
    $runner = new DocKitRunner($binary, timeoutSeconds: 10.0);

    expect(fn () => $runner->prepareReferenceBundle($this->docKitInput, execution: ToolContext::make(true)))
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

    expect(fn () => $runner->inspect($this->docKitInput, execution: $sliceCtx))
        ->toThrow(SliceExhausted::class);
});

test('prepare-reference передаёт точный лимит и отклоняет лишний байт даже для UTF-8', function (): void {
    $args = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'printf "%s" "$4"'));
    expect($args->prepareReferenceBundle($this->docKitInput, maxBytes: 13))->toBe('13');

    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'printf "Яя"'));
    expect($runner->prepareReferenceBundle($this->docKitInput, maxBytes: 4))->toBe('Яя')
        ->and($runner->prepareReferenceBundle($this->docKitInput, maxBytes: 3))->toBe(DocKitFailure::MalformedOutput);
});

test('DocKitRunner передаёт --trace-id в конец аргументов только поддерживаемому бинарю и пропускает legacy/пустой Context', function (): void {
    $hadContext = Context::has('trace_id');
    $prevContext = $hadContext ? Context::get('trace_id') : null;

    $estimatesKitPath = $this->docKitDir.'/agelto-estimates-kit';
    file_put_contents($estimatesKitPath, "#!/bin/sh\nprintf '%s\\n' \"$@\" | php -r 'echo json_encode([\"args\" => array_values(array_filter(explode(\"\\n\", trim(stream_get_contents(STDIN))), static fn (\$v) => \$v !== \"\"))]);'\n");
    chmod($estimatesKitPath, 0755);

    $estimatesKitArgEcho = $this->docKitDir.'/agelto-estimates-kit-raw';
    file_put_contents($estimatesKitArgEcho, "#!/bin/sh\nprintf '%s|%s|%s|%s|%s|%s' \"$1\" \"$2\" \"$3\" \"$4\" \"$5\" \"$6\"\n");
    chmod($estimatesKitArgEcho, 0755);

    $legacyEcho = makeFakeDocKitBinary($this->docKitDir, 'printf "%s|%s|%s|%s|%s|%s" "$1" "$2" "$3" "$4" "$5" "$6"');

    try {
        Context::forget('trace_id');
        Context::add('trace_id', '01234567-89AB-CDEF-0123-456789ABCDEF');

        $kitRunner = new DocKitRunner($estimatesKitPath);
        $inspect = $kitRunner->inspect($this->docKitInput);
        expect($inspect)->toBeArray()
            ->and($inspect['args'])->toBe(['inspect', realpath($this->docKitInput), '--trace-id', '0123456789abcdef0123456789abcdef']);

        $validate = $kitRunner->validateEstimateJson($this->docKitInput);
        expect($validate)->toBeArray()
            ->and($validate['args'])->toBe(['validate-estimate', realpath($this->docKitInput), '--trace-id', '0123456789abcdef0123456789abcdef']);

        $explicitRunner = new DocKitRunner($estimatesKitArgEcho, supportsTraceIdArg: true);
        expect($explicitRunner->prepareReferenceBundle($this->docKitInput, maxBytes: 256, traceId: 'FEDCBA9876543210FEDCBA9876543210'))
            ->toBe('prepare-reference|'.realpath($this->docKitInput).'|--max-bytes|256|--trace-id|fedcba9876543210fedcba9876543210');

        // Legacy binary (basename !== agelto-estimates-kit) does NOT receive --trace-id even with Context set.
        $legacyRunner = new DocKitRunner($legacyEcho);
        expect($legacyRunner->prepareReferenceBundle($this->docKitInput, maxBytes: 256))
            ->toBe('prepare-reference|'.realpath($this->docKitInput).'|--max-bytes|256||');

        // Explicit supportsTraceIdArg: false suppresses --trace-id even for agelto-estimates-kit.
        $disabledRunner = new DocKitRunner($estimatesKitPath, supportsTraceIdArg: false);
        expect($disabledRunner->inspect($this->docKitInput)['args'] ?? null)
            ->toBe(['inspect', realpath($this->docKitInput)]);

        // Empty Context does not pass --trace-id to agelto-estimates-kit.
        Context::forget('trace_id');
        expect($kitRunner->inspect($this->docKitInput)['args'] ?? null)
            ->toBe(['inspect', realpath($this->docKitInput)]);
    } finally {
        Context::forget('trace_id');
        if ($hadContext) {
            Context::add('trace_id', $prevContext);
        }
    }
});

test('excelPrepare читает --output при exit 0/2/3 и отклоняет exit 1 или сломанный JSON', function (): void {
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

    $okBinary = makeFakeDocKitBinary($this->docKitDir, $writeOut."\n".<<<'SH'
printf '%s' '{"ok":true,"text":"## SHEET: S1\n1\tA","sheets":1,"rows":1,"hidden_structured_sheets":[],"workbook_manifest":{"visible_sheets":[],"candidate_row_candidates":{"total_candidate_rows":0}},"trace":"'"$trace"'"}' > "$out"
exit 0
SH
    );
    $okRunner = new DocKitRunner($okBinary, supportsTraceIdArg: true);
    $ok = $okRunner->excelPrepare($this->docKitInput, 'xlsx', filterRules: ['exact_ci' => ['RV_DATA']], traceId: '0123456789abcdef0123456789abcdef');
    expect($ok)->toBeArray()
        ->and($ok['ok'])->toBeTrue()
        ->and($ok['text'])->toBe("## SHEET: S1\n1\tA")
        ->and($ok['sheets'])->toBe(1)
        ->and($ok['trace'])->toBe('0123456789abcdef0123456789abcdef');

    $secBinary = makeFakeDocKitBinary($this->docKitDir, $writeOut."\n".<<<'SH'
printf '%s' '{"ok":false,"kind":"security","code":"zip_xxe","message":"DOCTYPE forbidden","all_non_empty_sheets_service":false}' > "$out"
exit 2
SH
    );
    $sec = (new DocKitRunner($secBinary))->excelPrepare($this->docKitInput, 'xlsx');
    expect($sec)->toBeArray()
        ->and($sec['ok'])->toBeFalse()
        ->and($sec['kind'])->toBe('security');

    $limitBinary = makeFakeDocKitBinary($this->docKitDir, $writeOut."\n".<<<'SH'
printf '%s' '{"ok":false,"kind":"limit","code":"max_rows","message":"limit reached","all_non_empty_sheets_service":true}' > "$out"
exit 3
SH
    );
    $limit = (new DocKitRunner($limitBinary))->excelPrepare($this->docKitInput, 'xlsb');
    expect($limit)->toBeArray()
        ->and($limit['ok'])->toBeFalse()
        ->and($limit['kind'])->toBe('limit')
        ->and($limit['all_non_empty_sheets_service'])->toBeTrue();

    $crashBinary = makeFakeDocKitBinary($this->docKitDir, 'exit 1');
    expect((new DocKitRunner($crashBinary))->excelPrepare($this->docKitInput, 'xlsx'))->toBe(DocKitFailure::ExitFailure);

    $missingOutBinary = makeFakeDocKitBinary($this->docKitDir, 'exit 0');
    expect((new DocKitRunner($missingOutBinary))->excelPrepare($this->docKitInput, 'xlsx'))->toBe(DocKitFailure::MalformedOutput);
});
