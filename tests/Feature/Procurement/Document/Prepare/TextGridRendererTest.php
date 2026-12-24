<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Spreadsheet\Input\HiddenSheetCheckpoint;
use App\Services\Procurement\Extraction\Spreadsheet\Input\TextGridCodec;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

beforeEach(fn () => StoredDocumentFixtures::reset());

/**
 * Формат `text_grid`: строка = `<row_index>\t<ячейка>…`, лист = `## SHEET: <имя>`,
 * merge развёрнут в повтор, пустые строки/колонки опущены без сдвига `row_index`. Синтетические
 * книги собираются PhpSpreadsheet'ом в самом тесте (Code Guidance).
 */
function buildXlsx(callable $fill): string
{
    $spreadsheet = new Spreadsheet;
    $fill($spreadsheet);

    $path = tempnam(sys_get_temp_dir(), 'grid_test_').'.xlsx';
    (new XlsxWriter($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    return $path;
}

test('точка входа обработчика сохраняет объединённые ячейки и отклоняет превышение бюджета', function (): void {
    $path = buildXlsx(function (Spreadsheet $spreadsheet): void {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Смета');
        $sheet->setCellValue('A1', 'Раздел');
        $sheet->mergeCells('A1:B1');
        $sheet->setCellValue('A3', 2);
        $sheet->setCellValue('B3', '=A3*3');
    });
    $output = tempnam(sys_get_temp_dir(), 'grid_result_');
    expect($output)->not->toBeFalse();

    try {
        expect(TextGridRenderer::runSubprocess($path, 'xlsx', 10, 100, $output))->toBe(0);
        $result = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        expect($result['sheets'])->toBe(1)
            ->and($result['rows'])->toBe(2)
            ->and($result['text'])->toContain('## SHEET: Смета', "1\tРаздел\tРаздел", "3\t2\t6");
        expect(TextGridRenderer::runSubprocess($path, 'xlsx', 10, 1, $output))->toBe(1);
    } finally {
        unlink($path);
        unlink($output);
    }
});

test('горизонтальный merge развёрнут в повтор значения по всем ячейкам диапазона', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'Раздел 1');
        $sheet->mergeCells('A1:C1');
        $sheet->setCellValue('A2', 'a');
        $sheet->setCellValue('B2', 'b');
        $sheet->setCellValue('C2', 'c');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($result)->not->toBeFalse()
        ->and($result['text'])->toContain("1\tРаздел 1\tРаздел 1\tРаздел 1")
        ->and($result['text'])->toContain("2\ta\tb\tc");
});

test('полностью пустая строка опущена, row_index следующей строки не сдвинулся', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'первая');
        // строка 2 остаётся полностью пустой
        $sheet->setCellValue('A3', 'третья');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');
    $lines = explode("\n", $result['text']);

    expect($lines)->toContain("1\tпервая")
        ->and($lines)->toContain("3\tтретья")
        ->and(collect($lines)->filter(fn ($line) => str_starts_with($line, '2'.chr(9))))->toBeEmpty();
});

test('формула отдала вычисленное значение, а не исходную запись', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 2);
        $sheet->setCellValue('B1', 3);
        $sheet->setCellValue('C1', '=A1+B1');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($result['text'])->toContain("1\t2\t3\t5");
});

test('многолистовая книга даёт две секции ## SHEET', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $spreadsheet->getActiveSheet()->setTitle('Смета');
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'x');
        $second = $spreadsheet->createSheet();
        $second->setTitle('Ресурсы');
        $second->setCellValue('A1', 'y');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($result['text'])->toContain('## SHEET: Смета')
        ->and($result['text'])->toContain('## SHEET: Ресурсы')
        ->and($result['sheets'])->toBe(2);
});

test('книга сверх лимита инструмента — false, не приговор документу', function () {
    config(['ai.prepare.xlsx_max_rows' => 1]);
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'первая');
        $sheet->setCellValue('A2', 'вторая');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($result)->toBeFalse();
});

