<?php

declare(strict_types=1);

use Tests\Support\Architecture\QuerySites;

require_once __DIR__.'/../tests/Support/Architecture/QuerySites.php';

/** @return Generator<string, SplFileInfo> */
function auditPhpFiles(string $root, string $tree): Generator
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$tree, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            yield substr($file->getPathname(), strlen($root) + 1) => $file;
        }
    }
}

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false || ! is_dir($root.'/app') || ! is_dir($root.'/tests')) {
    fwrite(STDERR, "Expected a repository root with app and tests.\n");
    exit(2);
}

$report = [];
foreach (auditPhpFiles($root, 'app') as $path => $file) {
    $parts = explode('/', $path);
    $domain = implode('/', array_slice($parts, 1, min($parts[2] === 'Procurement' ? 3 : 2, count($parts) - 2)));
    $sites = QuerySites::in(file_get_contents($file->getPathname()));
    if ($sites === []) {
        continue;
    }
    $report['sites'][$path] = $sites;
    foreach (['layers' => $parts[1], 'domains' => $domain] as $group => $key) {
        $report[$group][$key] ??= ['files' => 0, 'sites' => 0, 'sql' => 0, 'builder' => 0, 'rows' => 0, 'raw' => 0];
        $report[$group][$key]['files']++;
        $report[$group][$key]['sites'] += count($sites);
        foreach ($sites as $site) {
            $report[$group][$key][$site['category']]++;
        }
    }
}

foreach (auditPhpFiles($root, 'tests') as $path => $file) {
    $parts = explode('/', $path);
    $suite = $parts[1];
    if (! str_ends_with($path, 'Test.php') || ! in_array($suite, ['Unit', 'Feature', 'Integration'], true)) {
        continue;
    }
    $domain = count($parts) === 3 ? '.' : $parts[2];
    $report['tests'][$suite][$domain] = ($report['tests'][$suite][$domain] ?? 0) + 1;
    $report['directories'][dirname($path)] = ($report['directories'][dirname($path)] ?? 0) + 1;
}
foreach ($report['tests'] as $suite => $counts) {
    ksort($report['tests'][$suite]);
}
foreach (array_keys($report) as $key) {
    ksort($report[$key]);
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
