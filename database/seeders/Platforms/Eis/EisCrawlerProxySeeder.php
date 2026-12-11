<?php

declare(strict_types=1);

namespace Database\Seeders\Platforms\Eis;

use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Database\SchemaTables;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Catalog\RotateCredentials;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use Ramsey\Uuid\Uuid as NamedUuid;

final class EisCrawlerProxySeeder extends Seeder
{
    public const string SERVICE = 'ЕИС — RU CSV audit';

    public const string DEFAULT_PROXY_LIST_RELATIVE_PATH = 'proxies/list.json';

    public function __construct(
        private readonly ?string $proxyListPath = null,
    ) {}

    public function run(): void
    {
        $operator = env('EIS_PROXY_SEED_OPERATOR');
        if ($operator === null) {
            $profiles = DB::table(PackageSchema::tables()['route_profiles'])->where('tenant_key', TenantKey::SYSTEM)
                ->whereIn('profile_key', ['eis.audit', 'default'])->whereNull('retired_at')->count();
            if ($profiles !== 2) {
                throw new \RuntimeException('Specify EIS_PROXY_SEED_OPERATOR to install the proxy catalog.');
            }

            return;
        }
        if (! is_string($operator) || ! ctype_digit($operator) || ! Auth::onceUsingId($operator)) {
            throw new \RuntimeException('A valid proxy catalog operator is required.');
        }
        try {
            $this->install($operator);
        } finally {
            Auth::forgetGuards();
        }
    }

