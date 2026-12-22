<?php

declare(strict_types=1);

use Tests\Support\Architecture\CorePerimeterInventory;

$root = dirname(__DIR__, 3);
require_once $root.'/vendor/autoload.php';
require_once __DIR__.'/CorePerimeterInventory.php';

$mode = $argv[1] ?? '--check';
if (count($argv) > 2 || ! in_array($mode, ['--check', '--write'], true)) {
    fwrite(STDERR, "usage: verify-core-perimeter.php [--check|--write]\n");
    exit(64);
}

$fixturePath = $root.'/'.CorePerimeterInventory::FIXTURE_RELATIVE_PATH;
$actual = CorePerimeterInventory::discover($root);

if ($mode === '--write') {
    $directory = dirname($fixturePath);
    if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
        fwrite(STDERR, "Failed to create fixture directory: {$directory}\n");
        exit(1);
    }
    $rendered = CorePerimeterInventory::render($actual);
    if (file_put_contents($fixturePath, $rendered) !== strlen($rendered)) {
        fwrite(STDERR, "Cannot write core perimeter snapshot.\n");
        exit(1);
    }
    echo json_encode([
        'mode' => 'write',
        'fixture' => CorePerimeterInventory::FIXTURE_RELATIVE_PATH,
        'count' => count($actual),
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(0);
}

try {
    $expected = CorePerimeterInventory::loadFixture($fixturePath);
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}

$diff = CorePerimeterInventory::diff($expected, $actual);
$hasChanges = $diff['added'] !== [] || $diff['removed'] !== [] || $diff['moved'] !== [];

if ($hasChanges) {
    fwrite(STDERR, 'Core perimeter differs from '.CorePerimeterInventory::FIXTURE_RELATIVE_PATH.":\n");
    fwrite(STDERR, CorePerimeterInventory::formatDiff($diff).PHP_EOL);
    exit(1);
}

echo json_encode([
    'mode' => 'check',
    'fixture' => CorePerimeterInventory::FIXTURE_RELATIVE_PATH,
    'count' => count($actual),
    'status' => 'ok',
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
