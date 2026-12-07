<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Cache\FileAssetKey;
use App\Dto\Llm\Cache\ProviderCapabilities;
use App\Dto\Llm\Cache\ProviderFileAsset;
use App\Enums\Llm\AuthHeaderScheme;
use App\Enums\Llm\OperationPurpose;
use App\Exceptions\Llm\OperationDenied;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;

/**
 * Pure wire codec for OpenAI Files API (/v1/files, purpose=user_data, up to 50 MiB PDF).
 * Produces sealed ProviderWireRequest objects; never performs HTTP directly.
 */
final readonly class OpenAiFileClient
{
    public const int MAX_FILE_BYTES = 52_428_800;

    public const string DEFAULT_PURPOSE = 'user_data';

    public function __construct(private string $origin = 'https://api.openai.com') {}

    public function uploadPdf(
        ProviderOperationPlan $plan,
        FileAssetKey $key,
        string $bytes,
        string $filename = 'document.pdf',
        ?ProviderCapabilities $capabilities = null,
    ): ProviderWireRequest {
        $this->assertPlan($plan, OperationPurpose::FileUpload, $capabilities);
        $key->assertContext($plan->context);

        $maxBytes = $capabilities !== null
            ? min(self::MAX_FILE_BYTES, $capabilities->maximumFileBytes)
            : self::MAX_FILE_BYTES;

        if ($capabilities !== null && ! $capabilities->files) {
            throw new OperationDenied('files_unsupported');
        }
        if ($key->mime !== 'application/pdf'
            || $bytes === ''
            || strlen($bytes) > $maxBytes
            || hash('sha256', $bytes) !== $key->contentHash
            || ! in_array($plan->identity->inputHash, [$key->hash, $key->replacementInputHash()], true)) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }

        $safeFilename = self::sanitizeFilename($filename);
        $boundary = 'agelto-'.hash('sha256', $bytes.$key->mime.$safeFilename);
        if (str_contains($bytes, $boundary)) {
            throw new OperationDenied('multipart_boundary_conflict');
        }

        $body = '--'.$boundary."\r\n"
            ."Content-Disposition: form-data; name=\"purpose\"\r\n\r\n"
            .self::DEFAULT_PURPOSE."\r\n"
            .'--'.$boundary."\r\n"
            ."Content-Disposition: form-data; name=\"file\"; filename=\"{$safeFilename}\"\r\n"
            ."Content-Type: application/pdf\r\n\r\n"
            .$bytes."\r\n"
            .'--'.$boundary."--\r\n";

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/files',
            allowedOrigin: $resolvedOrigin,
            body: $body,
            contentType: 'multipart/form-data; boundary='.$boundary,
            headers: [],
            assetKey: $key,
            capabilities: $capabilities,
            authScheme: AuthHeaderScheme::Bearer,
        );
    }

    public function lookupFile(
        ProviderOperationPlan $plan,
        FileAssetKey $key,
        string $fileId,
        ?ProviderCapabilities $capabilities = null,
    ): ProviderWireRequest {
        $this->assertPlan($plan, OperationPurpose::Lookup, $capabilities);
        $key->assertContext($plan->context);
        self::assertFileId($fileId);

        if ($plan->identity->inputHash !== $key->hash) {
            throw new OperationDenied('asset_lookup_identity_drift');
        }

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'GET',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/files/'.$fileId,
            allowedOrigin: $resolvedOrigin,
            body: '',
            assetKey: $key,
            capabilities: $capabilities,
            authScheme: AuthHeaderScheme::Bearer,
        );
    }

    public function deleteFile(
        ProviderOperationPlan $plan,
        FileAssetKey $key,
        ProviderFileAsset $asset,
        ?ProviderCapabilities $capabilities = null,
    ): ProviderWireRequest {
        $this->assertPlan($plan, OperationPurpose::Delete, $capabilities);
        $key->assertContext($plan->context);
        $asset->key->assertContext($plan->context);

        if ($plan->identity->inputHash !== $key->hash || $asset->key->hash !== $key->hash || $asset->key != $key) {
            throw new OperationDenied('asset_delete_identity_drift');
        }

        $fileId = self::extractFileId($asset->uri);

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'DELETE',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/files/'.$fileId,
            allowedOrigin: $resolvedOrigin,
            body: '',
            assetKey: $key,
            capabilities: $capabilities,
            authScheme: AuthHeaderScheme::Bearer,
        );
    }

    public static function extractFileId(string $providerUri): string
    {
        if (preg_match('/^openai:\/\/files\/(file-[a-zA-Z0-9_-]+)$/D', $providerUri, $matches) !== 1) {
            throw new OperationDenied('file_asset_unavailable');
        }

        return $matches[1];
    }

    public static function toProviderUri(string $fileId): string
    {
        self::assertFileId($fileId);

        return 'openai://files/'.$fileId;
    }

    private static function assertFileId(string $fileId): void
    {
        if (preg_match('/^file-[a-zA-Z0-9_-]+$/D', $fileId) !== 1 || strlen($fileId) > 128) {
            throw new OperationDenied('file_asset_unavailable');
        }
    }

    private static function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $clean = preg_replace('/[^a-zA-Z0-9._-]/', '_', $base) ?? '';
        $clean = trim($clean, '._');
        if ($clean === '') {
            return 'document.pdf';
        }
        if (! str_ends_with(strtolower($clean), '.pdf')) {
            $clean .= '.pdf';
        }

        return substr($clean, 0, 128);
    }

    private function assertPlan(ProviderOperationPlan $plan, OperationPurpose $purpose, ?ProviderCapabilities $capabilities): void
    {
        if ($capabilities !== null) {
            $capabilities->assertContext($plan->context, 'responses');
        }
        if ($plan->identity->purpose !== $purpose
            || $plan->generation !== null
            || preg_match('/^v[0-9]+(?:alpha|beta)?$/D', $plan->context->apiVersion) !== 1
            || strtotime($plan->pricing->validUntil) <= time()) {
            throw new OperationDenied('asset_operation_configuration_hold');
        }
    }
}
