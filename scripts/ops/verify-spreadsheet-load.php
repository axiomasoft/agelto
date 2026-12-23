<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use Illuminate\Contracts\Console\Kernel;

// Только синтетический TextGrid в изолированном окружении. Без записи в БД.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const POSITIONS = 10_000;
$header = [
    '№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'На ед.', 'Коэфф.', 'Всего',
    'На ед. в баз. ценах', 'Индекс (ГОСР)', 'На ед. в текущем уровне цен', 'Коэффициенты', 'Всего в текущем уровне цен',
];
$grid = "## SHEET: РИМ\n1\t".implode("\t", $header)."\n2\t".implode("\t", range(1, 12));
$merges = [];
for ($i = 1; $i <= POSITIONS; $i++) {
    $row = 4 * $i - 1;
    $grid .= "\n$row\t$i\tГЭСН01\tРабота $i\tшт\t1\t1\t1\t\t\t$i";
    $row++;
    $grid .= "\n$row\t\t\tОбъём = 1/1";
    $row++;
    $grid .= "\n$row\t$i.1\t01.02\tРесурс $i\tт\t\t\t1\t\t\t$i\t\t$i";
    $row++;
    $grid .= "\n$row\t\t\tВсего по позиции\t\t\t\t\t\t\t\t$i\t$i";
    $merges[] = [$row, 11, $row, 12];
}

$previous = null;
for ($run = 1; $run <= 2; $run++) {
    memory_reset_peak_usage();
    $start = hrtime(true);
    $parser = new DeterministicSpreadsheetEstimateParser;
    $parsed = $parser->parseTextGrid($grid, deadlineAt: microtime(true) + 120, gridMerges: [$merges]);
    $elapsed = hrtime(true) - $start;
    $peak = memory_get_peak_usage();
    if ($parsed['anomalous_ranges'] !== [] || $parsed['unparsed_rows'] !== 0 || count($parsed['items']) !== POSITIONS
        || $parsed['row_limit_exceeded'] || $parsed['sheets'][0]['layout_shift_detected']) {
        throw new RuntimeException('Нарушено покрытие синтетической таблицы.');
    }
    $context = hash_init('sha256');
    foreach ($parsed['items'] as $key => $item) {
        $i = $key + 1;
        if ($item['num'] !== (string) $i || $item['name'] !== "Работа $i" || $item['amount'] !== (string) $i
            || $item['source_location'] !== 'sheet:1:row:'.(4 * $i - 1)
            || $item['total_anchor'] !== 'sheet:1:row:'.(4 * $i + 2)
            || $item['quantity_formula_anchor'] !== 'sheet:1:row:'.(4 * $i)
            || $item['quantity'] !== '1' || $item['vor_formula'] !== '1/1' || count($item['resources']) !== 1
            || $item['resources'][0]['name'] !== "Ресурс $i" || $item['resources'][0]['amount'] !== (string) $i
            || $item['resources'][0]['source_location'] !== 'sheet:1:row:'.(4 * $i + 1)) {
            throw new RuntimeException("Некорректная позиция $i.");
        }
        hash_update($context, serialize($item));
    }
    $hash = hash_final($context);
    if ($previous !== null && $hash !== $previous) {
        throw new RuntimeException('Результат повтора изменился.');
    }
    $previous = $hash;
    echo json_encode([
        'run' => $run,
        'elapsed_ms' => round($elapsed / 1_000_000),
        'grid_bytes' => strlen($grid),
        'peak_bytes' => $peak,
        'items' => count($parsed['items']),
        'sha256' => $hash,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    unset($parsed, $parser, $item);
}
