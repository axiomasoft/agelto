<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Enums\Procurement\Network\SourceCapability;
use App\Models\Procurement\Proxyma\TargetLink;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

/**
 * @phpstan-type SourceRow object{id: string, platform_id: int|null, provider_key: string|null, capability: string, canonical_origin: string, policy_version: int, source_revision: int, target_id: string}&\stdClass
 */
final readonly class TargetMappingRepository
{
    /** @return SourceRow|null */
    public function platform(Connection $db, string $code, string $key, string $capability): ?object
    {
        return $this->first($this->source($db)->join('prc_platforms as p', 'p.id', '=', 's.platform_id')
            ->where('p.code', $code)->whereNull('s.provider_key')->where('s.target_key', $key)->where('s.capability', $capability));
    }

    /** @return SourceRow|null */
    public function provider(Connection $db, ProviderKey $provider, string $key, string $capability): ?object
    {
        return $this->first($this->source($db)->where('s.provider_key', $provider->value)->whereNull('s.platform_id')
            ->where('s.target_key', $key)->where('s.capability', $capability));
    }

    /** @return SourceRow|null */
    public function sourceFor(Connection $db, Uuid $target): ?object
    {
        return $this->first($this->source($db)->where('l.target_id', $target->value));
    }

    /** @return SourceRow|null */
    private function first(Builder $query): ?object
    {
        /** @var SourceRow|null $row */
        $row = $query->first(['s.*', 'l.target_id', 'l.source_revision']);

        return $row;
    }

    private function source(Connection $db): Builder
    {
        return $db->table((new TargetLink)->getTable().' as l')
            ->join('prc_source_targets as s', 's.id', '=', 'l.source_target_id')->where('l.tenant_key', TenantKey::SYSTEM)->whereNull('s.retired_at');
    }

    public function providerSource(Connection $db, string $id, string $provider): ?\stdClass
    {
        return $db->table('prc_source_targets')->where('id', $id)
            ->whereNull('platform_id')->where('provider_key', $provider)->whereNull('retired_at')->first();
    }

    /** @return array<array-key,mixed> */
    public function agentHubTargets(Connection $db, string $origin): array
    {
        return $db->table('prc_proxyma_target_links as l')
            ->join('prc_source_targets as s', 's.id', '=', 'l.source_target_id')
            ->where('s.provider_key', ProviderKey::AGENTHUB)
            ->where('s.capability', SourceCapability::Provider->value)
            ->where('s.canonical_origin', $origin)
            ->whereNull('s.retired_at')
            ->pluck('l.target_id')
            ->all();
    }
}
