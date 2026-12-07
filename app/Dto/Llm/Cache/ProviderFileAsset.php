<?php

declare(strict_types=1);

namespace App\Dto\Llm\Cache;

final readonly class ProviderFileAsset
{
    public function __construct(
        public FileAssetKey $key,
        public string $uri,
        public string $state,
        public string $expiresAt,
        public ?int $fileSizeBytes = null,
    ) {
        $url = parse_url($uri);
        $validHttps = is_array($url)
            && ($url['scheme'] ?? null) === 'https'
            && isset($url['host'])
            && ! isset($url['user'], $url['pass'], $url['query'], $url['fragment']);
        $validOpenAi = preg_match('/^openai:\/\/files\/file-[a-zA-Z0-9_-]+$/D', $uri) === 1;

        if ((! $validHttps && ! $validOpenAi)
            || ! in_array($state, ['PROCESSING', 'ACTIVE', 'FAILED'], true)
            || strtotime($expiresAt) === false
            || ($fileSizeBytes !== null && $fileSizeBytes < 1)) {
            throw new \InvalidArgumentException('Invalid provider file metadata.');
        }
    }

    public function usable(): bool
    {
        return $this->state === 'ACTIVE' && strtotime($this->expiresAt) > time();
    }
}
