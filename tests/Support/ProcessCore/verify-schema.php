<?php

declare(strict_types=1);

use Tests\Support\ProcessCore\SchemaInventory;

require_once __DIR__.'/SchemaInventory.php';

$root = dirname(__DIR__, 3);
$inventory = json_decode(file_get_contents(__DIR__.'/schema-inventory.json'), associative: true, flags: JSON_THROW_ON_ERROR);

if (($argv[1] ?? null) === '--render') {
    echo SchemaInventory::render(inventory: $inventory);
    exit(0);
}

$mode = $argv[1] ?? '--check';
if (count($argv) > ($mode === '--write' ? 3 : 2) || ! in_array($mode, ['--catalog-stdin', '--check', '--write'], true)) {
    fwrite(STDERR, "usage: verify-schema.php [--render|--catalog-stdin|--check|--write [snapshot-dir]]\n");
    exit(64);
}

$actual = ($argv[1] ?? null) === '--catalog-stdin'
    ? json_decode(stream_get_contents(STDIN), associative: true, flags: JSON_THROW_ON_ERROR)
    : null;
$docPath = $root.'/docs/dev/process-schema.md';
$document = file_get_contents($docPath);
if ($mode === '--write') {
    // A snapshot may refresh physical fields only. Owners and retention require review.
    if (isset($argv[2])) {
        $actual = [
            'schema' => file_get_contents($argv[2].'/schema.sql'),
            'catalog' => json_decode(file_get_contents($argv[2].'/catalog.json'), true, flags: JSON_THROW_ON_ERROR),
        ];
        foreach (SchemaInventory::catalogTables($actual) as $name => $physical) {
            foreach ($physical as $field => $value) {
                $previous = $inventory['baseline']['tables'][$name][$field] ?? null;
                if (SchemaInventory::canonicalizeMaps($previous) !== SchemaInventory::canonicalizeMaps($value)) {
                    $inventory['baseline']['tables'][$name][$field] = $value;
                }
            }
        }
    }
    foreach ($inventory['migrations'] as $i => $migration) {
        $inventory['migrations'][$i]['sha256'] = hash_file('sha256', $root.'/'.$migration['path']);
    }
    usort($inventory['migrations'], static fn (array $a, array $b): int => $a['path'] <=> $b['path']);
    $inventory['provenance']['current'] = SchemaInventory::provenance($inventory);
    $document = preg_replace_callback('/<!-- schema-inventory:begin -->.*?<!-- schema-inventory:end -->\n/s',
        static fn (): string => SchemaInventory::render($inventory), $document, count: $count);
    if ($count !== 1) {
        throw new RuntimeException('Expected exactly one schema inventory block');
    }
}
$violations = SchemaInventory::violations(
    root: $root,
    inventory: $inventory,
    document: $document,
    actual: $actual,
);
if ($violations === [] && $mode === '--write') {
    $inventory['baseline']['enums'] = (object) $inventory['baseline']['enums'];
    file_put_contents(__DIR__.'/schema-inventory.json', json_encode($inventory, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    file_put_contents($docPath, $document);
}
echo json_encode(['schema_inventory_violations' => $violations], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
exit($violations === [] ? 0 : 1);