test('повторный прогон идемпотентен — один и тот же текст на входе даёт один и тот же результат', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'значение');
    });

    $first = app(TextGridRenderer::class)->render($path, 'xlsx');
    $second = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($first)->toBe($second);
});

test('полностью пустая колонка опущена', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'a');
        // колонка B остаётся полностью пустой
        $sheet->setCellValue('C1', 'c');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($result['text'])->toContain("1\ta\tc")
        ->and($result['text'])->not->toContain("1\ta\t\tc");
});

test('регрессия разреженности — далёкая непустая ячейка не заставляет обход материализовать пустой used-range', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'первая');
        $sheet->setCellValue('IW9000', 'далёкая');
    });

    $originalLimit = ini_get('memory_limit');
    // Полный suite уже держит память предыдущих тестов. Даём renderer фиксированные 128 MiB
    // ДОПОЛНИТЕЛЬНОГО headroom, иначе абсолютный 128M делает тест зависимым от порядка файлов.
    $headroomBytes = memory_get_usage(true) + 128 * 1024 * 1024;
    ini_set('memory_limit', (string) $headroomBytes);

    try {
        $result = app(TextGridRenderer::class)->render($path, 'xlsx');
    } finally {
        ini_set('memory_limit', $originalLimit);
    }

    $lines = explode("\n", $result['text']);

    expect($result)->not->toBeFalse()
        ->and($lines)->toContain("1\tпервая\t")
        ->and($lines)->toContain("9000\t\tдалёкая");
});

test('непустая неякорная ячейка внутри merge при пустом якоре рендерится пустой', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('B1', 'скрытое');
        $sheet->mergeCells('A1:C1');
        $sheet->setCellValue('A2', 'a');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');
    $lines = explode("\n", $result['text']);

    expect($result['text'])->not->toContain('скрытое')
        ->and(collect($lines)->filter(fn ($line) => str_starts_with($line, '1'.chr(9))))->toBeEmpty()
        ->and($lines)->toContain('2'.chr(9).'a');
});

test('превышение бюджета ячеек — false, не исключение', function () {
    config(['ai.prepare.xlsx_max_cells' => 1]);
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'первая');
        $sheet->setCellValue('A2', 'вторая');
    });

    $result = app(TextGridRenderer::class)->render($path, 'xlsx');

    expect($result)->toBeFalse();
});

test('разреженная матрица с populatedRows * distinctColumns > maxCells и превышение maxTextBytes отклоняются до сборки строки', function () {
    $path = buildXlsx(function (Spreadsheet $spreadsheet) {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Диагональ');
        for ($i = 1; $i <= 10; $i++) {
            $sheet->setCellValue([$i, $i], 'val-'.$i);
        }
    });
    $output = tempnam(sys_get_temp_dir(), 'grid_bound_');
    expect($output)->not->toBeFalse();

    try {
        // 10 cells exist, so cellBudget = 10, but populatedRows * distinctColumns = 10 * 10 = 100 > 50
        expect(TextGridRenderer::runSubprocess($path, 'xlsx', 100, 50, $output))->toBe(1)
            ->and(TextGridRenderer::runSubprocess($path, 'xlsx', 100, 100, $output, null, 200, 0, 128))->toBe(1)
            ->and(TextGridRenderer::runSubprocess($path, 'xlsx', 100, 100, $output, null, 4096, 0, 2048))->toBe(0);
    } finally {
        @unlink($path);
        @unlink($output);
    }
});

