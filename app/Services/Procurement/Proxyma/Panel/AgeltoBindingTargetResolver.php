<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use Illuminate\Support\Facades\DB;
use Override;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Filament\Contracts\BindingTargetResolver;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Позволяет выбирать цели (targets) по понятному ключу и домену вместо ручного ввода Target UUID.
 */
final readonly class AgeltoBindingTargetResolver implements BindingTargetResolver
{
    public function __construct(
        private TenantContextResolver $tenants,
    ) {}

    #[Override]
    public function options(string $search = ''): array
    {
        $tenant = $this->tenants->resolve()->tenant->value;
        $query = DB::table(PackageSchema::table('targets'))
            ->where('tenant_key', $tenant)
            ->whereNull('retired_at')
            ->orderBy('target_key')
            ->limit(50);

        if ($search !== '') {
            $like = '%'.substr($search, 0, 128).'%';
            $query->where(static function ($q) use ($like): void {
                $q->where('target_key', 'like', $like)
                    ->orWhere('canonical_origin', 'like', $like);
            });
        }

        $options = [];
        foreach ($query->get(['id', 'target_key', 'canonical_origin']) as $row) {
            $options[(string) $row->id] = "{$row->target_key} ({$row->canonical_origin})";
        }

        return $options;
    }

    #[Override]
    public function label(string $targetId): ?string
    {
        $tenant = $this->tenants->resolve()->tenant->value;
        $row = DB::table(PackageSchema::table('targets'))
            ->where('tenant_key', $tenant)
            ->where('id', $targetId)
            ->first(['target_key', 'canonical_origin']);

        return $row === null ? null : "{$row->target_key} ({$row->canonical_origin})";
    }
}
