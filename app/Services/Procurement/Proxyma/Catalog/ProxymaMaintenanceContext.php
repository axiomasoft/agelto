<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Support\Database\TransactionGuard;
use Closure;
use Illuminate\Support\Facades\Log;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Policy\TenantContext;
use Proxyma\Domain\Policy\TenantKey;
use stdClass;

final class ProxymaMaintenanceContext
{
    public const string RECONCILE = 'execution.reconcile';

    public const string PRUNE = 'execution.retention.prune';

    public const string DESKTOP_CREDENTIAL_RESOLVE = 'catalog.credential.resolve';

    public const string CATALOG_TARGET_UPSERT = 'catalog.target.upsert';

    public const string CATALOG_TARGET_RETIRE = 'catalog.target.retire';

    public const string CATALOG_POLICY_INIT = 'catalog.policy.init';

    public const string BROWSEHUB_CATALOG_READ = 'browsehub.catalog.read';

    /** @var array<string, list<string>> */
    private const array ALLOWED_ABILITIES = [
        self::RECONCILE => [self::RECONCILE],
        self::PRUNE => [self::PRUNE],
        self::DESKTOP_CREDENTIAL_RESOLVE => [self::DESKTOP_CREDENTIAL_RESOLVE],
        self::CATALOG_TARGET_UPSERT => [self::CATALOG_TARGET_UPSERT],
        self::CATALOG_TARGET_RETIRE => [self::CATALOG_TARGET_RETIRE],
        self::CATALOG_POLICY_INIT => ['policy.update', 'policy.scope.global.edit'],
        self::BROWSEHUB_CATALOG_READ => [
            'catalog.route.read',
            'catalog.route.list',
            'catalog.route.select',
            'catalog.endpoint.read',
            'catalog.profile.read',
            'catalog.profile.list',
            'catalog.profile.select',
            'catalog.credential.resolve',
        ],
    ];

    /** @var list<object> */
    private array $owners = [];

    private int|false $pid = false;

    private ?string $ability = null;

    public function context(): ?TenantContext
    {
        return ! $this->isActive() ? null : new TenantContext(TenantKey::system(), new ActorRef('worker', 'proxyma-maintenance'));
    }

    public function isActive(?string $ability = null): bool
    {
        if ($this->owners === [] || $this->pid !== getmypid()) {
            return false;
        }

        return $ability === null || $this->ability === $ability;
    }

    /** @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $ability, Closure $callback): mixed
    {
        $owner = new stdClass;
        $this->begin(ability: $ability, owner: $owner);

        try {
            return $callback();
        } finally {
            $this->end($owner);
        }
    }

    public function begin(string $ability, object $owner): void
    {
        if (! array_key_exists($ability, self::ALLOWED_ABILITIES)) {
            throw new AuthorizationDenied;
        }

        if ($ability === self::PRUNE) {
            TransactionGuard::forbidActive('Proxyma retention');
        }

        if ($this->owners !== []) {
            if (! $this->isActive($ability)) {
                throw new AuthorizationDenied;
            }
            $this->owners[] = $owner;

            return;
        }

        $this->pid = getmypid();
        $this->owners = [$owner];
        $this->ability = $ability;
    }

    public function end(object $owner): void
    {
        if ($this->owners === []) {
            return;
        }

        $lastIndex = array_key_last($this->owners);
        if ($this->owners[$lastIndex] === $owner) {
            array_pop($this->owners);
        } else {
            $index = array_search($owner, $this->owners, true);
            if ($index !== false) {
                array_splice($this->owners, (int) $index, 1);
                Log::warning('proxyma.maintenance.owner_out_of_order');
            }
        }

        if ($this->owners === []) {
            $this->ability = null;
        }
    }

    public function authorize(ActorRef $actor, TenantKey $tenant, string $ability): void
    {
        $context = $this->context();
        $granted = $this->ability === null ? [] : (self::ALLOWED_ABILITIES[$this->ability] ?? []);
        if ($context === null || ! $tenant->isSystem() || $context->actor->type !== $actor->type
            || $context->actor->id !== $actor->id || ! in_array($ability, $granted, true)) {
            throw new AuthorizationDenied;
        }
    }
}
