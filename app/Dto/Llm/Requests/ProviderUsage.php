<?php

declare(strict_types=1);

namespace App\Dto\Llm\Requests;

use App\Services\Llm\Schema\CanonicalJson;

/** Output excludes thinking; pricing declares whether thinking is already billed with output. */
final readonly class ProviderUsage
{
    private const array REQUIRED_KEYS = [
        'uncached_input',
        'cached_input',
        'output',
        'thinking',
        'cache_storage_token_hours',
        'unknown',
    ];

    private const array OPTIONAL_V2_KEYS = [
        'cache_write_30m',
        'cache_write_12h',
    ];

    public function __construct(
        public int $uncachedInput,
        public int $cachedInput,
        public int $output,
        public int $thinking,
        public int $cacheStorageTokenHours,
        public bool $unknown,
        public int $cacheWrite30m = 0,
        public int $cacheWrite12h = 0,
    ) {
        foreach ([$uncachedInput, $cachedInput, $output, $thinking, $cacheStorageTokenHours, $cacheWrite30m, $cacheWrite12h] as $value) {
            if ($value < 0) {
                throw new \InvalidArgumentException('Invalid factual provider usage.');
            }
        }
    }

    public function json(): string
    {
        $payload = [
            'uncached_input' => $this->uncachedInput,
            'cached_input' => $this->cachedInput,
            'output' => $this->output,
            'thinking' => $this->thinking,
            'cache_storage_token_hours' => $this->cacheStorageTokenHours,
            'unknown' => $this->unknown,
        ];
        if ($this->cacheWrite30m > 0 || $this->cacheWrite12h > 0) {
            $payload['cache_write_30m'] = $this->cacheWrite30m;
            $payload['cache_write_12h'] = $this->cacheWrite12h;
        }

        return CanonicalJson::encode($payload);
    }

    public static function schemaVersionForJson(?string $json): ?int
    {
        if ($json === null) {
            return null;
        }
        $decoded = json_decode($json, associative: true, depth: 8, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid provider usage codec.');
        }

        return (array_key_exists('cache_write_30m', $decoded) || array_key_exists('cache_write_12h', $decoded)) ? 2 : 1;
    }

    public static function restore(string $json): self
    {
        $value = json_decode($json, associative: true, depth: 8, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new \InvalidArgumentException('Invalid provider usage codec.');
        }

        $presentKeys = array_keys($value);
        $allowedKeys = [...self::REQUIRED_KEYS, ...self::OPTIONAL_V2_KEYS];
        if (array_diff(self::REQUIRED_KEYS, $presentKeys) !== []
            || array_diff($presentKeys, $allowedKeys) !== []
            || ! is_bool($value['unknown'])) {
            throw new \InvalidArgumentException('Invalid provider usage codec.');
        }

        $intKeys = ['uncached_input', 'cached_input', 'output', 'thinking', 'cache_storage_token_hours'];
        foreach ($intKeys as $key) {
            if (! is_int($value[$key])) {
                throw new \InvalidArgumentException('Invalid provider usage counter.');
            }
        }

        $cacheWrite30m = 0;
        if (array_key_exists('cache_write_30m', $value)) {
            if (! is_int($value['cache_write_30m'])) {
                throw new \InvalidArgumentException('Invalid provider usage counter.');
            }
            $cacheWrite30m = $value['cache_write_30m'];
        }

        $cacheWrite12h = 0;
        if (array_key_exists('cache_write_12h', $value)) {
            if (! is_int($value['cache_write_12h'])) {
                throw new \InvalidArgumentException('Invalid provider usage counter.');
            }
            $cacheWrite12h = $value['cache_write_12h'];
        }

        return new self(
            uncachedInput: $value['uncached_input'],
            cachedInput: $value['cached_input'],
            output: $value['output'],
            thinking: $value['thinking'],
            cacheStorageTokenHours: $value['cache_storage_token_hours'],
            unknown: $value['unknown'],
            cacheWrite30m: $cacheWrite30m,
            cacheWrite12h: $cacheWrite12h,
        );
    }
}
