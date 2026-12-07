<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Проверяет production source на отсутствие retired engine классов и обходного direct transport. */
final class ProxymaOwnershipRules
{
    public const array RETIRED = [
        'Services/Procurement/Proxy/ProxyResolver', 'Services/Procurement/Proxy/RouteSelector', 'Services/Procurement/Proxy/RoutePolicy',
        'Services/Procurement/Network/HttpTransport', 'Services/Procurement/Network/OutboundExecutor',
        'Services/Procurement/Network/HealthReducer', 'Services/Procurement/Network/RequestClassifier',
        'Repositories/Procurement/Network/RouteRepository', 'Repositories/Procurement/Network/HealthRepository',
        'Services/Procurement/Proxyma/CallerAttemptGate',
        'Filament/Pages/NetworkRouteProfilesPage', 'Filament/Resources/Procurement/Crawler/Proxies/ProxyResource',
    ];

    /** @return list<string> */
    public static function violations(string $path, string $source): array
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
        $finder = new NodeFinder;
        $errors = [];
        $migration = str_starts_with($path, 'database/migrations/');
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $dependencies = PlatformSourceRules::inspect($source)['dependencies'];
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $import) {
                $dependencies[] = $group->prefix->toString().'\\'.$import->name->toString();
            }
        }
        foreach (self::RETIRED as $retired) {
            if (str_contains($code, 'App\\'.str_replace('/', '\\', $retired)) || in_array('App\\'.str_replace('/', '\\', $retired), $dependencies, true)) {
                $errors[] = 'retired_runtime_reference';
            }
        }
        if (! $migration && preg_match('~^(?:app/Services/(?:Procurement|Platforms|Llm)/|app/Notifications/)~', $path)) {
            $approvedCurl = $path === 'app/Services/Procurement/Proxyma/Transport/AgeltoPhysicalHttpTransport.php';
            if (array_intersect($dependencies, ['Illuminate\\Support\\Facades\\Http', 'Illuminate\\Http\\Client\\PendingRequest', 'GuzzleHttp\\Client', 'GuzzleHttp\\ClientInterface', 'Psr\\Http\\Client\\ClientInterface']) !== []
                || preg_match('/(?:Facades\\\\Http|PendingRequest|GuzzleHttp\\\\Client\b|\b(?:dns_get_record|stream_socket_client|fsockopen)\s*\()/i', $code)
                || (! $approvedCurl && preg_match('/\bcurl_[a-z_]+\s*\(/i', $code))) {
                $errors[] = 'direct_transport';
            }
        }

        return array_values(array_unique($errors));
    }
}
