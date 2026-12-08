<?php

declare(strict_types=1);

namespace Proxyma\Tests\Support;

use DateTimeImmutable;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Admission\DemandWait;
use Proxyma\Domain\Catalog\CredentialRef;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\UpsertTargetCommand;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\OperationCorrelation;
use Proxyma\Domain\Execution\OwnerRef;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResolvedSecret;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\RouteSelection;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\ScheduledPermit;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireBody;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Infrastructure\Database\DatabaseClock;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Proxyma\Infrastructure\Http\TlsTrust;
use ReflectionClass;
use Tests\Support\ProcessCore\ProxymaReplay\WireServer;

trait PhysicalFixtures
{
    /** @return list<string> */
    protected function openResponseSinks(): array
    {
        $paths = [];
        foreach (glob('/proc/self/fd/*') ?: [] as $descriptor) {
            $target = @readlink($descriptor);
            if (is_string($target) && str_starts_with($target, sys_get_temp_dir().'/php')) {
                $paths[] = $target;
            }
        }
        sort($paths);

        return $paths;
    }

    protected function initializePhysicalFixture(): void
    {
        $this->initializeQuotaFixture();
        $this->socket = new WireServer;
        $this->transport = $this->app->make(PhysicalHttpTransport::class);
        $this->socketWorkers = [];
    }

