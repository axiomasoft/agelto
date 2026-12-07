<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Network\AdapterValidation\AdapterValidatedInput;
use App\Dto\Procurement\Network\AdapterValidation\AdapterValidationCall;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\TrafficClass;
use App\Services\Procurement\Network\Contracts\StandaloneOutbound;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final class StandaloneBusinessNetwork
{
    public static function install(bool $fakeResponses = true): void
    {
        self::ensureDefaultProfile();

        if (! $fakeResponses) {
            return;
        }

        app()->instance(StandaloneOutbound::class, new class implements StandaloneOutbound
        {
            public function validated(AdapterValidationCall $call, Closure $inspect, ?Closure $checkpoint = null): AdapterValidatedInput
            {
                throw new \LogicException('StandaloneBusinessNetwork fake does not support validated().');
            }

            public function request(string $callerCode, ?int $platformId, ?ProviderKey $providerKey, string $capability,
                SafeUrl $url, TrafficClass $trafficClass, ProfileBindings $routePolicy, array $controls, int $deadlineSeconds,
                string $method = 'GET', HttpRequestPayload $payload = new HttpRequestPayload,
                IdempotencyClass $idempotency = IdempotencyClass::ReadOnly, ?Closure $checkpoint = null, ?int $sendLimit = null, ?OutboundExecutionContext $context = null): Response
            {
                $checkpoint?->__invoke();
                $pending = Http::withHeaders($payload->headers);

                return match (strtoupper($method)) {
                    'POST' => $payload->body !== null
                        ? $pending->withBody($payload->body, $payload->contentType ?? 'application/octet-stream')->post($url->reveal())
                        : $pending->post($url->reveal()),
                    default => $pending->get($url->reveal()),
                };
            }
        });
    }

    public static function ensureDefaultProfile(): string
    {
        $tables = PackageSchema::tables();
        $directId = DB::table($tables['routes'])->where('tenant_key', TenantKey::SYSTEM)->where('kind', 'direct')->value('id');
        if (! is_string($directId)) {
            $directId = ProxymaCallerFixtures::DIRECT_ROUTE_ID;
            DB::table($tables['routes'])->insert([
                'id' => $directId,
                'tenant_key' => TenantKey::SYSTEM,
                'route_key' => 'direct',
                'kind' => 'direct',
                'endpoint_id' => null,
                'enabled' => true,
                'egress_key' => app(OutboundPolicy::class)->directEgressId,
                'conservative_pool' => false,
                'independence_group' => null,
                'shared_grant' => false,
                'revision' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $defaultKey = app(OutboundPolicy::class)->defaultRouteProfile;
        $profileId = DB::table($tables['route_profiles'])->where('tenant_key', TenantKey::SYSTEM)->where('profile_key', $defaultKey)->value('id');
        if (! is_string($profileId)) {
            $profileId = ProxymaCallerFixtures::DEFAULT_PROFILE_ID;
            DB::table($tables['route_profiles'])->insert([
                'id' => $profileId,
                'tenant_key' => TenantKey::SYSTEM,
                'profile_key' => $defaultKey,
                'strategy_key' => 'uniform_random',
                'revision' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table($tables['route_profile_members'])->insert([
                'tenant_key' => TenantKey::SYSTEM,
                'profile_id' => $profileId,
                'route_id' => $directId,
                'position' => 0,
                'route_owner_tenant_key' => TenantKey::SYSTEM,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $profileId;
    }

    public static function proxy(string $host = '127.0.0.1', int $port = 8080): string
    {
        $tables = PackageSchema::tables();
        $endpointId = Uuid::random()->value;
        $routeId = Uuid::random()->value;
        DB::table($tables['endpoints'])->insert([
            'id' => $endpointId,
            'tenant_key' => TenantKey::SYSTEM,
            'protocol' => 'http',
            'host' => $host,
            'port' => $port,
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table($tables['routes'])->insert([
            'id' => $routeId,
            'tenant_key' => TenantKey::SYSTEM,
            'route_key' => 'proxy:'.substr($routeId, 0, 8),
            'kind' => 'proxy',
            'endpoint_id' => $endpointId,
            'enabled' => true,
            'egress_key' => 'proxy:'.$host.':'.$port.':'.substr($routeId, 0, 8),
            'conservative_pool' => false,
            'independence_group' => null,
            'shared_grant' => false,
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $routeId;
    }

    /** @param list<string> $routeIds */
    public static function profile(array $routeIds, ?string $key = null): string
    {
        $tables = PackageSchema::tables();
        $profileId = Uuid::random()->value;
        DB::table($tables['route_profiles'])->insert([
            'id' => $profileId,
            'tenant_key' => TenantKey::SYSTEM,
            'profile_key' => $key ?? 'fixture:'.substr($profileId, 0, 8),
            'strategy_key' => 'uniform_random',
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (array_values($routeIds) as $position => $routeId) {
            DB::table($tables['route_profile_members'])->insert([
                'tenant_key' => TenantKey::SYSTEM,
                'profile_id' => $profileId,
                'route_id' => $routeId,
                'position' => $position,
                'route_owner_tenant_key' => TenantKey::SYSTEM,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $profileId;
    }
}
