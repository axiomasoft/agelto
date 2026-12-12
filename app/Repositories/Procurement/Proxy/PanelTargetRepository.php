<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Proxyma\TargetLink;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class PanelTargetRepository
{
    /** @return Collection<int, \stdClass> */
    public function forSettings(int|string|null $platform): Collection
    {
        return DB::table((new TargetLink)->getTable().' as l')->join('prc_source_targets as s', 's.id', '=', 'l.source_target_id')
            ->where('l.tenant_key', TenantKey::SYSTEM)->where('s.platform_id', $platform)->whereNull('s.retired_at')
            ->whereColumn('l.source_revision', 's.policy_version')->orderBy('s.target_key')->limit(64)->get(['l.target_id', 's.capability', 's.target_key']);
    }

    public function exists(string $table, TenantKey $tenant, Uuid $id): bool
    {
        return DB::table(PackageSchema::tables()[$table])
            ->where('tenant_key', $tenant->value)->where('id', $id->value)->exists();
    }

    /** @param list<string> $matchingHosts
     * @return Collection<int,\stdClass>
     */
    public function options(string $tenant, string $search, array $matchingHosts): Collection
    {
        $query = DB::table(PackageSchema::table('targets'))
            ->where('tenant_key', $tenant)
            ->whereNull('retired_at')
            ->orderBy('target_key')
            ->limit(50);

        if ($search !== '') {
            $like = '%'.substr($search, 0, 128).'%';

            $query->where(static function (Builder $q) use ($like, $matchingHosts): void {
                $q->where('target_key', 'ilike', $like)
                    ->orWhere('canonical_origin', 'ilike', $like);
                foreach ($matchingHosts as $host) {
                    $q->orWhere('canonical_origin', 'ilike', '%'.$host.'%');
                }
            });
        }

        return $query->get(['id', 'target_key', 'canonical_origin']);
    }

    public function label(string $tenant, string $targetId): ?object
    {
        return DB::table(PackageSchema::table('targets'))
            ->where('tenant_key', $tenant)
            ->where('id', $targetId)
            ->first(['target_key', 'canonical_origin']);
    }

    /** @return Collection<int, Platform> */
    public static function publicPlatforms(): Collection
    {
        return Platform::query()->where('is_public', true)->get(['code', 'name', 'base_url']);
    }
}
