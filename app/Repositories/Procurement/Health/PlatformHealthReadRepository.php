<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Health;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class PlatformHealthReadRepository
{
    public function platformCode(int $platformId): mixed
    {
        return DB::table('prc_platforms')->where('id', $platformId)->value('code');
    }

    public function platformId(string $platformCode): mixed
    {
        return DB::table('prc_platforms')->where('code', $platformCode)->value('id');
    }

    /** @return Collection<int, \stdClass> */
    public function diagnosticTargets(string $origin): Collection
    {
        return DB::table('prc_source_targets')
            ->where('capability', 'diagnostic')
            ->where('canonical_origin', $origin)
            ->whereNull('retired_at')
            ->limit(2)
            ->get(['platform_id', 'provider_key']);
    }

    public function cardChecks(string $code, CarbonInterface $from, CarbonInterface $to): LedgerRow
    {
        return LedgerRow::one("SELECT count(*) FILTER (WHERE verdict IN ('accepted','contract_failure'))::bigint AS sample,
            count(*) FILTER (WHERE verdict='contract_failure')::bigint AS bad FROM (
                SELECT DISTINCT ON (input_hash) details->>'verdict' AS verdict
                FROM prc_observations WHERE kind='adapter_validation' AND stale=false
                AND details->'contract'->>'platform_code'=? AND details->'contract'->>'capability'='detail'
                AND occurred_at BETWEEN ? AND ? ORDER BY input_hash,occurred_at DESC,observation_id DESC
            ) observations", [$code, $from->format('Y-m-d H:i:s.uP'), $to->format('Y-m-d H:i:s.uP')])
            ?? throw new \LogicException('Missing diagnostic aggregate.');
    }

    public function listingChecks(string $code, CarbonInterface $from, CarbonInterface $to): LedgerRow
    {
        return LedgerRow::one("SELECT count(*) FILTER (WHERE verdict IN ('accepted','contract_failure'))::bigint AS sample,
            count(*) FILTER (WHERE verdict='contract_failure')::bigint AS bad,
            count(*) FILTER (WHERE verdict NOT IN ('accepted','contract_failure'))::bigint AS incomplete FROM (
                SELECT DISTINCT ON (input_hash) details->>'verdict' AS verdict
                FROM prc_observations WHERE kind='adapter_validation' AND stale=false
                AND details->'contract'->>'platform_code'=? AND details->'contract'->>'capability'='listing'
                AND occurred_at BETWEEN ? AND ? ORDER BY input_hash,occurred_at DESC,observation_id DESC
            ) observations", [$code, $from->format('Y-m-d H:i:s.uP'), $to->format('Y-m-d H:i:s.uP')])
            ?? throw new \LogicException('Missing diagnostic aggregate.');
    }
}