test('TextGridRenderer при rust_excel_prepare_enabled использует DocKitRunner для xlsb/xlsx и откатывается на PHP при DocKitFailure', function (): void {
    $path = buildXlsx(function (Spreadsheet $spreadsheet): void {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Смета');
        $sheet->setCellValue('A1', 'Наименование');
        $sheet->setCellValue('A2', 'Монтаж кабеля');
    });
    $tmpDir = sys_get_temp_dir().'/tg_rust_'.bin2hex(random_bytes(4));
    mkdir($tmpDir);

    try {
        // 1. Success via Rust excel-prepare binary
        $okScript = $tmpDir.'/agelto-estimates-kit';
        file_put_contents($okScript, <<<'SH'
#!/bin/sh
out=""
prev=""
for a in "$@"; do
  if [ "$prev" = "--output" ]; then out="$a"; fi
  prev="$a"
done
printf '%s' '{"ok":true,"text":"## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: Смета\n2\tМонтаж из Rust","sheets":1,"rows":1,"hidden_structured_sheets":["Source"],"workbook_manifest":{"visible_sheets":[{"name":"Смета","rows":1,"cols":1,"sheet_state":"visible"}],"candidate_row_candidates":{"total_candidate_rows":1}}}' > "$out"
exit 0
SH
        );
        chmod($okScript, 0755);

        config([
            'ai.prepare.rust_excel_prepare_enabled' => true,
            'llm.agenthub.doc_kit_binary' => $okScript,
        ]);

        $rendered = app(TextGridRenderer::class)->render($path, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['text'])->toContain('Монтаж из Rust')
            ->and($rendered['hidden_structured_sheets'])->toBe(['Source'])
            ->and($rendered['workbook_manifest']['candidate_row_candidates']['total_candidate_rows'])->toBe(1);

        // 2. Exit 2 (security) rejects strictly without PHP fallback
        $rejectScript = $tmpDir.'/agelto-estimates-kit-reject';
        file_put_contents($rejectScript, <<<'SH'
#!/bin/sh
out=""
prev=""
for a in "$@"; do
  if [ "$prev" = "--output" ]; then out="$a"; fi
  prev="$a"
done
printf '{"ok":false,"kind":"security","code":"zip_xxe","message":"forbidden","all_non_empty_sheets_service":false}' > "$out"
exit 2
SH
        );
        chmod($rejectScript, 0755);

        config(['llm.agenthub.doc_kit_binary' => $rejectScript]);
        expect(app(TextGridRenderer::class)->render($path, 'xlsx'))->toBeFalse();

        // 3. Exit 1 (crash/DocKitFailure) falls back cleanly to PHP PhpSpreadsheet for xlsx, and returns false for xlsb
        $crashScript = $tmpDir.'/agelto-estimates-kit-crash';
        file_put_contents($crashScript, "#!/bin/sh\nexit 1\n");
        chmod($crashScript, 0755);

        config(['llm.agenthub.doc_kit_binary' => $crashScript]);
        $fallback = app(TextGridRenderer::class)->render($path, 'xlsx');
        expect($fallback)->not->toBeFalse()
            ->and($fallback['text'])->toContain('Монтаж кабеля')
            ->and(app(TextGridRenderer::class)->render($path, 'xlsb'))->toBeFalse();
    } finally {
        @unlink($path);
        array_map(static fn (string $f) => @unlink($f), glob($tmpDir.'/*') ?: []);
        @rmdir($tmpDir);
    }
});

