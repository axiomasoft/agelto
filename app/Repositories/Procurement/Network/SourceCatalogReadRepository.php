<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Network;

use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class SourceCatalogReadRepository
{
    public function platform(string $code): ?LedgerRow
    {
        return LedgerRow::one('SELECT id FROM prc_platforms WHERE code = ?', [$code]);
    }

    public function target(?int $platformId, ?string $provider, string $targetKey, string $origin): ?LedgerRow
    {
        return LedgerRow::one('SELECT id, endpoint_policy::text AS endpoint_policy FROM prc_source_targets
            WHERE platform_id IS NOT DISTINCT FROM ?::bigint AND provider_key IS NOT DISTINCT FROM ?::text
              AND target_key = ? AND canonical_origin = ? AND retired_at IS NULL',
            [$platformId, $provider, $targetKey, $origin]);
    }

    public function platformRow(?int $platformId): ?LedgerRow
    {
        return LedgerRow::one('SELECT code FROM prc_platforms WHERE id = ?', [$platformId]);
    }
}
