<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Tests\Support\Admin\AdminRouteInventory;

test('runtime admin routes match committed snapshot and preserve historical P9 transition', function (): void {
    Artisan::call('route:list', [
        '--path' => 'admin',
        '--json' => true,
    ]);

    $runtimeRoutes = AdminRouteInventory::collectFromJson(Artisan::output());
    $snapshot = AdminRouteInventory::loadSnapshot(base_path(AdminRouteInventory::SNAPSHOT_RELATIVE_PATH));
    $historical = AdminRouteInventory::parseHistoricalP9Matrix(
        (string) file_get_contents(base_path(AdminRouteInventory::HISTORICAL_P9_RELATIVE_PATH)),
    );

    $transitionViolations = AdminRouteInventory::verifyHistoricalTransition($historical, $snapshot);
    expect($transitionViolations)->toBe([]);

    $diff = AdminRouteInventory::diff($snapshot['routes'], $runtimeRoutes);
    expect($diff)->toBe(
        ['added' => [], 'removed' => [], 'changed' => []],
        "Маршруты панели /admin отличаются от снимка:\n".AdminRouteInventory::formatDiff($diff),
    );

    $uris = array_column($runtimeRoutes, 'uri');
    expect(array_values(array_filter($uris, static fn (string $uri): bool => str_starts_with($uri, 'admin/ai/'))))
        ->not->toBe([])
        ->and($uris)->toContain('admin/proxyma/attempts', 'admin/workstations');
});
