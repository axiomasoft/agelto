<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use JsonException;
use RuntimeException;
use Symfony\Component\Finder\Finder;

/**
 * Детерминированный инвентарь периметра ядра (§6.2) за вычетом сегмента `\Analyzers\`.
 * Используется совместно архитектурным тестом и CLI `verify-core-perimeter.php`.
 */
final class CorePerimeterInventory
{
    public const string FORMAT = 'core-perimeter-inventory/v1';

    public const string FIXTURE_RELATIVE_PATH = 'tests/Fixtures/Architecture/core-perimeter.json';

    /** @return list<string> */
    public static function namespaces(): array
    {
        return [
            'App\Services\Procurement\Screening',
            'App\Services\Procurement\Extraction',
            'App\Services\Procurement\Contracts',
            'App\Repositories\Llm',
            'App\Models\Llm',
            'App\Jobs\Procurement',
            'App\Services\Procurement\Fixture',
            'App\Support\Files',
        ];
    }

    /**
     * Обходит восемь каталогов `app/...`, исключая `\Analyzers\`, и возвращает отсортированные
     * пары «полное имя класса, относительный путь от корня репозитория».
     *
     * @return list<array{class: string, path: string}>
     */
    public static function discover(string $rootPath): array
    {
        $root = rtrim(str_replace('\\', '/', $rootPath), '/');
        $classes = [];

        foreach (self::namespaces() as $namespace) {
            $relativeDir = 'app/'.str_replace('\\', '/', substr($namespace, strlen('App\\')));
            $directory = $root.'/'.$relativeDir;

            if (! is_dir($directory)) {
                throw new RuntimeException("Core perimeter directory not found: {$relativeDir}");
            }

            foreach (Finder::create()->files()->in($directory)->name('*.php')->sortByName() as $file) {
                $relativeFile = str_replace('\\', '/', $file->getRelativePathname());
                $class = $namespace.'\\'.str_replace(['/', '.php'], ['\\', ''], $relativeFile);

                if (str_contains($class, '\Analyzers\\')) {
                    continue;
                }

                $classes[] = [
                    'class' => $class,
                    'path' => $relativeDir.'/'.$relativeFile,
                ];
            }
        }

        usort(
            $classes,
            static fn (array $a, array $b): int => [$a['class'], $a['path']] <=> [$b['class'], $b['path']],
        );

        return $classes;
    }

    /**
     * @param  list<array{class: string, path: string}>  $entries
     */
    public static function render(array $entries): string
    {
        $sorted = $entries;
        usort(
            $sorted,
            static fn (array $a, array $b): int => [$a['class'], $a['path']] <=> [$b['class'], $b['path']],
        );

        $payload = [
            'format' => self::FORMAT,
            'namespaces' => self::namespaces(),
            'classes' => array_values($sorted),
        ];

        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        )."\n";
    }

    /**
     * @return list<array{class: string, path: string}>
     */
    public static function loadFixture(string $fixturePath): array
    {
        if (! is_file($fixturePath)) {
            throw new RuntimeException("Core perimeter fixture not found: {$fixturePath}");
        }

        $raw = file_get_contents($fixturePath);
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException("Core perimeter fixture is empty: {$fixturePath}");
        }

        try {
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Core perimeter fixture contains invalid JSON: {$fixturePath}", previous: $exception);
        }

        if (! is_array($decoded) || ($decoded['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Core perimeter fixture has invalid or missing format marker.');
        }

        $namespaces = $decoded['namespaces'] ?? null;
        if (! is_array($namespaces) || array_values($namespaces) !== self::namespaces()) {
            throw new RuntimeException('Core perimeter fixture namespaces differ from contract.');
        }

        $classes = $decoded['classes'] ?? null;
        if (! is_array($classes) || ! array_is_list($classes) || $classes === []) {
            throw new RuntimeException('Core perimeter fixture classes list is missing or empty.');
        }

        $normalized = [];
        $seen = [];
        foreach ($classes as $index => $entry) {
            if (! is_array($entry)
                || ! is_string($entry['class'] ?? null) || $entry['class'] === ''
                || ! is_string($entry['path'] ?? null) || $entry['path'] === '') {
                throw new RuntimeException("Core perimeter fixture entry #{$index} must have non-empty string class and path.");
            }

            $class = $entry['class'];
            $path = $entry['path'];
            if (str_starts_with($path, '/') || str_contains($path, '\\')) {
                throw new RuntimeException("Core perimeter fixture path must be repository-relative with forward slashes: {$path}");
            }
            if (isset($seen[$class])) {
                throw new RuntimeException("Duplicate class in core perimeter fixture: {$class}");
            }
            $seen[$class] = true;

            $normalized[] = ['class' => $class, 'path' => $path];
        }

        usort(
            $normalized,
            static fn (array $a, array $b): int => [$a['class'], $a['path']] <=> [$b['class'], $b['path']],
        );

        return $normalized;
    }

    /**
     * @param  list<array{class: string, path: string}>  $expected
     * @param  list<array{class: string, path: string}>  $actual
     * @return array{
     *     added: list<array{class: string, path: string}>,
     *     removed: list<array{class: string, path: string}>,
     *     moved: list<array{class: string, from: string, to: string}>
     * }
     */
    public static function diff(array $expected, array $actual): array
    {
        $expectedMap = [];
        foreach ($expected as $entry) {
            $expectedMap[$entry['class']] = $entry['path'];
        }

        $actualMap = [];
        foreach ($actual as $entry) {
            $actualMap[$entry['class']] = $entry['path'];
        }

        $added = [];
        $removed = [];
        $moved = [];

        foreach ($actualMap as $class => $path) {
            if (! array_key_exists($class, $expectedMap)) {
                $added[] = ['class' => $class, 'path' => $path];
            } elseif ($expectedMap[$class] !== $path) {
                $moved[] = ['class' => $class, 'from' => $expectedMap[$class], 'to' => $path];
            }
        }

        foreach ($expectedMap as $class => $path) {
            if (! array_key_exists($class, $actualMap)) {
                $removed[] = ['class' => $class, 'path' => $path];
            }
        }

        usort($added, static fn (array $a, array $b): int => $a['class'] <=> $b['class']);
        usort($removed, static fn (array $a, array $b): int => $a['class'] <=> $b['class']);
        usort($moved, static fn (array $a, array $b): int => $a['class'] <=> $b['class']);

        return [
            'added' => $added,
            'removed' => $removed,
            'moved' => $moved,
        ];
    }

    /**
     * @param  array{
     *     added: list<array{class: string, path: string}>,
     *     removed: list<array{class: string, path: string}>,
     *     moved: list<array{class: string, from: string, to: string}>
     * }  $diff
     */
    public static function formatDiff(array $diff): string
    {
        $lines = [];
        foreach ($diff['added'] as $item) {
            $lines[] = "+ {$item['class']} ({$item['path']})";
        }
        foreach ($diff['removed'] as $item) {
            $lines[] = "- {$item['class']} ({$item['path']})";
        }
        foreach ($diff['moved'] as $item) {
            $lines[] = "~ {$item['class']} ({$item['from']} -> {$item['to']})";
        }

        return implode("\n", $lines);
    }
}
