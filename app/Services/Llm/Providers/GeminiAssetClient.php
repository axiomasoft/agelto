<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Cache\CachePrefix;
use App\Dto\Llm\Cache\ContextCacheAsset;
use App\Dto\Llm\Cache\ContextCacheKey;
use App\Dto\Llm\Cache\FileAssetKey;
use App\Dto\Llm\Cache\ProviderCapabilities;
use App\Enums\Llm\OperationPurpose;
use App\Exceptions\Llm\OperationDenied;
use App\Models\Llm\LlmModel;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Schema\CanonicalJson;

/**
 * Pure REST codec for Gemini Files API (GA /upload/v1/files, /v1/files/{id})
 * and legacy Gemini 2.5/3 Explicit Context Cache (/v1beta/cachedContents).
 * NEVER emits cachedContents for Gemini 4 or when explicitCache === false.
 */
final readonly class GeminiAssetClient
{
    public function __construct(private string $origin = 'https://generativelanguage.googleapis.com') {}

    public function upload(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, FileAssetKey $key, string $bytes): ProviderWireRequest
    {
        $this->assertPlan($plan, $capabilities, OperationPurpose::FileUpload);
        $key->assertContext($plan->context);
        if (! $capabilities->files || $bytes === '' || strlen($bytes) > $capabilities->maximumFileBytes || hash('sha256', $bytes) !== $key->contentHash
            || ! in_array($plan->identity->inputHash, [$key->hash, $key->replacementInputHash()], true)) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }
        $boundary = 'agelto-'.hash('sha256', $bytes.$key->mime);
        if (str_contains($bytes, $boundary)) {
            throw new OperationDenied('multipart_boundary_conflict');
        }
        $body = '--'.$boundary."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
            .CanonicalJson::encode(['file' => ['displayName' => $key->contentHash]])
            ."\r\n--".$boundary."\r\nContent-Type: ".$key->mime."\r\n\r\n".$bytes."\r\n--".$boundary."--\r\n";

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/upload/'.$plan->context->apiVersion.'/files',
            allowedOrigin: $resolvedOrigin,
            body: $body,
            contentType: 'multipart/related; boundary='.$boundary,
            headers: ['X-Goog-Upload-Protocol' => 'multipart'],
            assetKey: $key,
            capabilities: $capabilities,
        );
    }

    /**
     * Gemini 4 models (and any model with explicitCache === false) ALWAYS return null without creating
     * a cachedContents wire intent, relying strictly on Files API + free Implicit Caching (-95%).
     */
    public function createCache(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, CachePrefix $prefix,
        int $tokens, ?int $expectedReuses, int $savedMicrosPerReuse, int $ttlSeconds): ?ProviderWireRequest
    {
        $this->assertPlan($plan, $capabilities, OperationPurpose::CacheCreate);
        if ($prefix->key->context != $plan->context || $tokens < 0 || $savedMicrosPerReuse < 0) {
            throw new OperationDenied('cache_identity_drift');
        }
        if (! $capabilities->explicitCache
            || GeminiGenerateContentClient::isGemini4($plan->context->model)
            || $tokens < $capabilities->minimumCacheTokens
            || $expectedReuses === null
            || $expectedReuses < 1) {
            return null;
        }
        $this->assertTtl($plan, $capabilities, $tokens, $ttlSeconds);
        if (bccomp(bcmul((string) $expectedReuses, (string) $savedMicrosPerReuse), bcmul($plan->pricing->upperBound, '1000000', 0)) <= 0) {
            return null;
        }
        foreach ($prefix->files as $file) {
            if (! $file->usable() || strtotime($file->expiresAt) < time() + $ttlSeconds) {
                throw new OperationDenied('file_asset_unavailable');
            }
        }

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/cachedContents',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode([
                'model' => 'models/'.$plan->context->model,
                'ttl' => $ttlSeconds.'s',
                'systemInstruction' => ['parts' => [['text' => $prefix->system->content]]],
                'contents' => [['role' => 'user', 'parts' => GeminiGenerateContentClient::fileParts($prefix)]],
            ]),
            assetKey: $prefix->key,
            capabilities: $capabilities,
        );
    }

    /** Explicit caller operation only. Forbidden on Gemini 4 and models without explicitCache. */
    public function refreshCache(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, ContextCacheAsset $cache,
        int $tokens, int $ttlSeconds): ProviderWireRequest
    {
        $this->assertPlan($plan, $capabilities, OperationPurpose::CacheRefresh);
        if (! $capabilities->explicitCache
            || GeminiGenerateContentClient::isGemini4($plan->context->model)
            || $cache->key->context != $plan->context
            || preg_match('~^cachedContents/[a-zA-Z0-9_-]+$~D', $cache->name) !== 1) {
            throw new OperationDenied('cache_identity_drift');
        }
        $this->assertTtl($plan, $capabilities, $tokens, $ttlSeconds);

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'PATCH',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/'.$cache->name.'?updateMask=ttl',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode(['ttl' => $ttlSeconds.'s']),
            assetKey: $cache->key,
            capabilities: $capabilities,
        );
    }

    public function lookup(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, FileAssetKey|ContextCacheKey $key, string $resource): ProviderWireRequest
    {
        $this->assertPlan($plan, $capabilities, OperationPurpose::Lookup);
        $isCachedContent = str_starts_with($resource, 'cachedContents/');
        if (preg_match('~^(files/[a-z0-9-]+|cachedContents/[a-zA-Z0-9_-]+)$~D', $resource) !== 1
            || str_starts_with($resource, 'files/') && ! $capabilities->files
            || $isCachedContent && (! $capabilities->explicitCache || GeminiGenerateContentClient::isGemini4($plan->context->model))) {
            throw new OperationDenied('asset_lookup_unsupported');
        }

        if ($key instanceof FileAssetKey) {
            $key->assertContext($plan->context);
        }
        if ($plan->identity->inputHash !== $key->hash || $key instanceof ContextCacheKey && $key->context != $plan->context) {
            throw new OperationDenied('asset_lookup_identity_drift');
        }

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'GET',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/'.$resource,
            allowedOrigin: $resolvedOrigin,
            body: '',
            assetKey: $key,
            capabilities: $capabilities,
        );
    }

    private function assertPlan(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, OperationPurpose $purpose): void
    {
        LlmModel::assertAllowedModelKey($plan->context->model);
        if (GeminiGenerateContentClient::isGemini4($plan->context->model) && $plan->context->apiVersion !== 'v1') {
            throw new OperationDenied('gemini4_requires_ga_v1');
        }
        $capabilities->assertContext($plan->context, 'generateContent');
        if ($plan->identity->purpose !== $purpose || $plan->generation !== null || strtotime($plan->pricing->validUntil) <= time()) {
            throw new OperationDenied('asset_operation_configuration_hold');
        }
    }

    private function assertTtl(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, int $tokens, int $ttl): void
    {
        $hours = bcdiv(bcadd(bcmul((string) $tokens, (string) $ttl), '3599'), '3600', 0);
        if ($tokens < 1 || $ttl < 1 || $ttl > $capabilities->maximumTtlSeconds
            || bccomp((string) $plan->pricing->storageTokenHoursMax, $hours) < 0) {
            throw new OperationDenied('cache_ttl_not_reserved');
        }
    }
}