    protected function physicalPrepared(string $path = '/ok', string $listener = 'http', ?string $proxyListener = null,
        bool $trustOrigin = true, bool $trustProxy = true, ?string $password = null, ?RequestTimeoutPolicy $timeouts = null,
        ?string $originBundle = null, bool $pinProxy = true, int $proxyPortOffset = 0,
        ?ResponseProfile $responseProfile = null): array
    {
        $scope = $this->transactions->scope;
        $url = new SafeUrl($this->socket->url($path, $listener));
        $targetId = Uuid::random();
        $target = $this->commands()->upsertTarget(new UpsertTargetCommand($targetId, $this->tenant,
            'wire-'.str_replace('-', '', $targetId->value), $url->origin, 'default', $this->actor()));
        $this->catalog['target'] = $targetId;
        $proxy = null;
        $credential = null;
        $dns = new DnsResolver($scope, static fn () => ['127.0.0.1']);
        if ($proxyListener !== null) {
            $protocol = match ($proxyListener) {
                'socks' => ProxyProtocol::Socks5,
                'proxy_tls', 'proxy_wrong', 'proxy_expired' => ProxyProtocol::Https,
                default => ProxyProtocol::Http,
            };
            $endpointId = Uuid::random();
            $ref = $proxyListener === 'auth' ? new CredentialRef('fixture:proxy', 1) : null;
            $endpoint = new Endpoint($endpointId, $this->tenant, $protocol,
                $proxyListener === 'proxy_expired' ? 'origin.test' : 'proxy.test', $this->socket->ports[$proxyListener], $ref);
            $this->table('endpoints')->insert(['id' => $endpointId->value, 'tenant_key' => $this->tenant->value,
                'protocol' => $protocol->value, 'host' => $endpoint->host, 'port' => $endpoint->port,
                'credential_ref' => $ref?->reference, 'credential_version' => $ref?->version]);
            $this->table('routes')->where('id', $this->catalog['route']->value)->update(['kind' => 'proxy', 'endpoint_id' => $endpointId->value, 'revision' => 2]);
            if ($proxyPortOffset !== 0) {
                $endpoint = new Endpoint($endpointId, $this->tenant, $protocol, $endpoint->host, $endpoint->port + $proxyPortOffset, $ref);
            }
            $proxy = (new ProxyResolver(dns: $dns, privateProxies: [$endpoint->host => ['127.0.0.1']]))
                ->resolve(endpoint: $endpoint, timeoutMs: 500);
            $credential = $ref === null ? null : new ResolvedSecret($ref, 'user@/%', $password ?? 'p:a@ss/%?');
        }
        \selectionHealth($this->db, $this->tenant);
        $route = $this->app->make(CatalogQueries::class)->findRoute($this->tenant, $this->catalog['route']);
        foreach ([$url->origin->budgetScopeKey(), $url->origin->routeScopeKey($route->id), $url->origin->egressScopeKey($route->egress->key)] as $key) {
            if (! $this->table('budgets')->where('scope_key', $key)->exists()) {
                $this->budget($key);
            }
        }
        $this->table('budgets')->update(['burst' => 100, 'max_inflight' => 100]);
        $this->originBudget = new Uuid($this->table('budgets')->where('scope_key', $url->origin->budgetScopeKey())->value('id'));
        $this->quota->configure($this->tenant, $this->originBudget, 20, 40, 1);
        $id = Uuid::random();
        // Tests that expect a timeout pass their own policy. The catalog caps the connect window at 500 ms, but the
        // 500 ms read and 1.5 s total windows were missed on a loaded CI runner and looked like an undelivered request.
        $timeouts ??= new RequestTimeoutPolicy(500, 3_000, 4_000, 0, maxAttempts: 3, maxDistinctRoutes: 3);
        $operation = new OperationCorrelation($id, new OwnerRef($this->tenant, 'standalone', $id->value, 'fixture-token'), new DateTimeImmutable('+1 minute'), 'wire:'.$id->value);
        $this->operations->create($operation, $this->catalog['profile'], $targetId, $timeouts);
        $request = new WireRequest($id, Uuid::random(), $targetId, 1, 'POST', $url, $timeouts, $operation->deadlineAt,
            new PreparedHeaders(['Authorization' => 'Bearer fixture-provider-secret', 'X-Fixture' => 'sealed']), WireBody::fromString('sealed-body'),
            responseProfile: $responseProfile ?? new ResponseProfile);
        $policy = new DestinationPolicy($dns, [$targetId->value => ['origin.test' => ['127.0.0.1']]], [$url->origin->port]);
        $context = (new ReflectionClass(ExecutionContext::class))->newInstanceWithoutConstructor();
        $destination = $policy->resolve($url, $context, 500, $target);
        $trust = new TlsTrust($scope, $trustOrigin ? ['origin.test' => $originBundle ?? $this->socket->certificates.'/ca.pem'] : [],
            $trustProxy ? ['proxy.test' => $this->socket->certificates.'/ca.pem', 'origin.test' => $this->socket->certificates.'/ca.pem'] : []);
        $wire = $this->sealer->seal($request, $route, $destination, $trust->tlsConfigurationFor($url->origin, $targetId), $credential,
            $proxy === null ? null : $trust->proxyConfigurationFor($proxy->endpoint->host), $pinProxy ? $proxy : null);
        $selection = new RouteSelection($route->id, $route->kind, $this->catalog['profile'], $route->endpointId, $route->credentialVersion, $route->egress);
        $input = $this->reservations->prepare($wire->request, $operation, $selection, \selectionPolicy($this->tenant, $this->catalog['profile'], $targetId), $this->work);
        $ticket = $this->reservations->enqueue($input, $this->work);
        $permit = $this->reservations->reserve($ticket, $input);

        if ($permit instanceof DemandWait && $permit->reason === 'quota_window_wait') {
            $waitDeadline = hrtime(true) + 5_000_000_000;

            while ($permit->retryAt->isAfter(DatabaseClock::now($this->db))) {
                if (hrtime(true) >= $waitDeadline) {
                    throw new \LogicException("quota_window_wait did not become eligible by {$permit->retryAt->value->format(DATE_ATOM)} within the five-second fixture bound");
                }

                $remainingMicros = DatabaseClock::micros($permit->retryAt->value) - DatabaseClock::micros(DatabaseClock::now($this->db));
                usleep(max(1_000, min(50_000, $remainingMicros)));
            }

            $permit = $this->reservations->reserve($ticket, $input);
        }

        if (! $permit instanceof ScheduledPermit) {
            $result = $permit instanceof DemandWait
                ? "wait {$permit->reason} until {$permit->retryAt->value->format(DATE_ATOM)}"
                : get_debug_type($permit);

            throw new \LogicException("Expected a scheduled permit after fixture reserve, got {$result}");
        }

        $this->claims->prepare($permit, $input, $wire);

        return [$permit, $input, $wire];
    }

    protected function physicalCapability(array $prepared): mixed
    {
        return $this->claims->activate($this->claims->claim(...$prepared));
    }
}
