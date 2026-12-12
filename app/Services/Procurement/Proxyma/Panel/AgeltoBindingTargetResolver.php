<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Proxy\PanelTargetRepository;
use App\Support\Database\SqlRow;
use Override;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Filament\Contracts\BindingTargetResolver;

/**
 * Позволяет выбирать цели (targets) по понятному названию площадки и домену вместо сырого source:<uuid>.
 */
final readonly class AgeltoBindingTargetResolver implements BindingTargetResolver
{
    public function __construct(
        private TenantContextResolver $tenants,
        private PanelTargetRepository $records = new PanelTargetRepository,
    ) {}

    #[Override]
    public function options(string $search = ''): array
    {
        $tenant = $this->tenants->resolve()->tenant->value;
        $records = $this->records->options($tenant, $search, $search === '' ? [] : $this->hostsMatchingPlatformSearch($search));

        $options = [];
        foreach ($records as $record) {
            $row = SqlRow::from($record);
            $options[$row->string('id')] = $this->formatLabel($row->string('target_key'), $row->string('canonical_origin'));
        }

        return $options;
    }

    #[Override]
    public function label(string $targetId): ?string
    {
        $tenant = $this->tenants->resolve()->tenant->value;
        $record = $this->records->label($tenant, $targetId);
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
            foreach (PanelTargetRepository::publicPlatforms() as $platform) {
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
