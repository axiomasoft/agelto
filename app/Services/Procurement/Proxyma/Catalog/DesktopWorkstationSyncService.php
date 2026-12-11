<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Repositories\Procurement\Document\DesktopCentrifugoOutbox;
use App\Support\SecretRedactor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Proxyma\Contracts\Security\SecretResolver;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\CatalogRowMapper;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Серверный владелец привязок браузерных профилей рабочих станций к маршрутам Proxyma
 * и идемпотентного приёма локальных результатов карточек без раскрытия секретов в БД/логах.
 */
final readonly class DesktopWorkstationSyncService
{
    public const string DEFAULT_PLATFORM_CODE = 'default';

    public const string DEFAULT_DRIVER_KIND = 'yandex_mv3';

    /** @var list<string> */
    public const array ALLOWED_DRIVER_KINDS = ['yandex_mv3', 'chromium_cdp'];

    public const array ALLOWED_APPLY_STATUSES = [
        'pending_sync',
        'pending_drain',
        'applied',
        'blocked',
        'browser_disconnected',
        'proxy_auth_failed',
        'proxy_conflict',
        'apply_failed',
        'unbound',
    ];

    public function __construct(
        private SecretResolver $secrets,
        private ProxymaMaintenanceContext $maintenance,
    ) {}

    /** @return array{workstation_id: string, name: string, route_profile_key: ?string, token: string} */
    public function registerWorkstation(string $name, ?string $routeProfileKey = null): array
    {
        $trimmed = trim($name);
        if ($trimmed === '' || strlen($trimmed) > 128) {
            throw new \InvalidArgumentException('Workstation name must be 1..128 characters.');
        }

        $profileKey = $routeProfileKey !== null && trim($routeProfileKey) !== ''
            ? trim($routeProfileKey)
            : null;

        $id = (string) Str::uuid();
        $token = bin2hex(random_bytes(32));
        $now = now();

        DB::table('prc_desktop_workstations')->insert([
            'id' => $id,
            'name' => $trimmed,
            'route_profile_key' => $profileKey,
            'token_hash' => hash('sha256', $token),
            'enabled' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'workstation_id' => $id,
            'name' => $trimmed,
            'route_profile_key' => $profileKey,
            'token' => $token,
        ];
    }

    /** @return ?array{id: string, name: string, route_profile_key: ?string} */
    public function authenticateWorkstation(#[\SensitiveParameter] string $bearerToken): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $bearerToken) !== 1) {
            return null;
        }

        $hash = hash('sha256', $bearerToken);
        $row = DB::table('prc_desktop_workstations')
            ->where('token_hash', $hash)
            ->where('enabled', true)
            ->first(['id', 'name', 'route_profile_key', 'token_hash']);

        if ($row === null || ! is_string($row->token_hash) || ! hash_equals($row->token_hash, $hash)) {
            return null;
        }

        return [
            'id' => self::str($row->id),
            'name' => self::str($row->name),
            'route_profile_key' => self::nullableStr($row->route_profile_key),
        ];
    }

    public function disableWorkstation(string $workstationId): void
    {
        DB::transaction(function () use ($workstationId): void {
            $updated = DB::table('prc_desktop_workstations')
                ->where('id', $workstationId)
                ->update([
                    'enabled' => false,
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                throw new \DomainException("Workstation not found: {$workstationId}");
            }

            DesktopCentrifugoOutbox::credentialsRevoked($workstationId);
        });
    }

    public function enableWorkstation(string $workstationId): void
    {
        $updated = DB::table('prc_desktop_workstations')
            ->where('id', $workstationId)
            ->update([
                'enabled' => true,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            throw new \DomainException("Workstation not found: {$workstationId}");
        }
    }

    /** @return array{workstation_id: string, token: string} */
    public function rotateWorkstationToken(string $workstationId): array
    {
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($workstationId, $token): void {
            $updated = DB::table('prc_desktop_workstations')
                ->where('id', $workstationId)
                ->update([
                    'token_hash' => hash('sha256', $token),
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                throw new \DomainException("Workstation not found: {$workstationId}");
            }

            DesktopCentrifugoOutbox::credentialsRevoked($workstationId);
        });

        return [
            'workstation_id' => $workstationId,
            'token' => $token,
        ];
    }

    /**
     * @param  ?array<string, mixed>  $metadata
     * @return array{binding_id: string, workstation_id: string, platform_code: string, profile_name: string, route_id: ?string, binding_revision: int, desired_generation: string}
     */
    public function bindProfile(
        string $workstationId,
        string $profileName,
        ?string $routeId,
        string $platformCode = self::DEFAULT_PLATFORM_CODE,
        ?array $metadata = null,
    ): array {
        $this->assertValidProfileName($profileName);
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $platformCode) !== 1) {
            throw new \InvalidArgumentException('Platform code must be 1..32 lowercase letters, digits, hyphens or underscores.');
        }
        if ($metadata !== null && array_key_exists('driver_kind', $metadata)) {
            $driverKind = $metadata['driver_kind'];
            if (! is_string($driverKind) || ! in_array($driverKind, self::ALLOWED_DRIVER_KINDS, true)) {
                throw new \InvalidArgumentException(
                    'Invalid driver_kind. Allowed: '.implode(', ', self::ALLOWED_DRIVER_KINDS).'.',
                );
            }
        }

        if ($routeId !== null) {
            $route = $this->findSystemRoute($routeId);
            if ($route === null) {
                throw new \DomainException("Proxyma route not found: {$routeId}");
            }
        }

        return DB::transaction(function () use ($workstationId, $profileName, $routeId, $platformCode, $metadata): array {
            $workstation = DB::table('prc_desktop_workstations')
                ->where('id', $workstationId)
                ->lockForUpdate()
                ->first();
            if ($workstation === null) {
                throw new \DomainException("Workstation not found: {$workstationId}");
            }

            if ($routeId !== null) {
                $conflict = DB::table('prc_desktop_profile_bindings')
                    ->where('workstation_id', $workstationId)
                    ->where('route_id', $routeId)
                    ->where('profile_name', '!=', $profileName)
                    ->lockForUpdate()
                    ->first();
                if ($conflict !== null) {
                    $conflictProfile = self::str($conflict->profile_name);
                    throw new \DomainException("Route {$routeId} is already bound to profile '{$conflictProfile}'. One proxy route can only run in one browser profile.");
                }
            }

            $existing = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->where('profile_name', $profileName)
                ->lockForUpdate()
                ->first();

            $encodedMeta = $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null;
            $effectiveMeta = $encodedMeta ?? ($existing !== null ? $existing->metadata : null);
            $allowDirect = self::metadataAllowsDirect($effectiveMeta);
            $now = now();
            if ($existing === null) {
                $bindingId = (string) Str::uuid();
                $revision = 1;
                $desired = $this->computeDesiredGeneration($revision, $routeId, $allowDirect);
                DB::table('prc_desktop_profile_bindings')->insert([
                    'id' => $bindingId,
                    'workstation_id' => $workstationId,
                    'platform_code' => $platformCode,
                    'profile_name' => $profileName,
                    'route_id' => $routeId,
                    'metadata' => $encodedMeta,
                    'binding_revision' => $revision,
                    'desired_generation' => $desired,
                    'apply_status' => ($routeId === null && ! $allowDirect) ? 'unbound' : 'pending_sync',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $bindingId = self::str($existing->id);
                $revision = self::intVal($existing->binding_revision) + 1;
                $desired = $this->computeDesiredGeneration($revision, $routeId, $allowDirect);
                DB::table('prc_desktop_profile_bindings')
                    ->where('id', $bindingId)
                    ->update([
                        'platform_code' => $platformCode,
                        'route_id' => $routeId,
                        'metadata' => $encodedMeta ?? $existing->metadata,
                        'binding_revision' => $revision,
                        'desired_generation' => $desired,
                        'apply_status' => ($routeId === null && ! $allowDirect) ? 'unbound' : 'pending_sync',
                        'apply_error' => null,
                        'updated_at' => $now,
                    ]);
            }

            DesktopCentrifugoOutbox::configurationChanged($workstationId);

            return [
                'binding_id' => $bindingId,
                'workstation_id' => $workstationId,
                'platform_code' => $platformCode,
                'profile_name' => $profileName,
                'route_id' => $routeId,
                'binding_revision' => $revision,
                'desired_generation' => $desired,
            ];
        });
    }

    /**
     * Проверяет, что профиль привязан к станции, подтверждён как `applied`, работает в режиме `proxy`
     * (или явном `direct` при `metadata.allow_direct=true`) и (если указан `routeProfileKey`) входит
     * в запрошенный пул маршрутов Proxyma.
     *
     * @return 'eligible'|'missing'|'not_applied'|'blocked'|'wrong_route_profile'
     */
    public function downloadProfileEligibility(string $workstationId, string $profileName, ?string $routeProfileKey = null): string
    {
        $this->assertValidProfileName($profileName);

        $binding = DB::table('prc_desktop_profile_bindings as b')
            ->join('prc_desktop_workstations as w', 'w.id', '=', 'b.workstation_id')
            ->where('b.workstation_id', $workstationId)
            ->where('b.profile_name', $profileName)
            ->first([
                'b.route_id',
                'b.auto_managed',
                'b.binding_revision',
                'b.applied_generation',
                'b.apply_status',
                'b.metadata',
                'w.route_profile_key',
            ]);

        if ($binding === null) {
            return 'missing';
        }

        if (self::str($binding->apply_status) !== 'applied') {
            return 'not_applied';
        }

        $routeId = self::nullableStr($binding->route_id);
        $wsRouteProfileKey = self::nullableStr($binding->route_profile_key);
        $allowDirect = self::metadataAllowsDirect($binding->metadata);

        if ($routeProfileKey !== null) {
            if ($wsRouteProfileKey !== null && $wsRouteProfileKey !== '' && $wsRouteProfileKey !== $routeProfileKey) {
                return 'wrong_route_profile';
            }
            if ($routeId !== null) {
                if (! in_array($routeId, $this->activeProfileRouteIds($routeProfileKey, includeDirect: $allowDirect), true)) {
                    return 'wrong_route_profile';
                }
            } elseif (! $allowDirect || ($routeProfileKey !== 'direct' && $wsRouteProfileKey !== $routeProfileKey)) {
                return 'wrong_route_profile';
            }
        }

        $removedFromProfile = false;
        if ((bool) $binding->auto_managed && $wsRouteProfileKey !== null && $wsRouteProfileKey !== '' && $routeId !== null) {
            $removedFromProfile = ! in_array($routeId, $this->activeProfileProxyRouteIds($wsRouteProfileKey), true);
        }

        $descriptor = $this->computeDesiredDescriptor(
            self::intVal($binding->binding_revision),
            $routeId,
            $removedFromProfile,
            $allowDirect,
        );

        if (! in_array($descriptor['mode'], ['proxy', 'direct'], true)) {
            return 'blocked';
        }

        if (self::nullableStr($binding->applied_generation) !== $descriptor['generation']) {
            return 'not_applied';
        }

        return 'eligible';
    }

    /**
     * Возвращает список пулов Proxyma, задачи которых может забрать данный профиль, и признак direct-режима.
     *
     * @return array{pool_keys: list<string>, is_direct: bool}
     */
    public function claimableRouteProfileContext(string $workstationId, string $profileName, string $requestedPoolKey): array
    {
        $binding = DB::table('prc_desktop_profile_bindings')
            ->where('workstation_id', $workstationId)
            ->where('profile_name', $profileName)
            ->first(['route_id', 'metadata']);

        if ($binding === null) {
            return ['pool_keys' => [$requestedPoolKey], 'is_direct' => false];
        }

        $routeId = self::nullableStr($binding->route_id);
        $allowDirect = self::metadataAllowsDirect($binding->metadata);

        if ($routeId === null) {
            $keys = array_values(array_unique([$requestedPoolKey, 'direct']));

            return ['pool_keys' => $keys, 'is_direct' => $allowDirect];
        }

        $route = $this->findSystemRoute($routeId);
        $isDirect = $allowDirect && $route !== null && $route->kind === RouteKind::Direct;
        $memberPools = $this->activeProfileKeysForRoute($routeId);
        $poolKeys = array_values(array_unique([$requestedPoolKey, ...$memberPools]));

        return ['pool_keys' => $poolKeys, 'is_direct' => $isDirect];
    }

    /**
     * Проверяет, есть ли хотя бы один активный (`applied`) профиль на включённой станции,
     * способный обслужить указанный пул маршрутов (или direct-режим при `$allowDirect = true`).
     */
    public function hasEligibleDownloadProfile(string $routeProfileKey, bool $allowDirect = false): bool
    {
        $bindings = DB::table('prc_desktop_profile_bindings as b')
            ->join('prc_desktop_workstations as w', 'w.id', '=', 'b.workstation_id')
            ->where('w.enabled', true)
            ->where('b.apply_status', 'applied')
            ->get([
                'b.workstation_id',
                'b.profile_name',
                'b.route_id',
                'b.auto_managed',
                'b.binding_revision',
                'b.applied_generation',
                'b.metadata',
                'w.route_profile_key',
            ]);

        if ($bindings->isEmpty()) {
            return false;
        }

        $poolRouteIds = $this->activeProfileRouteIds($routeProfileKey, includeDirect: $allowDirect);

        foreach ($bindings as $binding) {
            $routeId = self::nullableStr($binding->route_id);
            $bindingAllowsDirect = self::metadataAllowsDirect($binding->metadata);
            $wsRouteProfileKey = self::nullableStr($binding->route_profile_key);

            $matchesPool = false;
            if ($routeId !== null) {
                $matchesPool = in_array($routeId, $poolRouteIds, true);
            } elseif ($allowDirect && $bindingAllowsDirect && ($routeProfileKey === 'direct' || $wsRouteProfileKey === $routeProfileKey)) {
                $matchesPool = true;
            }

            if (! $matchesPool) {
                continue;
            }

            $removedFromProfile = false;
            if ((bool) $binding->auto_managed && $wsRouteProfileKey !== null && $wsRouteProfileKey !== '' && $routeId !== null) {
                $removedFromProfile = ! in_array($routeId, $this->activeProfileProxyRouteIds($wsRouteProfileKey), true);
            }

            $descriptor = $this->computeDesiredDescriptor(
                self::intVal($binding->binding_revision),
                $routeId,
                $removedFromProfile,
                $bindingAllowsDirect,
            );

            if ($descriptor['mode'] === 'direct' && ! $allowDirect) {
                continue;
            }

            if (in_array($descriptor['mode'], ['proxy', 'direct'], true)
                && self::nullableStr($binding->applied_generation) === $descriptor['generation']) {
                return true;
            }
        }

        return false;
    }

    /** @return array{workstation_id: string, route_profile_key: ?string, profiles: list<array<string, mixed>>} */
    public function desiredConfigForWorkstation(string $workstationId): array
    {
        $workstation = DB::table('prc_desktop_workstations')
            ->where('id', $workstationId)
            ->first();
        if ($workstation === null) {
            throw new \DomainException("Workstation not found: {$workstationId}");
        }

        DB::table('prc_desktop_workstations')
            ->where('id', $workstationId)
            ->update(['last_seen_at' => DB::raw('clock_timestamp()')]);

        $routeProfileKey = self::nullableStr($workstation->route_profile_key);
        $profileMemberIds = null;
        if ($routeProfileKey !== null && $routeProfileKey !== '') {
            $profileMemberIds = $this->reconcileRouteProfileBindings($workstationId, $routeProfileKey);
        }

        $bindings = DB::table('prc_desktop_profile_bindings')
            ->where('workstation_id', $workstationId)
            ->orderBy('profile_name')
            ->get();

        $profiles = [];
        foreach ($bindings as $binding) {
            $bindingRouteId = self::nullableStr($binding->route_id);
            $bindingRevision = self::intVal($binding->binding_revision);
            $removedFromProfile = (bool) $binding->auto_managed
                && $profileMemberIds !== null
                && $bindingRouteId !== null
                && ! in_array($bindingRouteId, $profileMemberIds, true);

            $entry = $removedFromProfile
                ? [
                    'binding_id' => self::str($binding->id),
                    'profile' => self::str($binding->profile_name),
                    'binding_revision' => $bindingRevision,
                    'route_id' => $bindingRouteId,
                    'driver_kind' => self::metadataDriverKind($binding->metadata),
                    'generation' => sprintf('b%d:removed_from_profile', $bindingRevision),
                    'mode' => 'blocked',
                    'block_reason' => 'removed_from_profile',
                    'force_revoke' => true,
                ]
                : $this->resolveProfileConfig($binding);

            if ($binding->desired_generation !== $entry['generation']) {
                DB::table('prc_desktop_profile_bindings')
                    ->where('id', $binding->id)
                    ->update([
                        'desired_generation' => $entry['generation'],
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
            }
            $profiles[] = $entry;
        }

        return [
            'workstation_id' => $workstationId,
            'route_profile_key' => $routeProfileKey,
            'profiles' => $profiles,
        ];
    }

    /**
     * Чистая DB-синхронизация привязок рабочей станции при мутациях каталога Proxyma:
     * не изменяет `last_seen_at` станции и не расшифровывает секреты через `SecretResolver`.
     */
    public function reconcileBindingsForWorkstation(string $workstationId): void
    {
        DB::transaction(function () use ($workstationId): void {
            $workstation = DB::table('prc_desktop_workstations')
                ->where('id', $workstationId)
                ->first(['id', 'route_profile_key']);
            if ($workstation === null) {
                throw new \DomainException("Workstation not found: {$workstationId}");
            }

            $routeProfileKey = self::nullableStr($workstation->route_profile_key);
            $profileMemberIds = null;
            if ($routeProfileKey !== null && $routeProfileKey !== '') {
                $profileMemberIds = $this->reconcileRouteProfileBindings($workstationId, $routeProfileKey);
            }

            $bindings = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->orderBy('profile_name')
                ->get(['id', 'route_id', 'auto_managed', 'binding_revision', 'desired_generation', 'metadata']);

            foreach ($bindings as $binding) {
                $bindingRouteId = self::nullableStr($binding->route_id);
                $bindingRevision = self::intVal($binding->binding_revision);
                $removedFromProfile = (bool) $binding->auto_managed
                    && $profileMemberIds !== null
                    && $bindingRouteId !== null
                    && ! in_array($bindingRouteId, $profileMemberIds, true);

                $descriptor = $this->computeDesiredDescriptor(
                    $bindingRevision,
                    $bindingRouteId,
                    $removedFromProfile,
                    self::metadataAllowsDirect($binding->metadata),
                );

                if ($binding->desired_generation !== $descriptor['generation']) {
                    DB::table('prc_desktop_profile_bindings')
                        ->where('id', $binding->id)
                        ->update([
                            'desired_generation' => $descriptor['generation'],
                            'updated_at' => DB::raw('clock_timestamp()'),
                        ]);
                }
            }

            DesktopCentrifugoOutbox::configurationChanged($workstationId);
        });
    }

    /**
     * Динамически синхронизирует привязки рабочей станции с составом профиля маршрутов Proxyma:
     * новые прокси-маршруты автоматически получают стабильное имя браузерного профиля,
     * а удалённые из профиля переводятся в fail-closed (`removed_from_profile`) без поломки остальных.
     *
     * @return list<string>
     */
    private function reconcileRouteProfileBindings(string $workstationId, string $profileKey): array
    {
        $tables = PackageSchema::tables();
        $profileId = DB::table($tables['route_profiles'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('profile_key', $profileKey)
            ->whereNull('retired_at')
            ->value('id');

        if (! is_string($profileId)) {
            Log::channel('network')->warning('Desktop workstation route profile key not found or retired', [
                'workstation_id' => $workstationId,
                'route_profile_key' => $profileKey,
            ]);

            return [];
        }

        $routeRows = DB::table($tables['route_profile_members'].' as m')
            ->join($tables['routes'].' as r', 'r.id', '=', 'm.route_id')
            ->where('m.tenant_key', TenantKey::SYSTEM)
            ->where('r.tenant_key', TenantKey::SYSTEM)
            ->where('m.profile_id', $profileId)
            ->whereNull('r.retired_at')
            ->where('r.kind', RouteKind::Proxy->value)
            ->orderBy('r.id')
            ->get(['r.id']);

        $activeProxyRouteIds = array_values(
            $routeRows
                ->map(static fn (\stdClass $row): string => self::str($row->id))
                ->all(),
        );

        if ($activeProxyRouteIds === []) {
            return [];
        }

        DB::transaction(function () use ($workstationId, $activeProxyRouteIds): void {
            $existingRouteIds = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->whereNotNull('route_id')
                ->lockForUpdate()
                ->pluck('route_id')
                ->map(static fn (mixed $id): string => self::str($id))
                ->all();

            $now = now();
            foreach ($activeProxyRouteIds as $routeId) {
                if (in_array($routeId, $existingRouteIds, true)) {
                    continue;
                }
                $profileName = 'pxm-'.substr(hash('sha256', $routeId), 0, 12);
                $desired = $this->computeDesiredGeneration(1, $routeId);
                DB::table('prc_desktop_profile_bindings')->insertOrIgnore([
                    'id' => (string) Str::uuid(),
                    'workstation_id' => $workstationId,
                    'profile_name' => $profileName,
                    'route_id' => $routeId,
                    'auto_managed' => true,
                    'binding_revision' => 1,
                    'desired_generation' => $desired,
                    'apply_status' => 'pending_sync',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        return $activeProxyRouteIds;
    }

    /** @return array{profile_name: string, applied_generation: ?string, apply_status: string, stale: bool} */
    public function recordAck(
        string $workstationId,
        string $profileName,
        ?string $appliedGeneration,
        string $status,
        ?string $error = null,
    ): array {
        if (! in_array($status, self::ALLOWED_APPLY_STATUSES, true)) {
            throw new \InvalidArgumentException("Invalid apply status: {$status}");
        }
        if ($appliedGeneration !== null && preg_match('/^b\d+(?::[a-z0-9_-]+)*$/', $appliedGeneration) !== 1) {
            throw new \InvalidArgumentException('Invalid applied_generation format.');
        }

        return DB::transaction(function () use ($workstationId, $profileName, $appliedGeneration, $status, $error): array {
            $binding = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->where('profile_name', $profileName)
                ->lockForUpdate()
                ->first();

            if ($binding === null) {
                throw new \DomainException("Profile binding not found: {$profileName}");
            }

            $desiredGeneration = self::nullableStr($binding->desired_generation);
            $currentApplied = is_string($binding->applied_generation) ? $binding->applied_generation : null;
            $matchesBlockedDesired = $appliedGeneration !== null
                && $desiredGeneration !== null
                && $this->isBlockedGeneration($desiredGeneration)
                && $appliedGeneration === $desiredGeneration;

            if (! $matchesBlockedDesired) {
                if ($desiredGeneration !== null && $this->isBlockedGeneration($desiredGeneration) && $status === 'applied') {
                    return [
                        'profile_name' => $profileName,
                        'applied_generation' => $currentApplied,
                        'apply_status' => self::str($binding->apply_status),
                        'stale' => true,
                    ];
                }

                // Отбрасываем устаревший ACK, если уже подтверждена более новая ревизия (b, r, e, c).
                if ($appliedGeneration !== null && $currentApplied !== null && $this->compareGenerations($appliedGeneration, $currentApplied) < 0) {
                    return [
                        'profile_name' => $profileName,
                        'applied_generation' => $currentApplied,
                        'apply_status' => self::str($binding->apply_status),
                        'stale' => true,
                    ];
                }
            }

            $nextAppliedGen = $appliedGeneration ?? $currentApplied;
            $sanitizedError = $error !== null ? Str::limit(SecretRedactor::text(trim($error)), 255, '') : null;
            DB::table('prc_desktop_profile_bindings')
                ->where('id', $binding->id)
                ->update([
                    'applied_generation' => $nextAppliedGen,
                    'apply_status' => $status,
                    'apply_error' => $sanitizedError,
                    'applied_at' => in_array($status, ['applied', 'blocked'], true) ? DB::raw('clock_timestamp()') : $binding->applied_at,
                    'last_seen_at' => DB::raw('clock_timestamp()'),
                    'updated_at' => DB::raw('clock_timestamp()'),
                ]);

            return [
                'profile_name' => $profileName,
                'applied_generation' => $nextAppliedGen,
                'apply_status' => $status,
                'stale' => false,
            ];
        });
    }

    /**
     * Идемпотентный приём события/карточки из локального журнала рабочей станции.
     * Не переводит серверную стадию Process Core `detail` в завершённую без полного набора вкладок.
     *
     * @param  array<string, mixed>  $data
     * @return array{work_uuid: string, work_revision: int, accepted: bool, duplicate: bool}
     */
    public function ingestCapture(string $workstationId, array $data): array
    {
        $workUuid = self::str($data['work_uuid'] ?? null);
        $workRevision = self::intVal($data['work_revision'] ?? null);
        $profileName = self::str($data['profile_name'] ?? null);
        $schemaName = self::str($data['schema_name'] ?? null);
        $regNumber = self::str($data['reg_number'] ?? null);
        $eventKind = self::str($data['event_kind'] ?? null);
        $payload = $data['payload'] ?? null;

        if (! Str::isUuid($workUuid) || $workRevision < 1) {
            throw new \InvalidArgumentException('Valid work_uuid and positive work_revision are required.');
        }
        $this->assertValidProfileName($profileName);
        if (! in_array($eventKind, ['finished', 'verification_failed', 'source_unavailable'], true)) {
            throw new \InvalidArgumentException("Unsupported desktop event kind: {$eventKind}");
        }
        if (! is_array($payload) || preg_match('/^\d{19}$/', $regNumber) !== 1 || $schemaName === '') {
            throw new \InvalidArgumentException('Valid reg_number, schema_name and JSON payload are required.');
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 1_048_576) {
            throw new \InvalidArgumentException('Desktop capture payload exceeds maximum size of 1 MiB.');
        }

        $rawRouteId = $data['route_id'] ?? null;
        if ($rawRouteId !== null && (! is_string($rawRouteId) || ! Str::isUuid($rawRouteId))) {
            throw new \InvalidArgumentException('Invalid route_id.');
        }
        $routeId = $rawRouteId;

        return DB::transaction(function () use (
            $workstationId,
            $workUuid,
            $workRevision,
            $profileName,
            $data,
            $routeId,
            $schemaName,
            $regNumber,
            $eventKind,
            $encoded
        ): array {
            $assertMatch = static function (\stdClass $existing) use ($workstationId, $eventKind, $encoded): array {
                if (self::str($existing->workstation_id) !== $workstationId) {
                    throw new \DomainException('Desktop capture already recorded by another workstation.');
                }
                $existingPayload = self::canonicalizeJson(json_decode(self::str($existing->payload), true, 512, JSON_THROW_ON_ERROR));
                $incomingPayload = self::canonicalizeJson(json_decode($encoded, true, 512, JSON_THROW_ON_ERROR));
                $existingJson = json_encode($existingPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $incomingJson = json_encode($incomingPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (self::str($existing->event_kind) !== $eventKind || $existingJson !== $incomingJson) {
                    throw new \DomainException('Conflicting desktop capture for the same work_uuid and work_revision.');
                }

                return [
                    'work_uuid' => self::str($existing->work_uuid),
                    'work_revision' => self::intVal($existing->work_revision),
                    'accepted' => true,
                    'duplicate' => true,
                ];
            };

            $workstation = DB::table('prc_desktop_workstations')
                ->where('id', $workstationId)
                ->first(['route_profile_key']);
            $binding = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->where('profile_name', $profileName)
                ->first(['route_id']);

            if ($routeId !== null) {
                if ($binding === null || self::nullableStr($binding->route_id) !== $routeId) {
                    throw new \DomainException('Desktop capture route_id does not match workstation profile binding.');
                }
            } elseif ($workstation !== null && self::nullableStr($workstation->route_profile_key) !== null && $binding === null) {
                throw new \DomainException('Desktop capture profile is not bound to this workstation.');
            }

            $existing = DB::table('prc_desktop_captures')
                ->where('work_uuid', $workUuid)
                ->where('work_revision', $workRevision)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $assertMatch($existing);
            }

            $appliedGen = isset($data['applied_generation']) && is_string($data['applied_generation'])
                ? Str::limit($data['applied_generation'], 128, '')
                : null;

            $inserted = DB::table('prc_desktop_captures')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'workstation_id' => $workstationId,
                'work_uuid' => $workUuid,
                'work_revision' => $workRevision,
                'profile_name' => $profileName,
                'route_id' => $routeId,
                'applied_generation' => $appliedGen,
                'schema_name' => $schemaName,
                'reg_number' => $regNumber,
                'event_kind' => $eventKind,
                'payload' => $encoded,
                'accepted_at' => DB::raw('clock_timestamp()'),
            ]);

            if ($inserted === 0) {
                $raced = DB::table('prc_desktop_captures')
                    ->where('work_uuid', $workUuid)
                    ->where('work_revision', $workRevision)
                    ->first();
                if ($raced !== null) {
                    return $assertMatch($raced);
                }

                throw new UniqueConstraintViolationException(DB::getDefaultConnection(), 'insert prc_desktop_captures', [], new \RuntimeException('Duplicate desktop capture race.'));
            }

            return [
                'work_uuid' => $workUuid,
                'work_revision' => $workRevision,
                'accepted' => true,
                'duplicate' => false,
            ];
        });
    }

    /** @return list<array<string, mixed>> */
    public function statusReport(?string $workstationId = null): array
    {
        $query = DB::table('prc_desktop_profile_bindings as b')
            ->join('prc_desktop_workstations as w', 'w.id', '=', 'b.workstation_id')
            ->orderBy('w.name')
            ->orderBy('b.profile_name');

        if ($workstationId !== null) {
            $query->where('b.workstation_id', $workstationId);
        }

        $profileMembersCache = [];
        $rows = [];
        foreach ($query->get([
            'w.id as workstation_id',
            'w.name as workstation_name',
            'w.enabled as workstation_enabled',
            'w.route_profile_key as route_profile_key',
            'w.last_seen_at as workstation_last_seen_at',
            'b.id as binding_id',
            'b.profile_name',
            'b.route_id',
            'b.auto_managed',
            'b.binding_revision',
            'b.desired_generation',
            'b.applied_generation',
            'b.apply_status',
            'b.apply_error',
            'b.applied_at',
            'b.metadata',
        ]) as $row) {
            $rowRouteId = self::nullableStr($row->route_id);
            $removedFromProfile = false;
            if ((bool) $row->auto_managed && is_string($row->route_profile_key) && $row->route_profile_key !== '' && $rowRouteId !== null) {
                $profileKey = $row->route_profile_key;
                if (! array_key_exists($profileKey, $profileMembersCache)) {
                    $profileMembersCache[$profileKey] = $this->activeProfileProxyRouteIds($profileKey);
                }
                $removedFromProfile = ! in_array($rowRouteId, $profileMembersCache[$profileKey], true);
            }
            $descriptor = $this->computeDesiredDescriptor(
                self::intVal($row->binding_revision),
                $rowRouteId,
                $removedFromProfile,
                self::metadataAllowsDirect($row->metadata),
            );
            $desired = $descriptor['generation'];
            $expectedStatus = $descriptor['expected_status'];
            $rows[] = [
                'workstation_id' => $row->workstation_id,
                'workstation_name' => $row->workstation_name,
                'workstation_enabled' => (bool) $row->workstation_enabled,
                'route_profile_key' => $row->route_profile_key,
                'binding_id' => $row->binding_id,
                'profile_name' => $row->profile_name,
                'route_id' => $row->route_id,
                'driver_kind' => self::metadataDriverKind($row->metadata),
                'desired_generation' => $desired,
                'expected_status' => $expectedStatus,
                'applied_generation' => $row->applied_generation,
                'in_sync' => (bool) $row->workstation_enabled
                    && $row->applied_generation === $desired
                    && $row->apply_status === $expectedStatus,
                'apply_status' => $row->apply_status,
                'apply_error' => $row->apply_error,
                'applied_at' => $row->applied_at,
                'workstation_last_seen_at' => $row->workstation_last_seen_at,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function resolveProfileConfig(\stdClass $binding): array
    {
        $bindingId = self::str($binding->id);
        $platformCode = self::nullableStr($binding->platform_code ?? null) ?? self::DEFAULT_PLATFORM_CODE;
        $profileName = self::str($binding->profile_name);
        $bindingRevision = self::intVal($binding->binding_revision);
        $routeId = self::nullableStr($binding->route_id);

        $decodedMetadata = is_string($binding->metadata ?? null)
            ? json_decode($binding->metadata, true, 16, JSON_THROW_ON_ERROR)
            : null;
        $desiredRunning = is_array($decodedMetadata)
            && array_key_exists('desired_running', $decodedMetadata)
            && is_bool($decodedMetadata['desired_running'])
            ? $decodedMetadata['desired_running']
            : null;

        $base = [
            'binding_id' => $bindingId,
            'platform_code' => $platformCode,
            'profile' => $profileName,
            'binding_revision' => $bindingRevision,
            'route_id' => $routeId,
            'driver_kind' => self::metadataDriverKind($binding->metadata ?? null),
            'metadata' => $decodedMetadata,
            'desired_running' => $desiredRunning,
        ];

        $allowDirect = is_array($decodedMetadata) && ($decodedMetadata['allow_direct'] ?? false) === true;

        $descriptor = $this->computeDesiredDescriptor(
            $bindingRevision,
            $routeId,
            allowDirect: $allowDirect,
        );
        if ($descriptor['mode'] === 'direct') {
            return [
                ...$base,
                'generation' => $descriptor['generation'],
                'mode' => 'direct',
                'force_revoke' => false,
            ];
        }
        if ($descriptor['mode'] !== 'proxy' || $descriptor['endpoint'] === null) {
            return [
                ...$base,
                'generation' => $descriptor['generation'],
                'mode' => 'blocked',
                'block_reason' => $descriptor['block_reason'] ?? 'route_blocked',
                'force_revoke' => true,
            ];
        }

        $tenant = TenantKey::system();
        $endpoint = $descriptor['endpoint'];
        $generation = $descriptor['generation'];

        $proxy = [
            'scheme' => $endpoint->protocol->value,
            'host' => $endpoint->host,
            'port' => $endpoint->port,
            'credential_version' => $endpoint->credentialVersion(),
        ];

        if ($endpoint->credential !== null) {
            $credential = $endpoint->credential;
            try {
                $secret = $this->maintenance->run(
                    ProxymaMaintenanceContext::DESKTOP_CREDENTIAL_RESOLVE,
                    fn () => $this->secrets->resolve($credential, $tenant),
                );
            } catch (\Throwable $failure) {
                Log::channel('network')->warning('Desktop workstation proxy secret resolution failed', [
                    'route_id' => $routeId,
                    'endpoint_id' => $endpoint->id->value,
                    'profile' => $profileName,
                    'exception_class' => $failure::class,
                ]);

                return [
                    ...$base,
                    'generation' => $generation.':secret_unavailable',
                    'mode' => 'blocked',
                    'block_reason' => 'secret_unavailable',
                    'force_revoke' => true,
                ];
            }
            if ($secret === null) {
                return [
                    ...$base,
                    'generation' => $generation.':secret_missing',
                    'mode' => 'blocked',
                    'block_reason' => 'secret_missing',
                    'force_revoke' => true,
                ];
            }
            $proxy['username'] = $secret->username;
            $proxy['password'] = $secret->revealSecret();
        }

        return [
            ...$base,
            'generation' => $generation,
            'mode' => 'proxy',
            'force_revoke' => false,
            'proxy' => $proxy,
        ];
    }

    /**
     * Задать желаемое состояние процесса браузера (`desired_running`) для профилей станции.
     * `true` — демон автоматически поднимет профили; `false` — остановит; `null` — ручной режим.
     *
     * @return array{workstation_id: string, desired_running: ?bool, updated_profiles: list<string>}
     */
    public function setProfilesDesiredRunning(string $workstationId, ?bool $desiredRunning, ?string $profileName = null): array
    {
        if (! Str::isUuid($workstationId)) {
            throw new \InvalidArgumentException("Invalid workstation UUID: {$workstationId}");
        }

        return DB::transaction(function () use ($workstationId, $desiredRunning, $profileName): array {
            $exists = DB::table('prc_desktop_workstations')->where('id', $workstationId)->lockForUpdate()->first(['id']);
            if ($exists === null) {
                throw new \DomainException("Workstation {$workstationId} not found.");
            }

            $query = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->orderBy('profile_name');

            if ($profileName !== null && trim($profileName) !== '') {
                $query->where('profile_name', trim($profileName));
            }

            $bindings = $query->lockForUpdate()->get(['id', 'profile_name', 'metadata']);
            if ($profileName !== null && trim($profileName) !== '' && $bindings->isEmpty()) {
                throw new \DomainException("Profile '{$profileName}' not found on workstation {$workstationId}.");
            }

            $updated = [];
            foreach ($bindings as $binding) {
                $meta = is_string($binding->metadata)
                    ? json_decode($binding->metadata, true, 16, JSON_THROW_ON_ERROR)
                    : [];
                if (! is_array($meta)) {
                    $meta = [];
                }

                if ($desiredRunning === null) {
                    unset($meta['desired_running']);
                } else {
                    $meta['desired_running'] = $desiredRunning;
                }

                DB::table('prc_desktop_profile_bindings')
                    ->where('id', $binding->id)
                    ->update([
                        'metadata' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);

                $updated[] = self::str($binding->profile_name);
            }

            if ($updated !== []) {
                DesktopCentrifugoOutbox::configurationChanged($workstationId);
            }

            return [
                'workstation_id' => $workstationId,
                'desired_running' => $desiredRunning,
                'updated_profiles' => $updated,
            ];
        });
    }

    /**
     * Задать браузерный драйвер (`driver_kind`) для выбранного профиля или всех профилей станции.
     *
     * @return array{workstation_id: string, driver_kind: string, updated_profiles: list<string>}
     */
    public function setProfileDriverKind(string $workstationId, string $driverKind, ?string $profileName = null): array
    {
        if (! Str::isUuid($workstationId)) {
            throw new \InvalidArgumentException("Invalid workstation UUID: {$workstationId}");
        }
        if (! in_array($driverKind, self::ALLOWED_DRIVER_KINDS, true)) {
            throw new \InvalidArgumentException(
                'Invalid driver_kind. Allowed: '.implode(', ', self::ALLOWED_DRIVER_KINDS).'.',
            );
        }

        $targetProfile = $profileName !== null && trim($profileName) !== '' ? trim($profileName) : null;
        if ($targetProfile !== null) {
            $this->assertValidProfileName($targetProfile);
        }

        return DB::transaction(function () use ($workstationId, $driverKind, $targetProfile): array {
            $workstation = DB::table('prc_desktop_workstations')
                ->where('id', $workstationId)
                ->lockForUpdate()
                ->first(['id', 'route_profile_key']);
            if ($workstation === null) {
                throw new \DomainException("Workstation not found: {$workstationId}");
            }

            $query = DB::table('prc_desktop_profile_bindings')
                ->where('workstation_id', $workstationId)
                ->orderBy('profile_name')
                ->lockForUpdate();

            if ($targetProfile !== null) {
                $query->where('profile_name', $targetProfile);
            }

            $bindings = $query->get([
                'id',
                'profile_name',
                'route_id',
                'auto_managed',
                'binding_revision',
                'metadata',
            ]);
            if ($targetProfile !== null && $bindings->isEmpty()) {
                throw new \DomainException("Profile '{$targetProfile}' not found on workstation {$workstationId}.");
            }

            $wsRouteProfileKey = self::nullableStr($workstation->route_profile_key);
            $activeProfileProxyRoutes = ($wsRouteProfileKey !== null && $wsRouteProfileKey !== '')
                ? $this->activeProfileProxyRouteIds($wsRouteProfileKey)
                : null;

            $updated = [];
            foreach ($bindings as $binding) {
                $meta = is_string($binding->metadata) && $binding->metadata !== ''
                    ? json_decode($binding->metadata, true, 16, JSON_THROW_ON_ERROR)
                    : [];
                if (! is_array($meta)) {
                    $meta = [];
                }
                $meta['driver_kind'] = $driverKind;

                $routeId = self::nullableStr($binding->route_id);
                $nextRevision = self::intVal($binding->binding_revision) + 1;
                $allowDirect = self::metadataAllowsDirect($meta);
                $removedFromProfile = (bool) $binding->auto_managed
                    && $activeProfileProxyRoutes !== null
                    && $routeId !== null
                    && ! in_array($routeId, $activeProfileProxyRoutes, true);

                $descriptor = $this->computeDesiredDescriptor(
                    $nextRevision,
                    $routeId,
                    $removedFromProfile,
                    $allowDirect,
                );

                DB::table('prc_desktop_profile_bindings')
                    ->where('id', $binding->id)
                    ->update([
                        'metadata' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        'binding_revision' => $nextRevision,
                        'desired_generation' => $descriptor['generation'],
                        'apply_status' => 'pending_sync',
                        'apply_error' => null,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);

                $updated[] = self::str($binding->profile_name);
            }

            if ($updated !== []) {
                DesktopCentrifugoOutbox::configurationChanged($workstationId);
            }

            return [
                'workstation_id' => $workstationId,
                'driver_kind' => $driverKind,
                'updated_profiles' => $updated,
            ];
        });
    }

    /**
     * Единый несекретный расчёт желаемой ревизии и ожидаемого статуса применения, общий для
     * /api/desktop/v1/config и desktop:workstation status.
     *
     * @return array{generation: string, expected_status: 'applied'|'blocked', mode: 'proxy'|'direct'|'blocked', block_reason: ?string, route: ?Route, endpoint: ?Endpoint}
     */
    private function computeDesiredDescriptor(int $bindingRevision, ?string $routeId, bool $removedFromProfile = false, bool $allowDirect = false): array
    {
        if ($removedFromProfile) {
            return [
                'generation' => sprintf('b%d:removed_from_profile', $bindingRevision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'removed_from_profile',
                'route' => null,
                'endpoint' => null,
            ];
        }

        if ($routeId === null) {
            if ($allowDirect) {
                return [
                    'generation' => sprintf('b%d:direct', $bindingRevision),
                    'expected_status' => 'applied',
                    'mode' => 'direct',
                    'block_reason' => null,
                    'route' => null,
                    'endpoint' => null,
                ];
            }

            return [
                'generation' => sprintf('b%d:unbound', $bindingRevision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'unbound',
                'route' => null,
                'endpoint' => null,
            ];
        }

        $route = $this->findSystemRoute($routeId);
        if ($route === null) {
            return [
                'generation' => sprintf('b%d:route_missing', $bindingRevision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'route_missing',
                'route' => null,
                'endpoint' => null,
            ];
        }

        if ($route->isRetired() || ! $route->enabled) {
            return [
                'generation' => sprintf('b%d:r%d:disabled', $bindingRevision, $route->revision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => $route->isRetired() ? 'route_retired' : 'route_disabled',
                'route' => $route,
                'endpoint' => null,
            ];
        }

        if ($route->kind === RouteKind::Direct && $allowDirect) {
            if ($this->isRouteUnhealthy($route->id->value)) {
                return [
                    'generation' => sprintf('b%d:r%d:unhealthy', $bindingRevision, $route->revision),
                    'expected_status' => 'blocked',
                    'mode' => 'blocked',
                    'block_reason' => 'route_unhealthy',
                    'route' => $route,
                    'endpoint' => null,
                ];
            }

            return [
                'generation' => sprintf('b%d:r%d:direct', $bindingRevision, $route->revision),
                'expected_status' => 'applied',
                'mode' => 'direct',
                'block_reason' => null,
                'route' => $route,
                'endpoint' => null,
            ];
        }

        if ($route->kind !== RouteKind::Proxy || $route->endpointId === null) {
            return [
                'generation' => sprintf('b%d:r%d:direct_forbidden', $bindingRevision, $route->revision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'direct_route_forbidden',
                'route' => $route,
                'endpoint' => null,
            ];
        }

        $endpoint = $this->findSystemEndpoint($route->endpointId->value);
        if ($endpoint === null || $endpoint->isRetired()) {
            return [
                'generation' => sprintf('b%d:r%d:endpoint_retired', $bindingRevision, $route->revision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'endpoint_retired',
                'route' => $route,
                'endpoint' => null,
            ];
        }

        if (! in_array($endpoint->protocol, [ProxyProtocol::Http, ProxyProtocol::Https, ProxyProtocol::Socks5], true)) {
            return [
                'generation' => sprintf('b%d:r%d:e%d:unsupported_protocol', $bindingRevision, $route->revision, $endpoint->revision),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'unsupported_protocol',
                'route' => $route,
                'endpoint' => $endpoint,
            ];
        }

        if ($this->isRouteUnhealthy($route->id->value)) {
            return [
                'generation' => sprintf('b%d:r%d:e%d:c%d:unhealthy', $bindingRevision, $route->revision, $endpoint->revision, $endpoint->credentialVersion()),
                'expected_status' => 'blocked',
                'mode' => 'blocked',
                'block_reason' => 'route_unhealthy',
                'route' => $route,
                'endpoint' => $endpoint,
            ];
        }

        return [
            'generation' => sprintf(
                'b%d:r%d:e%d:c%d',
                $bindingRevision,
                $route->revision,
                $endpoint->revision,
                $endpoint->credentialVersion(),
            ),
            'expected_status' => 'applied',
            'mode' => 'proxy',
            'block_reason' => null,
            'route' => $route,
            'endpoint' => $endpoint,
        ];
    }

    private function computeDesiredGeneration(int $bindingRevision, ?string $routeId, bool $allowDirect = false): string
    {
        return $this->computeDesiredDescriptor($bindingRevision, $routeId, allowDirect: $allowDirect)['generation'];
    }

    /** @return list<string> */
    private function activeProfileProxyRouteIds(string $profileKey): array
    {
        return $this->activeProfileRouteIds($profileKey, includeDirect: false);
    }

    /** @return list<string> */
    private function activeProfileRouteIds(string $profileKey, bool $includeDirect): array
    {
        $tables = PackageSchema::tables();
        $profileId = DB::table($tables['route_profiles'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('profile_key', $profileKey)
            ->whereNull('retired_at')
            ->value('id');
        if (! is_string($profileId)) {
            return [];
        }

        $kinds = $includeDirect
            ? [RouteKind::Proxy->value, RouteKind::Direct->value]
            : [RouteKind::Proxy->value];

        return array_values(
            DB::table($tables['route_profile_members'].' as m')
                ->join($tables['routes'].' as r', 'r.id', '=', 'm.route_id')
                ->where('m.tenant_key', TenantKey::SYSTEM)
                ->where('r.tenant_key', TenantKey::SYSTEM)
                ->where('m.profile_id', $profileId)
                ->whereNull('r.retired_at')
                ->whereIn('r.kind', $kinds)
                ->orderBy('r.id')
                ->pluck('r.id')
                ->filter(static fn (mixed $id): bool => is_string($id))
                ->all(),
        );
    }

    /** @return list<string> */
    private function activeProfileKeysForRoute(string $routeId): array
    {
        $tables = PackageSchema::tables();

        return array_values(
            DB::table($tables['route_profile_members'].' as m')
                ->join($tables['route_profiles'].' as p', 'p.id', '=', 'm.profile_id')
                ->where('m.tenant_key', TenantKey::SYSTEM)
                ->where('p.tenant_key', TenantKey::SYSTEM)
                ->where('m.route_id', $routeId)
                ->whereNull('p.retired_at')
                ->orderBy('p.profile_key')
                ->pluck('p.profile_key')
                ->filter(static fn (mixed $key): bool => is_string($key) && $key !== '')
                ->all(),
        );
    }

    public static function metadataDriverKind(mixed $rawMetadata): string
    {
        $decoded = null;
        if (is_array($rawMetadata)) {
            $decoded = $rawMetadata;
        } elseif (is_string($rawMetadata) && $rawMetadata !== '') {
            try {
                $parsed = json_decode($rawMetadata, true, 16, JSON_THROW_ON_ERROR);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            } catch (\JsonException) {
                return self::DEFAULT_DRIVER_KIND;
            }
        }

        $kind = $decoded['driver_kind'] ?? null;
        if (is_string($kind) && in_array($kind, self::ALLOWED_DRIVER_KINDS, true)) {
            return $kind;
        }

        return self::DEFAULT_DRIVER_KIND;
    }

    private static function metadataAllowsDirect(mixed $rawMetadata): bool
    {
        if (is_array($rawMetadata)) {
            return ($rawMetadata['allow_direct'] ?? false) === true;
        }
        if (! is_string($rawMetadata) || $rawMetadata === '') {
            return false;
        }
        try {
            $decoded = json_decode($rawMetadata, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return is_array($decoded) && ($decoded['allow_direct'] ?? false) === true;
    }

    private function findSystemRoute(string $routeId): ?Route
    {
        $tables = PackageSchema::tables();
        $row = DB::table($tables['routes'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('id', $routeId)
            ->first();

        return $row !== null ? CatalogRowMapper::route($row) : null;
    }

    private function findSystemEndpoint(string $endpointId): ?Endpoint
    {
        $tables = PackageSchema::tables();
        $row = DB::table($tables['endpoints'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('id', $endpointId)
            ->first();

        return $row !== null ? CatalogRowMapper::endpoint($row) : null;
    }

    private function isRouteUnhealthy(string $routeId): bool
    {
        $tables = PackageSchema::tables();
        if (! isset($tables['route_health'])) {
            return false;
        }

        return DB::table($tables['route_health'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('route_id', $routeId)
            ->where('state', 'open')
            ->whereRaw("(open_until IS NULL OR open_until > clock_timestamp() OR starts_with(COALESCE(reason_code, ''), 'credential_hold'))")
            ->exists();
    }

    private function compareGenerations(string $incoming, string $current): int
    {
        $a = $this->parseGenerationTuple($incoming);
        $b = $this->parseGenerationTuple($current);
        if ($a === null || $b === null) {
            return 0;
        }

        return $a <=> $b;
    }

    /** @return ?array{0: int, 1: int, 2: int, 3: int} */
    private function parseGenerationTuple(string $generation): ?array
    {
        if (preg_match('/^b(\d+)(?::r(\d+))?(?::e(\d+))?(?::c(\d+))?(?::|$)/', $generation, $m) !== 1) {
            return null;
        }

        return [
            (int) $m[1],
            isset($m[2]) ? (int) $m[2] : 0,
            isset($m[3]) ? (int) $m[3] : 0,
            isset($m[4]) ? (int) $m[4] : 0,
        ];
    }

    private function isBlockedGeneration(string $generation): bool
    {
        return preg_match(
            '/^b\d+(?::r\d+)?(?::e\d+)?(?::c\d+)?:(?:disabled|removed_from_profile|endpoint_retired|unbound|route_missing|direct_forbidden|unsupported_protocol|unhealthy|secret_unavailable|secret_missing)$/',
            $generation,
        ) === 1;
    }

    private static function canonicalizeJson(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonicalizeJson(...), $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalizeJson($v);
        }

        return $value;
    }

    private function assertValidProfileName(string $profileName): void
    {
        if (preg_match('/^[a-z0-9-]{1,48}$/', $profileName) !== 1) {
            throw new \InvalidArgumentException('Profile name must be 1..48 lowercase letters, digits or hyphens.');
        }
    }

    private static function str(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    private static function nullableStr(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    private static function intVal(mixed $value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }
}
