<?php

declare(strict_types=1);

use BrowseHub\ProxymaBridge\Contracts\CatalogAuthRunner;
use Database\Seeders\Platforms\Eis\EisCrawlerProxySeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Security\SecretResolver;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Never print secret values, references, hostnames or exception payloads.
try {
    if (! preg_match('/^(pxmseed_[a-z0-9_]+|agelto_eis2025)$/D', DB::scalar('select current_database()'))) {
        throw new RuntimeException;
    }
    DB::statement('SET default_transaction_read_only TO on');
    $entries = EisCrawlerProxySeeder::parseProxyListJson(stream_get_contents(STDIN));
    $tenant = TenantKey::system();
    $routes = DB::table('pxm_routes')->where('kind', 'proxy')->get();
    $resolved = $matched = $retired = 0;
    $valid = count($entries) === 7 && $routes->count() === 13;
    foreach ($routes as $route) {
        $key = 'profile:'.substr($route->route_key, 4);
        $entry = $entries[$key] ?? null;
        $valid = $valid && ($entry !== null) === (bool) $route->enabled;
        $ok = app(CatalogAuthRunner::class)->runWithCatalogReadAccess(static function () use ($route, $tenant, $entry, &$resolved, &$retired): bool {
            $endpoint = app(CatalogQueries::class)->findEndpoint($tenant, new Uuid($route->endpoint_id));
            $secret = app(SecretResolver::class)->resolve($endpoint->credential, $tenant);
            if ($endpoint->isRetired()) {
                $retired++;

                return $secret === null && ! $route->enabled;
            }
            if ($secret === null) {
                return false;
            }
            $resolved++;

            return $entry === null || ($entry['user'] === $secret->username
                && hash_equals($entry['pass'], $secret->revealSecret())
                && $entry['host'] === $endpoint->host
                && $entry['port'] === $endpoint->port
                && $entry['protocol'] === $endpoint->protocol);
        });
        if ($entry !== null && $ok) {
            $matched++;
            unset($entries[$key]);
        }
        $valid = $valid && $ok;
    }
    printf("resolved=%d retired=%d matched=%d\n", $resolved, $retired, $matched);
    exit($valid && $retired === 1 && $resolved === 12 && $entries === [] ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Proxy verification failed. Check database, catalog, secret key and JSON.\n");
    exit(1);
}
