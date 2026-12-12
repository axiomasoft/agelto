<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Documents;

use BrowseHub\Contracts\Routing\AllowedHostsResolver;
use BrowseHub\Infrastructure\Eloquent\Task;
use Override;

/**
 * Resolves exact lowercase redirect hostnames allowed for EIS and configured procurement documents (zero wildcards).
 */
final class EisRedirectHostsResolver implements AllowedHostsResolver
{
    /** @var list<string> */
    private const array EIS_HOSTS = [
        'zakupki.gov.ru',
        'filestore.zakupki.gov.ru',
        'epz.zakupki.gov.ru',
        'storage.zakupki.gov.ru',
    ];

    /** @return list<string> */
    #[Override]
    public function resolveForUrl(string $targetUrl, ?Task $task = null): array
    {
        $hosts = [];
        $sourceHost = parse_url($targetUrl, PHP_URL_HOST);
        $normalizedSourceHost = is_string($sourceHost) && trim($sourceHost) !== '' ? strtolower(trim($sourceHost)) : null;
        if ($normalizedSourceHost !== null && ! str_contains($normalizedSourceHost, '*')) {
            $hosts[] = $normalizedSourceHost;
        }

        $configured = config('documents.allowed_hosts', []);
        if (is_array($configured)) {
            foreach ($configured as $host) {
                if (is_string($host) && trim($host) !== '' && ! str_contains($host, '*')) {
                    $hosts[] = strtolower(trim($host));
                }
            }
        }

        if (
            in_array('zakupki.gov.ru', $hosts, true)
            || ($normalizedSourceHost !== null && str_ends_with($normalizedSourceHost, '.zakupki.gov.ru'))
        ) {
            foreach (self::EIS_HOSTS as $eisHost) {
                $hosts[] = $eisHost;
            }
        }

        return array_values(array_unique($hosts));
    }
}
