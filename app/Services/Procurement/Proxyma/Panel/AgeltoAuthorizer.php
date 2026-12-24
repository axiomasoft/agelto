<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use Illuminate\Support\Facades\Log;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

final readonly class AgeltoAuthorizer implements Authorizer
{
    public function __construct(private RuntimeCaller $runtime, private UiAuthorizer $operators, private ProxymaMaintenanceContext $maintenance) {}

    public function authorize(ActorRef $actor, TenantKey $tenant, string $ability, Uuid $resourceId): void
    {
        try {
            if ($this->maintenance->context() !== null) {
                $this->maintenance->authorize(actor: $actor, tenant: $tenant, ability: $ability);
            } elseif ($this->runtime->context() !== null) {
                $this->runtime->authorize($actor, $tenant, $ability, $resourceId);
            } else {
                $this->operators->authorize($actor, $tenant, $ability, $resourceId);
            }
        } catch (AuthorizationDenied $denied) {
            self::record($actor, $tenant, $ability, $resourceId, false);

            throw $denied;
        }

        if ($ability === 'catalog.credential.resolve') {
            // Подтверждает допуск до расшифровки. Само значение сюда не передаётся.
            self::record($actor, $tenant, $ability, $resourceId, true);
        }
    }

    private static function record(ActorRef $actor, TenantKey $tenant, string $ability, Uuid $resourceId, bool $allowed): void
    {
        Log::channel('network')->log($allowed ? 'notice' : 'warning', 'proxyma.access', [
            'allowed' => $allowed,
            'ability' => preg_match('/^[a-z_.-]{1,80}$/D', $ability) === 1 ? $ability : 'unknown',
            'actor_type' => $actor->type,
            'actor_hash' => hash('sha256', $actor->id),
            'tenant_hash' => hash('sha256', $tenant->value),
            'resource_id' => $resourceId->value,
        ]);
    }
}
