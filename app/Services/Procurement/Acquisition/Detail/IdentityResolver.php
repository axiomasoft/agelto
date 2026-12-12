<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Detail;

use App\Dto\Procurement\Acquisition\Control\ProcurementIdentity;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Repositories\Procurement\Crawler\AcquisitionReadRepository;
use App\Services\Procurement\Platform\PlatformRegistry;

final readonly class IdentityResolver
{
    public function __construct(private AcquisitionReadRepository $acquisitions, private PlatformRegistry $platforms) {}

    public function forRegistry(int $registryId, string $value, ?string $registryCode = null): ProcurementIdentity
    {
        $row = $this->acquisitions->registry($registryId);
        if ($row === null || ! isset($row->code, $row->platform_code, $row->platform_id)
            || ! is_string($row->code) || ($registryCode !== null && $row->code !== $registryCode)
            || ! is_string($row->platform_code) || ! is_int($row->platform_id)) {
            throw new \InvalidArgumentException('Unknown identity registry.');
        }
        $platform = new PlatformCode($row->platform_code);
        $registry = $this->platforms->get($platform)->registries->get($row->code);

        return new ProcurementIdentity((int) $row->platform_id, $registryId,
            new SourceIdentity($platform, $registry->primaryIdentityType, new SourceIdentifierValue($value)));
    }

    /**
     * @param  list<SourceIdentity>  $sources
     * @return list<ProcurementIdentity>
     */
    public function resolvePage(int $registryId, string $registryCode, array $sources): array
    {
        if ($sources === []) {
            return [];
        }
        $first = $this->forRegistry($registryId, $sources[0]->value->value, $registryCode);
        $identities = [];
        foreach ($sources as $source) {
            if ($source->platform->value !== $first->source->platform->value || $source->type->value !== $first->source->type->value) {
                throw new \InvalidArgumentException('Source identity does not match request registry.');
            }
            $identities[] = new ProcurementIdentity($first->platformId, $registryId, $source);
        }

        return $identities;
    }

    public function resolve(int $registryId, SourceIdentity $source): ProcurementIdentity
    {
        $identity = $this->forRegistry($registryId, $source->value->value);
        if ($identity->source->toArray() !== $source->toArray()) {
            throw new \InvalidArgumentException('Source identity does not match request registry.');
        }

        return $identity;
    }
}
