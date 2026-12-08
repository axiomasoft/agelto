<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Models\Procurement\Platform\Platform;
use App\Support\Database\SqlRow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Override;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Filament\Contracts\BindingTargetResolver;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Позволяет выбирать цели (targets) по понятному названию площадки и домену вместо сырого source:<uuid>.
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
            $matchingHosts = $this->hostsMatchingPlatformSearch($search);

            $query->where(static function (Builder $q) use ($like, $matchingHosts): void {
                $q->where('target_key', 'ilike', $like)
                    ->orWhere('canonical_origin', 'ilike', $like);
                foreach ($matchingHosts as $host) {
                    $q->orWhere('canonical_origin', 'ilike', '%'.$host.'%');
                }
            });
        }

        $options = [];
        foreach ($query->get(['id', 'target_key', 'canonical_origin']) as $record) {
            $row = SqlRow::from($record);
            $options[$row->string('id')] = $this->formatLabel($row->string('target_key'), $row->string('canonical_origin'));
        }

        return $options;
    }

    #[Override]
    public function label(string $targetId): ?string
    {
        $tenant = $this->tenants->resolve()->tenant->value;
        $record = DB::table(PackageSchema::table('targets'))
            ->where('tenant_key', $tenant)
            ->where('id', $targetId)
            ->first(['target_key', 'canonical_origin']);
        if ($record === null) {
            return null;
        }
        $row = SqlRow::from($record);

        return $this->formatLabel($row->string('target_key'), $row->string('canonical_origin'));
    }

    public function formatLabel(string $targetKey, string $canonicalOrigin): string
    {
        $parsedHost = parse_url($canonicalOrigin, PHP_URL_HOST);
        $host = is_string($parsedHost) && $parsedHost !== '' ? strtolower($parsedHost) : $canonicalOrigin;
        $port = parse_url($canonicalOrigin, PHP_URL_PORT);
        $hostDisplay = is_int($port) && ! in_array($port, [80, 443], true)
            ? "{$host}:{$port}"
            : $host;

        $platformName = self::platformMap()[$host] ?? null;
        $prefix = $platformName !== null ? "{$platformName} · " : '';

        if (preg_match('/^source:([0-9a-f-]{36})$/i', $targetKey, $matches) === 1) {
            return "{$prefix}{$hostDisplay} (#".substr($matches[1], 0, 8).')';
        }

        return "{$prefix}{$targetKey} ({$hostDisplay})";
    }

    /**
     * Memoized with once(): one platform query per process, as before, with a typed result and
     * a cache that the test lifecycle flushes between tests.
     *
     * @return array<string, string>
     */
    private static function platformMap(): array
    {
        return once(static function (): array {
            $map = [];
            foreach (Platform::query()->where('is_public', true)->get(['code', 'name', 'base_url']) as $platform) {
                $host = parse_url((string) $platform->base_url, PHP_URL_HOST);
                if (! is_string($host) || $host === '') {
                    continue;
                }
                $short = str_contains($platform->name, '(ЕИС)') ? 'ЕИС' : $platform->name;
                $map[strtolower($host)] = $short;
            }

            return $map;
        });
    }

    /** @return list<string> */
    private function hostsMatchingPlatformSearch(string $search): array
    {
        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return [];
        }

        $hosts = [];
        foreach (self::platformMap() as $host => $name) {
            if (str_contains(mb_strtolower($name), $needle)) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }
}