test('повтор суммы из объединённой ячейки исключается только по проверенным координатам', function (): void {
    $path = buildXlsx(function (Spreadsheet $book): void {
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('C5', '125.55');
        $sheet->mergeCells('C5:D6');
        $sheet->setCellValue('F5', '125.55');
        $sheet->setCellValue('C9', 'Итого');
    });
    try {
        $result = app(TextGridRenderer::class)->render($path, 'xlsx');
        $ranges = $result['workbook_manifest']['grid_merges'][0];
        $rows = TextGridCodec::decodeTextGridSheets($result['text'])[0]['rows'];
        expect($ranges)->toBe([[5, 1, 6, 2]])
            ->and(array_column($rows, 'excel_row'))->toBe([5, 6, 9]);
        $decoded = TextGridCodec::withoutMergeCopies($rows, $ranges);
        expect(array_column($decoded, 'excel_row'))->toBe([5, 9])
            ->and($decoded[0]['cells'])->toBe(['125.55', '', '125.55'])
            ->and(fn () => TextGridCodec::withoutMergeCopies($rows, [[5, 1, 8, 2]]))->toThrow(UnexpectedValueException::class);
        $rows[1]['cells'][1] = '999';
        expect(fn () => TextGridCodec::withoutMergeCopies($rows, $ranges))->toThrow(UnexpectedValueException::class);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('лимит дополнительных данных большой книги оставляет место для последнего скрытого листа', function (): void {
    $path = buildXlsx(function (Spreadsheet $book): void {
        $book->getActiveSheet()->setTitle('Смета')->setCellValue('A1', 'Работы');
        $large = $book->createSheet()->setTitle('Приложение');
        $large->setSheetState('hidden');
        for ($i = 1; $i <= 40; $i++) {
            $large->setCellValue("A$i", str_repeat('X', 16000).$i);
        }
        $last = $book->createSheet()->setTitle('Окончание');
        $last->setSheetState('hidden');
        $last->setCellValue('D7', 'Объём');
    });
    try {
        $grid = app(TextGridRenderer::class)->render($path, 'xlsx', allowRust: false);
        $sheets = $grid['workbook_manifest']['source_sheets'];
        expect($sheets[1]['truncated'])->toBeTrue()
            ->and($sheets[2]['extra'])->toBe([[7, 4, 'Объём']])
            ->and($sheets[2]['truncated'])->toBeFalse();
    } finally {
        unlink($path);
    }
});

test('после усечения описи скрытый лист возобновляется с последней ячейки, отклоняет подмену и повреждённую часть', function (): void {
    $path = buildXlsx(function (Spreadsheet $book): void {
        $book->getActiveSheet()->setCellValue('A1', 'Смета');
        $sheet = $book->createSheet()->setTitle('Приложение');
        $sheet->setSheetState('veryHidden');
        for ($i = 1; $i <= 40; $i++) {
            $sheet->setCellValue("A$i", str_repeat('X', 16000).$i);
        }
        $sheet->setCellValue('C42', 'buyer@example.org');
        $sheet->setCellValue('E42', 125.25);
        $sheet->setCellValue('F42', '=E42*2');
    });
    $directory = $path.'.parts';
    mkdir($directory, 0700);
    try {
        $manifest = app(TextGridRenderer::class)->render($path, 'xlsx', allowRust: false)['workbook_manifest'];
        expect($manifest['source_sheets'][1]['truncated'])->toBeTrue();
        $first = (new HiddenSheetCheckpoint)->resume($path, 2, $directory);
        expect($first['complete'])->toBeFalse()->and($first['parts'])->toBe(1);
        $original = file_get_contents($directory.'/sheet-000000.part');
        $last = (new HiddenSheetCheckpoint)->resume($path, 2, $directory);
        expect($last)->toBe(['parts' => 2, 'cells' => 43, 'complete' => true, 'redacted' => true])
            ->and((new HiddenSheetCheckpoint)->resume($path, 2, $directory))->toBe($last)
            ->and(file_get_contents($directory.'/sheet-000000.part'))->toBe($original);
        $a = json_decode(Crypt::decryptString($original), true, flags: JSON_THROW_ON_ERROR);
        $b = json_decode(Crypt::decryptString(file_get_contents($directory.'/sheet-000001.part')), true, flags: JSON_THROW_ON_ERROR);
        $cells = array_merge($a['cells'], $b['cells']);
        expect(array_column($cells, 0))->toBe([...range(1, 40), 42, 42, 42])
            ->and($cells[40][3])->toBe('[EMAIL]')
            ->and($cells[41][3])->toBe('125.25')
            ->and($cells[42][2])->toBeTrue()
            ->and($cells[42][3])->toContain('E42*2')
            ->and(fn () => (new HiddenSheetCheckpoint)->resume($path, 1, $directory))->toThrow(RuntimeException::class);
        file_put_contents($directory.'/sheet-000000.part', 'broken');
        expect(fn () => (new HiddenSheetCheckpoint)->resume($path, 2, $directory))->toThrow(DecryptException::class);
    } finally {
        foreach (glob($directory.'/*.part') as $part) {
            unlink($part);
        }
        rmdir($directory);
        unlink($path);
    }
});
