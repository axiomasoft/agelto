<?php

declare(strict_types=1);

use Tests\Support\Admin\AdminRouteInventory;

test('collectFromJson сортирует записи и отклоняет дубликаты имён до построения словаря', function (): void {
    $json = json_encode([
        ['method' => 'GET|HEAD', 'uri' => 'admin/zeta', 'name' => 'admin.zeta', 'action' => 'App\Z'],
        ['method' => 'GET|HEAD', 'uri' => 'admin/alpha', 'name' => 'admin.alpha', 'action' => 'App\A'],
    ], JSON_THROW_ON_ERROR);

    $routes = AdminRouteInventory::collectFromJson($json);
    expect(array_column($routes, 'name'))->toBe(['admin.alpha', 'admin.zeta']);

    $dupJson = json_encode([
        ['method' => 'GET|HEAD', 'uri' => 'admin/a', 'name' => 'admin.dup', 'action' => 'App\A'],
        ['method' => 'POST', 'uri' => 'admin/b', 'name' => 'admin.dup', 'action' => 'App\B'],
    ], JSON_THROW_ON_ERROR);

    expect(static fn () => AdminRouteInventory::collectFromJson($dupJson))
        ->toThrow(RuntimeException::class, 'Duplicate admin route names detected: admin.dup');
});

test('diff обнаруживает добавление, удаление, замену при прежнем числе и смену полей', function (): void {
    $expected = [
        ['method' => 'GET|HEAD', 'uri' => 'admin/old', 'name' => 'admin.old', 'action' => 'App\Old'],
        ['method' => 'GET|HEAD', 'uri' => 'admin/edit', 'name' => 'admin.edit', 'action' => 'App\EditV1'],
    ];
    $actual = [
        ['method' => 'GET|HEAD', 'uri' => 'admin/new', 'name' => 'admin.new', 'action' => 'App\New'],
        ['method' => 'POST', 'uri' => 'admin/edit-v2', 'name' => 'admin.edit', 'action' => 'App\EditV2'],
    ];

    $diff = AdminRouteInventory::diff($expected, $actual);

    expect($diff)->toBe([
        'added' => [['method' => 'GET|HEAD', 'uri' => 'admin/new', 'name' => 'admin.new', 'action' => 'App\New']],
        'removed' => [['method' => 'GET|HEAD', 'uri' => 'admin/old', 'name' => 'admin.old', 'action' => 'App\Old']],
        'changed' => [[
            'name' => 'admin.edit',
            'fields' => [
                'method' => ['from' => 'GET|HEAD', 'to' => 'POST'],
                'uri' => ['from' => 'admin/edit', 'to' => 'admin/edit-v2'],
                'action' => ['from' => 'App\EditV1', 'to' => 'App\EditV2'],
            ],
        ]],
    ]);

    $text = AdminRouteInventory::formatDiff($diff);
    expect($text)
        ->toContain('+ admin.new')
        ->toContain('- admin.old')
        ->toContain('~ admin.edit (method: GET|HEAD -> POST, uri: admin/edit -> admin/edit-v2, action: App\EditV1 -> App\EditV2)');
});

test('сериализация снимка детерминирована и verifyHistoricalTransition ловит неучтённый маршрут', function (): void {
    $routes = [
        ['method' => 'GET|HEAD', 'uri' => 'admin/b', 'name' => 'admin.b', 'action' => 'App\B'],
        ['method' => 'GET|HEAD', 'uri' => 'admin/a', 'name' => 'admin.a', 'action' => 'App\A'],
    ];
    $first = AdminRouteInventory::renderSnapshot(['admin.r2', 'admin.r1'], ['admin.m' => 'admin.b'], $routes);
    $second = AdminRouteInventory::renderSnapshot(['admin.r1', 'admin.r2'], ['admin.m' => 'admin.b'], array_reverse($routes));

    expect($first)->toBe($second);

    $historical = [
        ['method' => 'GET|HEAD', 'uri' => 'admin/a', 'name' => 'admin.a', 'action' => 'App\A'],
        ['method' => 'GET|HEAD', 'uri' => 'admin/lost', 'name' => 'admin.lost', 'action' => 'App\Lost'],
    ];
    $snapshot = [
        'retired_from_p9' => [],
        'migrated_from_p9' => [],
        'routes' => $routes,
    ];

    expect(AdminRouteInventory::verifyHistoricalTransition($historical, $snapshot))
        ->toBe(['Historical P9 route unaccounted for: admin.lost']);
});
