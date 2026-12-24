<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Enums\Procurement\Network\SourceCapability;
use App\Repositories\Procurement\Proxy\TargetMappingRepository;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\Target;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;

/** @phpstan-import-type SourceRow from TargetMappingRepository */
final readonly class TargetCatalogAdapter
{
    public function __construct(private ConnectionScope $scope, private CatalogQueries $catalog,
        private TargetMappingRepository $mappings = new TargetMappingRepository,
    ) {}

    public function platform(string $code, string $key, string $capability): Target
    {
        $source = $this->mappings->platform($this->scope->connection, $code, $key, $capability);

        return $this->mapped($source);
    }

    public function provider(ProviderKey $provider, string $key, string $capability = SourceCapability::Provider->value): Target
    {
        $source = $this->mappings->provider($this->scope->connection, $provider, $key, $capability);

        return $this->mapped($source);
    }

    public function redirect(Uuid $from, Uuid $to, CanonicalOrigin $origin): Target
    {
        $source = $this->sourceFor($from);
        $destination = $this->sourceFor($to);
        $this->mapped($source);
        if ($source === null || $destination === null || $source->platform_id !== $destination->platform_id
            || $source->provider_key !== $destination->provider_key || $source->capability !== $destination->capability
            || ! CanonicalOrigin::fromUrl($destination->canonical_origin)->equals($origin)) {
            throw new \DomainException('Redirect target ownership, capability or origin mismatch.');
        }

        return $this->mapped($destination);
    }

    /** @return SourceRow|null */
    public function sourceFor(Uuid $target): ?object
    {
        return $this->mappings->sourceFor($this->scope->connection, $target);
    }

    /** @param SourceRow|null $source */
    private function mapped(?object $source): Target
    {
        $target = $source === null ? null : $this->catalog->findTarget(TenantKey::system(), new Uuid($source->target_id));
        if ($source === null || $target === null || $target->isRetired()
            || (int) $source->source_revision !== (int) $source->policy_version
            || ! $target->origin->equals(CanonicalOrigin::fromUrl($source->canonical_origin))) {
            throw new \DomainException('Missing, stale or retired target mapping.');
        }

        return $target;
    }
}
