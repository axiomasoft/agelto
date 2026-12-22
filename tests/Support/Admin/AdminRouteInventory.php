<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use JsonException;
use RuntimeException;

/**
 * Детерминированный инвентарь маршрутов панели `/admin` и проверка перехода от исторической матрицы P9.
 * Факт регистрации маршрута не даёт прав ролям: доступ проверяется независимо через AzGuard.
 */
final class AdminRouteInventory
{
    public const string FORMAT = 'admin-route-inventory/v1';

    public const string SNAPSHOT_RELATIVE_PATH = 'tests/Fixtures/ProcessCore/admin-route-inventory.json';

    public const string HISTORICAL_P9_RELATIVE_PATH = 'tests/Fixtures/ProcessCore/historical/P9-admin-route-role-matrix.md';

    /**
     * Разбирает JSON из `route:list --path=admin --json`, выявляет дубликаты имён ДО
     * преобразования в словарь и детерминированно сортирует записи.
     *
     * @return list<array{method: string, uri: string, name: string, action: string}>
     */
    public static function collectFromJson(string $json): array
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Admin route list output is not valid JSON.', previous: $exception);
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new RuntimeException('Admin route list JSON must be a list.');
        }

        $routes = [];
        foreach ($decoded as $index => $row) {
            if (! is_array($row)
                || ! is_string($row['method'] ?? null) || $row['method'] === ''
                || ! is_string($row['uri'] ?? null) || $row['uri'] === ''
                || ! is_string($row['name'] ?? null) || $row['name'] === ''
                || ! is_string($row['action'] ?? null) || $row['action'] === '') {
                throw new RuntimeException("Admin route entry #{$index} must define non-empty string method, uri, name, and action.");
            }

            $routes[] = [
                'method' => $row['method'],
                'uri' => $row['uri'],
                'name' => $row['name'],
                'action' => $row['action'],
            ];
        }

        self::assertUniqueNames($routes);
        self::sortRoutes($routes);

        return $routes;
    }

    /**
     * @param  list<array{method: string, uri: string, name: string, action: string}>  $routes
     */
    public static function assertUniqueNames(array $routes): void
    {
        $counts = [];
        foreach ($routes as $route) {
            $counts[$route['name']] = ($counts[$route['name']] ?? 0) + 1;
        }

        $duplicates = array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));
        sort($duplicates);

        if ($duplicates !== []) {
            throw new RuntimeException('Duplicate admin route names detected: '.implode(', ', $duplicates));
        }
    }

    /**
     * @return list<array{method: string, uri: string, name: string, action: string}>
     */
    public static function parseHistoricalP9Matrix(string $markdown): array
    {
        preg_match_all(
            '/^\| `(?<method>[^`]+)` \| `(?<uri>[^`]+)` \| `(?<name>[^`]+)` \| `(?<action>[^`]+)` \|$/m',
            $markdown,
            $matches,
            PREG_SET_ORDER,
        );

        $routes = array_map(
            static fn (array $route): array => [
                'method' => $route['method'],
                'uri' => $route['uri'],
                'name' => $route['name'],
                'action' => $route['action'],
            ],
            $matches,
        );

        self::assertUniqueNames($routes);
        self::sortRoutes($routes);

        return $routes;
    }

    /**
     * @return array{
     *     format: string,
     *     historical_source: string,
     *     retired_from_p9: list<string>,
     *     migrated_from_p9: array<string, string>,
     *     routes: list<array{method: string, uri: string, name: string, action: string}>
     * }
     */
    public static function loadSnapshot(string $snapshotPath): array
    {
        if (! is_file($snapshotPath)) {
            throw new RuntimeException("Admin route snapshot not found: {$snapshotPath}");
        }

        $raw = file_get_contents($snapshotPath);
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException("Admin route snapshot is empty: {$snapshotPath}");
        }

        try {
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Admin route snapshot contains invalid JSON: {$snapshotPath}", previous: $exception);
        }

        if (! is_array($decoded) || ($decoded['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Admin route snapshot has invalid or missing format marker.');
        }

        $historicalSource = $decoded['historical_source'] ?? null;
        if (! is_string($historicalSource) || $historicalSource === '') {
            throw new RuntimeException('Admin route snapshot must define historical_source.');
        }

        $retired = $decoded['retired_from_p9'] ?? null;
        if (! is_array($retired) || ! array_is_list($retired)) {
            throw new RuntimeException('Admin route snapshot retired_from_p9 must be a list.');
        }
        $retiredNames = [];
        foreach ($retired as $name) {
            if (! is_string($name) || $name === '') {
                throw new RuntimeException('Admin route snapshot retired_from_p9 entries must be non-empty strings.');
            }
            $retiredNames[] = $name;
        }
        sort($retiredNames);

        $migrated = $decoded['migrated_from_p9'] ?? null;
        if (! is_array($migrated)) {
            throw new RuntimeException('Admin route snapshot migrated_from_p9 must be an object.');
        }
        $migratedMap = [];
        foreach ($migrated as $from => $to) {
            if (! is_string($from) || $from === '' || ! is_string($to) || $to === '') {
                throw new RuntimeException('Admin route snapshot migrated_from_p9 must map route names to route names.');
            }
            $migratedMap[$from] = $to;
        }
        ksort($migratedMap);

        $routes = $decoded['routes'] ?? null;
        if (! is_array($routes) || ! array_is_list($routes) || $routes === []) {
            throw new RuntimeException('Admin route snapshot routes list is missing or empty.');
        }

        $normalizedRoutes = [];
        foreach ($routes as $index => $route) {
            if (! is_array($route)
                || ! is_string($route['method'] ?? null) || $route['method'] === ''
                || ! is_string($route['uri'] ?? null) || $route['uri'] === ''
                || ! is_string($route['name'] ?? null) || $route['name'] === ''
                || ! is_string($route['action'] ?? null) || $route['action'] === '') {
                throw new RuntimeException("Admin route snapshot entry #{$index} must define method, uri, name, and action.");
            }
            $normalizedRoutes[] = [
                'method' => $route['method'],
                'uri' => $route['uri'],
                'name' => $route['name'],
                'action' => $route['action'],
            ];
        }

        self::assertUniqueNames($normalizedRoutes);
        self::sortRoutes($normalizedRoutes);

        return [
            'format' => self::FORMAT,
            'historical_source' => $historicalSource,
            'retired_from_p9' => array_values(array_unique($retiredNames)),
            'migrated_from_p9' => $migratedMap,
            'routes' => $normalizedRoutes,
        ];
    }

    /**
     * @param  list<string>  $retiredFromP9
     * @param  array<string, string>  $migratedFromP9
     * @param  list<array{method: string, uri: string, name: string, action: string}>  $routes
     */
    public static function renderSnapshot(
        array $retiredFromP9,
        array $migratedFromP9,
        array $routes,
        string $historicalSource = self::HISTORICAL_P9_RELATIVE_PATH,
    ): string {
        self::assertUniqueNames($routes);
        $sortedRoutes = $routes;
        self::sortRoutes($sortedRoutes);

        $sortedRetired = array_values(array_unique($retiredFromP9));
        sort($sortedRetired);

        $sortedMigrated = $migratedFromP9;
        ksort($sortedMigrated);

        $payload = [
            'format' => self::FORMAT,
            'historical_source' => $historicalSource,
            'retired_from_p9' => $sortedRetired,
            'migrated_from_p9' => (object) $sortedMigrated,
            'routes' => $sortedRoutes,
        ];

        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        )."\n";
    }

    /**
     * Сравнивает ожидаемый и фактический списки маршрутов по имени и показывает изменения каждого поля.
     *
     * @param  list<array{method: string, uri: string, name: string, action: string}>  $expected
     * @param  list<array{method: string, uri: string, name: string, action: string}>  $actual
     * @return array{
     *     added: list<array{method: string, uri: string, name: string, action: string}>,
     *     removed: list<array{method: string, uri: string, name: string, action: string}>,
     *     changed: list<array{name: string, fields: array<string, array{from: string, to: string}>}>
     * }
     */
    public static function diff(array $expected, array $actual): array
    {
        self::assertUniqueNames($expected);
        self::assertUniqueNames($actual);

        $expectedMap = [];
        foreach ($expected as $route) {
            $expectedMap[$route['name']] = $route;
        }

        $actualMap = [];
        foreach ($actual as $route) {
            $actualMap[$route['name']] = $route;
        }

        $added = [];
        $removed = [];
        $changed = [];

        foreach ($actualMap as $name => $route) {
            if (! array_key_exists($name, $expectedMap)) {
                $added[] = $route;

                continue;
            }

            $fields = [];
            foreach (['method', 'uri', 'action'] as $field) {
                if ($expectedMap[$name][$field] !== $route[$field]) {
                    $fields[$field] = [
                        'from' => $expectedMap[$name][$field],
                        'to' => $route[$field],
                    ];
                }
            }
            if ($fields !== []) {
                $changed[] = ['name' => $name, 'fields' => $fields];
            }
        }

        foreach ($expectedMap as $name => $route) {
            if (! array_key_exists($name, $actualMap)) {
                $removed[] = $route;
            }
        }

        self::sortRoutes($added);
        self::sortRoutes($removed);
        usort($changed, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return [
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
        ];
    }

    /**
     * @param  array{
     *     added: list<array{method: string, uri: string, name: string, action: string}>,
     *     removed: list<array{method: string, uri: string, name: string, action: string}>,
     *     changed: list<array{name: string, fields: array<string, array{from: string, to: string}>}>
     * }  $diff
     */
    public static function formatDiff(array $diff): string
    {
        $lines = [];
        foreach ($diff['added'] as $route) {
            $lines[] = "+ {$route['name']} [{$route['method']}] {$route['uri']} -> {$route['action']}";
        }
        foreach ($diff['removed'] as $route) {
            $lines[] = "- {$route['name']} [{$route['method']}] {$route['uri']} -> {$route['action']}";
        }
        foreach ($diff['changed'] as $entry) {
            $parts = [];
            foreach ($entry['fields'] as $field => $delta) {
                $parts[] = "{$field}: {$delta['from']} -> {$delta['to']}";
            }
            $lines[] = "~ {$entry['name']} (".implode(', ', $parts).')';
        }

        return implode("\n", $lines);
    }

    /**
     * Проверяет, что каждый маршрут из исторического снимка P9 либо сохранён, либо явно перенесён,
     * либо перечислен в `retired_from_p9`.
     *
     * @param  list<array{method: string, uri: string, name: string, action: string}>  $historicalRoutes
     * @param  array{
     *     retired_from_p9: list<string>,
     *     migrated_from_p9: array<string, string>,
     *     routes: list<array{method: string, uri: string, name: string, action: string}>
     * }  $snapshot
     * @return list<string>
     */
    public static function verifyHistoricalTransition(array $historicalRoutes, array $snapshot): array
    {
        $currentNames = array_fill_keys(array_column($snapshot['routes'], 'name'), true);
        $retiredNames = array_fill_keys($snapshot['retired_from_p9'], true);
        $historicalNames = array_fill_keys(array_column($historicalRoutes, 'name'), true);
        $violations = [];

        foreach ($historicalRoutes as $route) {
            $name = $route['name'];
            if (isset($retiredNames[$name])) {
                if (isset($currentNames[$name])) {
                    $violations[] = "Retired P9 route reappeared: {$name}";
                }

                continue;
            }
            if (isset($snapshot['migrated_from_p9'][$name])) {
                $target = $snapshot['migrated_from_p9'][$name];
                if (! isset($currentNames[$target])) {
                    $violations[] = "Migrated P9 route target missing: {$name} -> {$target}";
                }

                continue;
            }
            if (! isset($currentNames[$name])) {
                $violations[] = "Historical P9 route unaccounted for: {$name}";
            }
        }

        foreach ($snapshot['retired_from_p9'] as $name) {
            if (! isset($historicalNames[$name])) {
                $violations[] = "Unknown retired_from_p9 route: {$name}";
            }
        }
        foreach ($snapshot['migrated_from_p9'] as $from => $to) {
            if (! isset($historicalNames[$from])) {
                $violations[] = "Unknown migrated_from_p9 source route: {$from}";
            }
            if (! isset($currentNames[$to])) {
                $violations[] = "Unknown migrated_from_p9 target route: {$to}";
            }
        }

        return $violations;
    }

    /**
     * @param  list<array{method: string, uri: string, name: string, action: string}>  $routes
     */
    private static function sortRoutes(array &$routes): void
    {
        usort(
            $routes,
            static fn (array $a, array $b): int => [$a['uri'], $a['name'], $a['method'], $a['action']]
                <=> [$b['uri'], $b['name'], $b['method'], $b['action']],
        );
    }
}
