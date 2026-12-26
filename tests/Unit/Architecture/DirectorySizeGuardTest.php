<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

test('каждый каталог app содержит не более 25 прямых PHP-файлов', function (): void {
    $maxDirectFiles = 25;

    $counts = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php') as $file) {
        $relDir = 'app/'.trim(str_replace('\\', '/', $file->getRelativePath()), '/');
        $relDir = rtrim($relDir, '/');
        $counts[$relDir] = ($counts[$relDir] ?? 0) + 1;
    }

    $violations = [];
    foreach ($counts as $dir => $count) {
        if ($count > $maxDirectFiles) {
            $violations[] = sprintf('%s: %d прямых PHP-файлов (лимит %d).', $dir, $count, $maxDirectFiles);
        }
    }

    expect($violations)->toBe([]);
});
