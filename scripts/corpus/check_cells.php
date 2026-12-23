<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;

require '/reader/XlsxCellIndex.php';

require '/reader/XlsxObservations.php';
require '/reader/RawSpreadsheetNumericReader.php';
$names = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$manifest = ['source_sheets' => array_map(static fn ($name) => ['name' => $name], $names)];
RawSpreadsheetNumericReader::supplementManifest('/tmp/checked.xlsx', $manifest);
$catalog = count($manifest['sheet_catalog'] ?? []);
$complete = $observed = $observed_formulas = 0;
foreach ($manifest['source_sheets'] as $sheet) {
    $complete += (int) ! $sheet['observations_incomplete'];
    foreach ($sheet['observations'] as $cell) {
        if ($cell[0] === 'cell') {
            $observed += (int) ($cell[4] !== null || $cell[5] !== null);
            $observed_formulas += (int) ($cell[4] !== null);
        }
    }
}
$stream = tmpfile();
$index = XlsxCellIndex::build('/tmp/checked.xlsx', static function (string $data) use ($stream): void {
    XlsxCellIndex::write($stream, $data);
});
$packed_bytes = ftell($stream);
rewind($stream);
$hash = hash_init('sha256');
$frames_bytes = 0;
foreach (XlsxCellIndex::restore($stream, $index, hash_file('sha256', '/tmp/checked.xlsx')) as $block) {
    hash_update($hash, $block);
    $frames_bytes += strlen($block);
}
fclose($stream);
$frames_digest = hash_final($hash);
$frames_cells = $index['cells'];
$frames_formulas = $index['formulas'];
$frames_complete = (int) ($index['sheets'] === count($names));
echo json_encode(compact('catalog', 'complete', 'observed', 'observed_formulas', 'frames_bytes', 'packed_bytes',
    'frames_cells', 'frames_formulas', 'frames_complete', 'frames_digest'), JSON_THROW_ON_ERROR);