    private function install(string $operator): void
    {
        $tenant = TenantKey::system();
        $catalog = app(CatalogCommands::class);
        $origin = CanonicalOrigin::fromUrl(config()->string('platforms.eis.endpoints.listing.url'));
        $routes = [];
        $entries = $this->loadProxyEntries();
        $actor = static fn (string $key, int $revision = 0): CatalogMutationActor => new CatalogMutationActor(
            $operator, 'Initial EIS catalog', $revision, 'eis-install:'.$key);
        foreach ($entries as $identityKey => $entry) {
            $endpoint = self::id('endpoint:'.$identityKey);
            $route = self::id('route:'.$identityKey);
            $routeName = $entry['browser_profile'] !== null
                ? 'eis.'.$entry['browser_profile']
                : 'eis.'.$route->value;
            $egressKey = $entry['browser_profile'] !== null
                ? 'eis-socks:'.$entry['browser_profile']
                : 'eis-socks:'.$route->value;
            $egress = EgressIdentity::conservativePool($egressKey);
            $catalog->upsertEndpoint(new UpsertEndpointCommand($endpoint, $tenant, $entry['protocol'],
                $entry['host'], $entry['port'], null, $actor('endpoint:'.$endpoint->value)));
            app(RotateCredentials::class)->handle($endpoint, $tenant, $entry['user'], $entry['pass'],
                $actor('credential:'.$endpoint->value, 1));
            $budgets = [
                $this->budget('origin_budget', $origin->budgetScopeKey()),
                $this->budget('route_origin_budget', $origin->routeScopeKey($route)),
                $this->budget('egress_origin_budget', $origin->egressScopeKey($egress)),
            ];
            $catalog->upsertRoute(new UpsertRouteCommand($route, $tenant, $routeName, RouteKind::Proxy,
                $endpoint, true, $egress, 'eis-proxy-provider', false, $actor('route:'.$route->value), $budgets));
            $routes[] = $route;

            if ($entry['browser_profile'] !== null) {
                $this->syncDesktopProfileBindings($entry['browser_profile'], $route->value);
            }
        }
        $keys = array_unique(['eis.audit', config()->string('outbound.routing.default_profile'), ...config()->array('platforms.eis.stage_route_profiles')]);
        foreach ($keys as $key) {
            if (! is_string($key)) {
                throw new \RuntimeException('Expected EIS profile key.');
            }
            $catalog->upsertProfile(new UpsertRouteProfileCommand(self::id('profile:'.$key), $tenant, $key,
                $routes, 'uniform_random', $actor('profile:'.$key)));
        }
        // A newly installed target and route start with unknown health. The first canary
        // needs its own mandatory scope in addition to the three ordinary limits.
        $default = config()->string('outbound.routing.default_profile');
        $probe = new BudgetConstraint($origin->probeScopeKey(),
            (int) ceil(60_000_000 / config()->integer('outbound.probe_budget.rate_per_minute')),
            config()->integer('outbound.probe_budget.burst'), config()->integer('outbound.probe_budget.max_inflight'), mandatory: true);
        $catalog->upsertProfile(new UpsertRouteProfileCommand(self::id('profile:'.$default), $tenant, $default,
            $routes, 'uniform_random', $actor('probe-budget:'.$default, 1), [$probe]));
        $crawler = DB::table('prc_crawlers as c')->join('prc_registries as r', 'r.id', '=', 'c.registry_id')
            ->join('prc_platforms as p', 'p.id', '=', 'r.platform_id')
            ->where('p.code', 'eis')->where('r.code', 'fz44')->where('c.name', 'ЕИС 44-ФЗ — архив 2025 (завершённые)')
            ->sole(['c.id']);
        $subject = new SubjectRef($tenant, 'crawler', (string) $crawler->id);
        foreach (['listing', 'detail'] as $stage) {
            $key = config()->string('platforms.eis.stage_route_profiles.'.$stage);
            app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand($subject, self::id('profile:'.$key),
                'eis.archive', $actor('binding:'.$subject->id.':'.$stage, 0), 'agelto.acquisition', $stage));
        }
    }

    private function budget(string $kind, string $key): BudgetConstraint
    {
        $base = 'platforms.eis.budgets.'.$kind;

        return new BudgetConstraint($key, (int) ceil(60_000_000 / config()->integer($base.'.rate_per_minute')),
            config()->integer($base.'.burst'), config()->integer($base.'.max_inflight'), mandatory: true);
    }

    private static function id(string $key): Uuid
    {
        return new Uuid(NamedUuid::uuid5(NamedUuid::NAMESPACE_URL, 'agelto:eis:'.$key)->toString());
    }

    /**
     * Загружает список прокси из JSON-файла (`resources/proxies/list.json`).
     *
     * @return array<string, array{protocol: ProxyProtocol, host: string, port: int, user: string, pass: string, browser_profile: ?string}>
     */
    private function loadProxyEntries(): array
    {
        $path = $this->proxyListPath ?? resource_path(self::DEFAULT_PROXY_LIST_RELATIVE_PATH);
        if (! is_file($path) || ! is_readable($path)) {
            throw new \RuntimeException("Proxy list JSON file not found or unreadable: {$path}");
        }

        $raw = file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            throw new \RuntimeException("Proxy list JSON file is empty: {$path}");
        }

        return self::parseProxyListJson($raw);
    }

    /**
     * Разбирает JSON-манифест прокси.
     *
     * Поддерживаются два формата элемента в `"proxies"`:
     * - структурированный: `{"browser_profile": "eis-1", "protocol": "socks5", "host": "...", "port": 9999, "username": "...", "password": "...", "enabled": true}`;
     * - универсальный URL: `{"browser_profile": "eis-1", "url": "socks5://user:pass@host:port", "enabled": true}` или строка `"socks5://..."`.
     *
     * Если указан `browser_profile` (или `browser_profile_id`), он выступает стабильным ключом
     * маршрута/endpoint'а: смена IP/порта/учётных данных обновляет тот же маршрут и не создаёт новый профиль.
     *
     * @return array<string, array{protocol: ProxyProtocol, host: string, port: int, user: string, pass: string, browser_profile: ?string}>
     */
    public static function parseProxyListJson(string $json): array
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Invalid proxy list JSON: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($decoded) || ! isset($decoded['proxies']) || ! is_array($decoded['proxies'])) {
            throw new \RuntimeException('Proxy list JSON must contain a "proxies" array.');
        }

        $entries = [];
        $seenProfiles = [];
        foreach ($decoded['proxies'] as $item) {
            $browserProfile = null;
            if (is_string($item)) {
                $parsed = self::parseProxyUrl($item);
            } elseif (is_array($item)) {
                if (($item['enabled'] ?? true) === false) {
                    continue;
                }
                $browserProfile = self::parseBrowserProfile($item);
                if (array_key_exists('url', $item)) {
                    if (! is_string($item['url'])) {
                        throw new \RuntimeException('Proxy "url" must be a string.');
                    }
                    $parsed = self::parseProxyUrl($item['url']);
                } else {
                    $parsed = self::parseStructuredProxyEntry($item);
                }
            } else {
                throw new \RuntimeException('Invalid proxy entry format in JSON.');
            }

            if ($browserProfile !== null) {
                if (isset($seenProfiles[$browserProfile])) {
                    throw new \RuntimeException("Duplicate browser_profile in proxy list: {$browserProfile}");
                }
                $seenProfiles[$browserProfile] = true;
                $key = 'profile:'.$browserProfile;
            } else {
                $key = $parsed['protocol']->value.'://'.strtolower($parsed['host']).':'.$parsed['port'];
            }

            $entries[$key] = [...$parsed, 'browser_profile' => $browserProfile];
        }

        if ($entries === []) {
            throw new \RuntimeException('Expected at least one enabled authenticated proxy endpoint.');
        }

        ksort($entries);

        return $entries;
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private static function parseBrowserProfile(array $item): ?string
    {
        $raw = $item['browser_profile'] ?? $item['browser_profile_id'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_string($raw)) {
            throw new \RuntimeException('Proxy "browser_profile" must be a string.');
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 48 || preg_match('/^[A-Za-z0-9._-]+$/', $trimmed) !== 1) {
            throw new \RuntimeException("Invalid browser_profile value: {$raw}");
        }

        return $trimmed;
    }

    private function syncDesktopProfileBindings(string $browserProfile, string $routeId): void
    {
        $workstationIds = DB::table(SchemaTables::table('workstations'))
            ->where('enabled', true)
            ->pluck('id');

        if ($workstationIds->isEmpty()) {
            return;
        }

        $sync = app(WorkstationSyncService::class);
        foreach ($workstationIds as $workstationId) {
            if (! is_string($workstationId) || $workstationId === '') {
                continue;
            }
            $sync->bindProfile(
                workstationId: $workstationId,
                profileName: $browserProfile,
                routeRef: $routeId,
                namespace: 'eis',
            );
        }
    }

    /**
     * @return array{protocol: ProxyProtocol, host: string, port: int, user: string, pass: string}
     */
    private static function parseProxyUrl(string $url): array
    {
        $p = parse_url(trim($url));
        $scheme = is_array($p) ? strtolower((string) ($p['scheme'] ?? '')) : '';
        $protocol = self::resolveProtocol($scheme);

        if (! is_array($p) || $protocol === null || ! isset($p['host'], $p['port'], $p['user'], $p['pass'])
            || $p['host'] === '' || $p['user'] === '' || $p['pass'] === ''
            || isset($p['path']) || isset($p['query']) || isset($p['fragment'])) {
            throw new \RuntimeException('Expected authenticated HTTP/HTTPS/SOCKS5 proxy endpoints.');
        }

        return [
            'protocol' => $protocol,
            'host' => $p['host'],
            'port' => $p['port'],
            'user' => rawurldecode($p['user']),
            'pass' => rawurldecode($p['pass']),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array{protocol: ProxyProtocol, host: string, port: int, user: string, pass: string}
     */
    private static function parseStructuredProxyEntry(array $item): array
    {
        $rawProtocol = is_string($item['protocol'] ?? null) ? strtolower(trim($item['protocol'])) : '';
        $protocol = self::resolveProtocol($rawProtocol);
        $host = is_string($item['host'] ?? null) ? trim($item['host']) : '';
        $rawPort = $item['port'] ?? null;
        $port = is_int($rawPort) ? $rawPort : (is_string($rawPort) && ctype_digit($rawPort) ? (int) $rawPort : 0);
        $user = is_string($item['username'] ?? null) ? $item['username'] : '';
        $pass = is_string($item['password'] ?? null) ? $item['password'] : '';

        if ($protocol === null || $host === '' || $port < 1 || $port > 65535 || $user === '' || $pass === '') {
            throw new \RuntimeException('Expected structured proxy entry with protocol (http/https/socks5), host, port, username, and password.');
        }

        return [
            'protocol' => $protocol,
            'host' => $host,
            'port' => $port,
            'user' => $user,
            'pass' => $pass,
        ];
    }

    private static function resolveProtocol(string $scheme): ?ProxyProtocol
    {
        return match ($scheme) {
            'http' => ProxyProtocol::Http,
            'https' => ProxyProtocol::Https,
            'socks5' => ProxyProtocol::Socks5,
            default => null,
        };
    }
}
