<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox;

use App\Integrations\Sprintbox\Dto\DtoCast;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;

readonly class SprintboxConfig
{
    public function __construct(
        public string $baseUrl,
        public string $login,
        public string $apiKey,
        public int $timeout = 30,
        public int $retryTimes = 3,
        public int $retrySleepMs = 500,
    ) {
        if ($this->baseUrl === '') {
            throw new SprintboxException('Sprintbox base URL is not configured.');
        }

        // AUTH-KEY уходит в каждом запросе, поэтому допускается только https без userinfo, query и fragment.
        $url = parse_url($this->baseUrl);
        if (! is_array($url) || ($url['scheme'] ?? null) !== 'https' || ($url['host'] ?? '') === ''
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new SprintboxException('Sprintbox base URL must be an absolute https:// URL.');
        }

        if ($this->login === '' || $this->apiKey === '') {
            throw new SprintboxException('Sprintbox API credentials (login/api_key) are not configured.');
        }
    }

    public static function fromConfig(): self
    {
        $cfg = config('services.sprintbox', []);
        if (! is_array($cfg)) {
            $cfg = [];
        }

        return new self(
            baseUrl: rtrim(DtoCast::str($cfg['base_url'] ?? null, 'https://api.from.sh/sprintbox'), '/'),
            login: trim(DtoCast::str($cfg['login'] ?? null)),
            apiKey: trim(DtoCast::str($cfg['api_key'] ?? null)),
            timeout: max(1, DtoCast::int($cfg['timeout'] ?? null, 30)),
            retryTimes: max(1, DtoCast::int($cfg['retry_times'] ?? null, 3)),
            retrySleepMs: max(0, DtoCast::int($cfg['retry_sleep_ms'] ?? null, 500)),
        );
    }
}
