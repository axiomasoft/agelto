<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Spreadsheet\Input\HiddenSheetCheckpoint;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (count($argv) !== 5 || ! ctype_digit($argv[2]) || ! ctype_digit($argv[4])) {
    fwrite(STDERR, "php scripts/ops/resume-hidden-xlsx.php FILE SHEET PRIVATE_DIRECTORY MAX_PARTS\n");
    exit(2);
}
try {
    $result = (new HiddenSheetCheckpoint)->resume($argv[1], (int) $argv[2], $argv[3], (int) $argv[4]);
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    exit($result['complete'] ? 0 : 3);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class."\n");
    exit(1);
}
