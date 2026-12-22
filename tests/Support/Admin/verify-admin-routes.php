<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Admin\AdminRouteInventory;

$root = dirname(__DIR__, 3);
require_once $root.'/vendor/autoload.php';
require_once __DIR__.'/AdminRouteInventory.php';

$mode = $argv[1] ?? '--check';
if (count($argv) > 2 || ! in_array($mode, ['--check', '--write', '--render'], true)) {
    fwrite(STDERR, "usage: verify-admin-routes.php [--check|--write|--render]\n");
    exit(64);
}

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel renders uncaught console exceptions without setting this standalone script's exit code.
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure->getMessage().PHP_EOL);
    exit(1);
});

if (Artisan::call('route:list', [
    '--path' => 'admin',
    '--json' => true,
]) !== 0) {
    fwrite(STDERR, "Cannot list admin routes.\n");
    exit(1);
}

$actualRoutes = AdminRouteInventory::collectFromJson(Artisan::output());
$snapshotPath = $root.'/'.AdminRouteInventory::SNAPSHOT_RELATIVE_PATH;
$historicalPath = $root.'/'.AdminRouteInventory::HISTORICAL_P9_RELATIVE_PATH;
$historicalRoutes = AdminRouteInventory::parseHistoricalP9Matrix((string) file_get_contents($historicalPath));

$defaultRetired = [
    'filament.admin.pages.crawler-proxy-settings',
    'filament.admin.resources.procurement.crawler.proxies.index',
    'filament.admin.resources.procurement.crawler.proxies.create',
    'filament.admin.resources.procurement.crawler.proxies.edit',
    'filament.admin.resources.direct-grants.index',
    'filament.admin.resources.direct-grants.create',
    'filament.admin.pages.doctor-page',
    'filament.admin.resources.roles.index',
    'filament.admin.resources.roles.create',
    'filament.admin.resources.roles.edit',
    'filament.admin.resources.procurement.crawler.source-incidents.index',
    'filament.admin.resources.procurement.crawler.source-circuits.edit',
    'filament.admin.resources.procurement.crawler.source-circuits.index',
    'filament.admin.resources.procurement.crawler.runs.index',
    'filament.admin.resources.procurement.crawler.runs.view',
    'filament.admin.resources.procurement.ai.llm-routes.index',
    'filament.admin.resources.procurement.ai.llm-routes.create',
    'filament.admin.resources.procurement.ai.llm-routes.edit',
];

$defaultMigrated = [];
foreach ($historicalRoutes as $route) {
    if (in_array($route['name'], $defaultRetired, true)) {
        continue;
    }
    if (preg_match('~^admin/procurement/ai/(providers|llm-models|llm-accounts|execution-targets|llm-routing-policies|prompts)(/|$)~', $route['uri'])) {
        $defaultMigrated[$route['name']] = str_replace('resources.procurement.ai.', 'resources.ai.', $route['name']);
    }
}

if ($mode === '--write' || $mode === '--render') {
    $retired = $defaultRetired;
    $migrated = $defaultMigrated;
    if (is_file($snapshotPath)) {
        $existing = AdminRouteInventory::loadSnapshot($snapshotPath);
        $retired = $existing['retired_from_p9'];
        $migrated = $existing['migrated_from_p9'];
    }

    $rendered = AdminRouteInventory::renderSnapshot($retired, $migrated, $actualRoutes);
    if ($mode === '--render') {
        echo $rendered;
        exit(0);
    }

    if (file_put_contents($snapshotPath, $rendered) !== strlen($rendered)) {
        fwrite(STDERR, "Cannot write admin route snapshot.\n");
        exit(1);
    }

    echo json_encode([
        'mode' => 'write',
        'snapshot' => AdminRouteInventory::SNAPSHOT_RELATIVE_PATH,
        'count' => count($actualRoutes),
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(0);
}

$snapshot = AdminRouteInventory::loadSnapshot($snapshotPath);
$transitionViolations = AdminRouteInventory::verifyHistoricalTransition($historicalRoutes, $snapshot);
$diff = AdminRouteInventory::diff($snapshot['routes'], $actualRoutes);
$hasDiff = $diff['added'] !== [] || $diff['removed'] !== [] || $diff['changed'] !== [];

if ($transitionViolations !== [] || $hasDiff) {
    if ($transitionViolations !== []) {
        fwrite(STDERR, "Historical P9 transition violations:\n- ".implode("\n- ", $transitionViolations).PHP_EOL);
    }
    if ($hasDiff) {
        fwrite(STDERR, 'Admin routes differ from '.AdminRouteInventory::SNAPSHOT_RELATIVE_PATH.":\n".AdminRouteInventory::formatDiff($diff).PHP_EOL);
    }
    exit(1);
}

echo json_encode([
    'mode' => 'check',
    'snapshot' => AdminRouteInventory::SNAPSHOT_RELATIVE_PATH,
    'count' => count($actualRoutes),
    'status' => 'ok',
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
