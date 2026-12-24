<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use Illuminate\Support\Facades\Config;

/** GC requires explicit inclusion and an independent list of trusted document hosts per source. */
final readonly class RetentionPlatforms
{
    /** @param array<string,list<string>> $hosts */
    private function __construct(private array $hosts) {}

    public static function configured(): self
    {
        $legacy = Config::string('documents.retention.platform', Config::string('platforms.legacy_document_platform'));
        $codes = Config::get('documents.retention.platforms') ?? [$legacy];
        if (! is_array($codes) || ! array_is_list($codes)) {
            return new self([]);
        }

        $policies = [];
        foreach ($codes as $code) {
            if (! is_string($code)) {
                return new self([]);
            }
            try {
                $code = (new PlatformCode($code))->value;
            } catch (\InvalidArgumentException) {
                return new self([]);
            }
            $hosts = Config::get('platforms.'.$code.'.documents_allowed_hosts');
            if (! is_array($hosts) || ! array_is_list($hosts) || $hosts === []) {
                continue;
            }
            $trusted = [];
            foreach ($hosts as $host) {
                if (! is_string($host) || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                    || filter_var($host, FILTER_VALIDATE_IP) !== false || $host !== strtolower($host) || str_ends_with($host, '.')) {
                    continue 2;
                }
                if ($code !== $legacy || in_array($host, Config::array('documents.allowed_hosts', $hosts), true)) {
                    $trusted[] = $host;
                }
            }
            if ($trusted !== []) {
                $policies[$code] = $trusted;
            }
        }
        ksort($policies);

        return new self($policies);
    }

    public function permits(string $platform, string $host): bool
    {
        return in_array($host, $this->hosts[$platform] ?? [], true);
    }

    public function binding(): string
    {
        return json_encode(array_keys($this->hosts), JSON_THROW_ON_ERROR);
    }

    public function cursorKey(): string
    {
        return count($this->hosts) === 1 ? array_key_first($this->hosts) : 'scope-'.hash('sha256', $this->binding());
    }
}
