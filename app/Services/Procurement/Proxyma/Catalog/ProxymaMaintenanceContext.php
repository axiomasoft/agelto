<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use Closure;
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

    /** @var array<string, list<string>> */
    private const array ALLOWED_ABILITIES = [
        self::RECONCILE => [self::RECONCILE],
        self::PRUNE => [self::PRUNE],
        self::DESKTOP_CREDENTIAL_RESOLVE => [self::DESKTOP_CREDENTIAL_RESOLVE],
        self::CATALOG_TARGET_UPSERT => [self::CATALOG_TARGET_UPSERT],
        self::CATALOG_TARGET_RETIRE => [self::CATALOG_TARGET_RETIRE],
        self::CATALOG_POLICY_INIT => ['policy.update', 'policy.scope.global.edit'],
    ];

    private ?object $owner = null;

    private ?string $ability = null;

    public function context(): ?TenantContext
    {
        return $this->owner === null ? null : new TenantContext(TenantKey::system(), new ActorRef('worker', 'proxyma-maintenance'));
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
        if ($this->owner !== null || ! array_key_exists($ability, self::ALLOWED_ABILITIES)) {
            throw new AuthorizationDenied;
        }

        $this->owner = $owner;
        $this->ability = $ability;
    }

    public function end(object $owner): void
    {
        if ($this->owner === $owner) {
            $this->owner = null;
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
