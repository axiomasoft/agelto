<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use BrowseHub\Contracts\Routing\AllowedHostsResolver;
use BrowseHub\Infrastructure\Eloquent\Task;
use Override;

/** Both enqueue and claim use the task namespace and the current platform policy. */
final class PlatformRedirectHosts implements AllowedHostsResolver
{
    /** @return list<string> */
    #[Override]
    public function resolveForUrl(string $targetUrl, ?Task $task = null): array
    {
        $host = parse_url($targetUrl, PHP_URL_HOST);
        if (! is_string($host) || $host === '' || str_contains($host, '*')) {
            return [];
        }
        $host = strtolower($host);
        $code = $task?->namespace;
        if (! is_string($code) || ! preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $code)) {
            return [$host];
        }
        $trusted = config("platforms.$code.documents_allowed_hosts");
        if (! is_array($trusted) || ! array_is_list($trusted) || ! in_array($host, $trusted, true)) {
            return [$host];
        }
        foreach ($trusted as $name) {
            if (! is_string($name) || ! filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || filter_var($name, FILTER_VALIDATE_IP) !== false || $name !== strtolower($name) || str_ends_with($name, '.')) {
                return [$host];
            }
        }

        return array_values(array_unique([$host, ...$trusted]));
    }
}
