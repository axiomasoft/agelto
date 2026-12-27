<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\Parser;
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

    /** @var list<string> */
    private const array DIRECT_HTTP_DEPENDENCIES = [
        'Illuminate\\Support\\Facades\\Http',
        'Illuminate\\Http\\Client\\Factory',
        'Illuminate\\Http\\Client\\PendingRequest',
        'GuzzleHttp\\Client',
        'GuzzleHttp\\ClientInterface',
        'Psr\\Http\\Client\\ClientInterface',
    ];

    private static ?Parser $parser = null;

    private static function parser(): Parser
    {
        return self::$parser ??= (new ParserFactory)->createForNewestSupportedVersion();
    }

    /** @return list<string> */
    public static function violations(string $path, string $source): array
    {
        $nodes = null;
        $finder = null;
        $errors = [];
        $migration = str_starts_with($path, 'database/migrations/');
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $inspection = PlatformSourceRules::inspect($source);
        $dependencies = $inspection['dependencies'];
        if ($inspection['group_use'] || preg_match('/\buse\s+[^;]*\{/', $code) === 1) {
            $nodes = self::parser()->parse($source) ?? [];
            $finder = new NodeFinder;
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\GroupUse::class) as $group) {
                foreach ($group->uses as $import) {
                    $dependencies[] = $group->prefix->toString().'\\'.$import->name->toString();
                }
            }
        }
        foreach (self::RETIRED as $retired) {
            if (str_contains($code, 'App\\'.str_replace('/', '\\', $retired)) || in_array('App\\'.str_replace('/', '\\', $retired), $dependencies, true)) {
                $errors[] = 'retired_runtime_reference';
            }
        }
        if (! $migration && preg_match('~^(?:app/Services/(?:Procurement|Platforms|Llm)/|app/Notifications/|app/Support/)~', $path)) {
            $isUnixSocketNotifier = $path === 'app/Support/Process/SupervisorSocketNotifier.php'
                && preg_match('/stream_socket_client\s*\(\s*[\'"]udg:\/\//i', $code) === 1
                && preg_match('/stream_socket_client\s*\(\s*(?![\'"]udg:\/\/)/i', $code) !== 1;
            $directNetworkPattern = $isUnixSocketNotifier
                ? '/(?:Facades\\\\Http|\bPendingRequest\b|Illuminate\\\\Http\\\\Client\\\\Factory\b|GuzzleHttp\\\\Client\b|\b(?:dns_get_record|fsockopen)\s*\()/i'
                : '/(?:Facades\\\\Http|\bPendingRequest\b|Illuminate\\\\Http\\\\Client\\\\Factory\b|GuzzleHttp\\\\Client\b|\b(?:dns_get_record|stream_socket_client|fsockopen)\s*\()/i';
            $hasCurlCalls = preg_match('/\bcurl_[a-z_]+\s*\(/i', $code) === 1;
            $curlPermitted = false;
            if ($hasCurlCalls && $path === 'app/Services/Procurement/Proxyma/Transport/StreamingCurlPhysicalTransport.php') {
                $nodes ??= self::parser()->parse($source) ?? [];
                $curlPermitted = self::isVerifiedSealedPhysicalTransport($path, $nodes, $dependencies, $code);
            }

            if (array_intersect($dependencies, self::DIRECT_HTTP_DEPENDENCIES) !== []
                || preg_match($directNetworkPattern, $code)
                || ($hasCurlCalls && ! $curlPermitted)) {
                $errors[] = 'direct_transport';
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Verifies that the consumer streaming adapter strictly implements Proxyma's
     * PhysicalTransport contract and only dispatches WireSealer-verified requests.
     *
     * Locked vendor/axiomasoft/proxyma-core constraint: WireBody::fromStream() buffers
     * streams into PHP RAM via stream_get_contents() and PhysicalHttpTransport only sets
     * CURLOPT_POSTFIELDS => $wire->request->body->bytes() (no WireBody::fromFile() or
     * CURLOPT_INFILE / CURLOPT_READFUNCTION support). This single path is kept strictly
     * sealed (WireSealer::verify() verified before curl_multi_exec) until proxyma-core
     * adds native file/stream upload support.
     *
     * @param  list<Node\Stmt>  $nodes
     * @param  list<string>  $dependencies
     */
    private static function isVerifiedSealedPhysicalTransport(string $path, array $nodes, array $dependencies, string $code): bool
    {
        if ($path !== 'app/Services/Procurement/Proxyma/Transport/StreamingCurlPhysicalTransport.php') {
            return false;
        }
        if (preg_match('/\bcurl_exec\s*\(/i', $code) === 1) {
            return false;
        }
        if (! in_array('Proxyma\\Contracts\\Execution\\PhysicalTransport', $dependencies, true)
            || ! in_array('Proxyma\\Application\\Execution\\WireSealer', $dependencies, true)
            || ! in_array('Proxyma\\Domain\\Execution\\AuthorizedWireRequest', $dependencies, true)) {
            return false;
        }

        $finder = new NodeFinder;
        $namespaces = $finder->findInstanceOf($nodes, Node\Stmt\Namespace_::class);
        if (count($namespaces) !== 1 || $namespaces[0]->name?->toString() !== 'App\\Services\\Procurement\\Proxyma\\Transport') {
            return false;
        }

        $classes = $finder->findInstanceOf($nodes, Node\Stmt\Class_::class);
        if (count($classes) !== 1) {
            return false;
        }
        $class = $classes[0];
        if (! $class->isFinal() || ! $class->isReadonly() || $class->extends !== null || $class->name?->toString() !== 'StreamingCurlPhysicalTransport') {
            return false;
        }
        if (! array_any($class->implements, static fn (Node\Name $iface): bool => $iface->getLast() === 'PhysicalTransport')) {
            return false;
        }

        $allCurlCalls = self::curlCallsIn($nodes, $finder);
        if ($allCurlCalls === []) {
            return false;
        }

        $allowedMethodCurlCalls = 0;
        $sendOnce = null;
        $hasOptionsMethod = false;
        foreach ($class->getMethods() as $method) {
            $name = $method->name->toString();
            if ($method->isPublic()) {
                if (! in_array($name, ['__construct', 'sendOnce'], true) || $method->isStatic()) {
                    return false;
                }
            } elseif (! $method->isPrivate()) {
                return false;
            }
            if ($name === 'sendOnce') {
                $sendOnce = $method;
            }
            if ($name === 'options' && $method->isPrivate()) {
                $hasOptionsMethod = true;
            }
            if ($name === 'sendOnce' || $method->isPrivate()) {
                $methodCurlCalls = self::curlCallsIn([$method], $finder);
                foreach ($methodCurlCalls as $call) {
                    if ($call->name instanceof Node\Name && strtolower($call->name->toString()) === 'curl_init' && $call->args !== []) {
                        return false;
                    }
                }
                $allowedMethodCurlCalls += count($methodCurlCalls);
            }
        }

        if ($allowedMethodCurlCalls !== count($allCurlCalls) || $sendOnce === null || ! $hasOptionsMethod) {
            return false;
        }
        if (count($sendOnce->params) !== 1 || ! ($sendOnce->params[0]->type instanceof Node\Name) || $sendOnce->params[0]->type->getLast() !== 'AuthorizedWireRequest') {
            return false;
        }

        $methodCallsInSendOnce = array_map(
            static fn (Node\Expr\MethodCall $call): string => $call->name instanceof Node\Identifier ? $call->name->toString() : '',
            $finder->findInstanceOf([$sendOnce], Node\Expr\MethodCall::class),
        );
        $propsInSendOnce = array_map(
            static fn (Node\Expr\PropertyFetch $fetch): string => $fetch->name instanceof Node\Identifier ? $fetch->name->toString() : '',
            $finder->findInstanceOf([$sendOnce], Node\Expr\PropertyFetch::class),
        );

        foreach (['assertOutsideTransaction', 'verify', 'consume'] as $requiredCall) {
            if (! in_array($requiredCall, $methodCallsInSendOnce, true)) {
                return false;
            }
        }
        if (! in_array('prepared', $propsInSendOnce, true) || ! in_array('sealer', $propsInSendOnce, true)) {
            return false;
        }

        foreach (['CURLOPT_FOLLOWLOCATION => false', 'CURLOPT_MAXREDIRS => 0', 'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2', 'CURLOPT_RESOLVE'] as $requiredOption) {
            if (! str_contains($code, $requiredOption)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<Node>  $scope
     * @return list<Node\Expr\FuncCall>
     */
    private static function curlCallsIn(array $scope, NodeFinder $finder): array
    {
        return array_values(array_filter(
            $finder->findInstanceOf($scope, Node\Expr\FuncCall::class),
            static fn (Node\Expr\FuncCall $call): bool => $call->name instanceof Node\Name && str_starts_with(strtolower($call->name->toString()), 'curl_'),
        ));
    }
}
