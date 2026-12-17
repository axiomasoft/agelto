<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Repositories\Procurement\Document\PrepareFinalizer;
use App\Services\Procurement\Prepare\LibreOfficeRetryPolicy;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Services\Procurement\Process\Execution\FailurePolicy;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

test('LibreOffice сохраняет причину ошибки входного файла и исходное исключение', function (): void {
    try {
        app(LibreOfficeConverter::class)->toPdf(__DIR__.'/missing-file.doc', sys_get_temp_dir());
        $this->fail('Ожидался ToolFailed');
    } catch (ToolFailed $failure) {
        expect($failure->tool)->toBe('libreoffice')
            ->and($failure->reason)->toBe('invalid_converter_input')
            ->and($failure->getPrevious())->toBeInstanceOf(ToolFailed::class)
            ->and($failure->getPrevious()->reason)->toBe($failure->reason)
            ->and($failure->getPrevious()->exitCode)->toBe($failure->exitCode);
    }
});

test('LibreOffice откладывает три повтора и отправляет четвёртый сбой в карантин', function (?string $reason, ?int $exitCode): void {
    $now = new DbInstant(new DateTimeImmutable('2026-01-01T00:00:00Z'));
    $failure = new ToolFailed('soffice', $reason, $exitCode, 'libreoffice');
    foreach ([30, 120, 600] as $previous => $seconds) {
        $outcome = LibreOfficeRetryPolicy::outcome($failure, $previous, $now);
        expect($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason)->toBe(DeferralReason::ConverterUnavailable)
            ->and($outcome->retryAt->value->getTimestamp() - $now->value->getTimestamp())->toBe($seconds);
    }
    $blocked = LibreOfficeRetryPolicy::outcome($failure, 3, $now);
    expect($blocked)->toBeInstanceOf(StageBlocked::class)
        ->and($blocked->reason)->toBe(BlockedReason::DeferralLimit)
        ->and(FailurePolicy::tier(WorkState::Blocked, $blocked->reason->value, $blocked->reason->value))->toBe('auto_retry_exhausted');
})->with([
    'timeout' => ['page_timeout', -9],
    'crash' => [null, 139],
    'profile lock' => ['profile_locked', 1],
    'initialization' => [null, 1],
    'missing output' => ['invalid_output', null],
]);

test('LibreOffice отделяет лимиты ресурсов от временных сбоев', function (?string $reason, int $exitCode): void {
    $outcome = LibreOfficeRetryPolicy::outcome(new ToolFailed('soffice', $reason, $exitCode), 0, new DbInstant(new DateTimeImmutable));
    expect($outcome->reason)->toBe(BlockedReason::ConverterPolicyIncompatible);
})->with([['memory_limit', 1], ['cpu_limit', 1], [null, 137]]);

test('таймаут чтения заголовков XLS не превращается в пустую книгу', function (): void {
    $renderer = new TextGridRenderer(new XlsxResourceGuard);
    expect(fn () => $renderer->listXlsSheetHeaders(__FILE__, microtime(true) - 1))->toThrow(OperationBudgetExceeded::class)
        ->and($renderer->listXlsSheetHeaders(__DIR__.'/missing.xls'))->toBeNull();
});

test('переподготовка очищает обе старые ошибки только у подготовленного документа', function (): void {
    $db = new SQLite3(':memory:');
    $db->createFunction('clock_timestamp', static fn (): string => '2026-01-01');
    $db->exec('CREATE TABLE prc_documents (id INTEGER, status TEXT, unprocessable_reason TEXT, last_error TEXT, updated_at TEXT)');
    $db->exec("INSERT INTO prc_documents VALUES (1,'unprocessable','conversion_failed','error',NULL), (2,'unprocessable','conversion_failed','error',NULL)");
    DB::shouldReceive('update')->once()->andReturnUsing(static function (string $sql, array $bindings) use ($db): int {
        $statement = $db->prepare($sql);
        $statement->bindValue(1, $bindings[0], SQLITE3_INTEGER);
        $statement->execute();

        return $db->changes();
    });
    $finalizer = new ReflectionClass(PrepareFinalizer::class);
    $finalizer->getMethod('markPrepared')->invoke($finalizer->newInstanceWithoutConstructor(), 1);
    expect($db->querySingle('SELECT status, unprocessable_reason, last_error FROM prc_documents WHERE id=1', true))
        ->toBe(['status' => 'prepared', 'unprocessable_reason' => null, 'last_error' => null])
        ->and($db->querySingle('SELECT last_error FROM prc_documents WHERE id=2'))->toBe('error');
});

test('TextGrid отличает пустую книгу от отфильтрованных строк', function (bool $serviceOnly): void {
    $book = new Spreadsheet;
    if ($serviceOnly) {
        $book->getActiveSheet()->setTitle('RV_DATA')->setCellValue('A1', 'служебные данные');
    }
    $source = tempnam(sys_get_temp_dir(), 'xls-');
    $output = tempnam(sys_get_temp_dir(), 'grid-');
    $rules = tempnam(sys_get_temp_dir(), 'filter-');
    try {
        file_put_contents($rules, '{}');
        (new Xls($book))->save($source);
        expect(TextGridRenderer::runSubprocess($source, 'xls', 100, 1000, $output, $rules))->toBe(0);
        $grid = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        expect($grid['sheets'])->toBe(0)
            ->and($grid['workbook_manifest']['empty_workbook'])->toBe(! $serviceOnly);
    } finally {
        $book->disconnectWorksheets();
        unlink($source);
        unlink($output);
        unlink($rules);
    }
})->with([true, false]);

test('диагностика LibreOffice различает профиль и падение процесса без записи stderr', function (): void {
    expect(LibreOfficeRetryPolicy::diagnostic(new ToolFailed('locked profile /tmp/secret', null, 1)))->toBe('profile_error')
        ->and(LibreOfficeRetryPolicy::diagnostic(new ToolFailed('soffice', null, -11)))->toBe('process_crash')
        ->and(LibreOfficeRetryPolicy::diagnostic(new ToolFailed('timeout', 'page_timeout', -9)))->toBe('page_timeout');
});
