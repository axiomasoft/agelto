<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Support\Database\TransactionGuard;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\ReceiptUnavailable;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Lossless-хранилище запечатанных wire-запросов и raw-артефактов DirectBatch на диске квитанций.
 */
final readonly class DirectBatchWireStorage
{
    private const int ENVELOPE_VERSION = 1;

    private const array ALLOWED_HEADERS = [
        'OpenAI-Organization',
        'OpenAI-Project',
        'anthropic-version',
        'HTTP-Referer',
        'X-Title',
    ];

    public function __construct(
        private ?ReceiptsOptions $receiptsOptions = null,
        private ?FilesystemFactory $filesystem = null,
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    public function diskName(): string
    {
        return ReceiptStore::resolveDisk($this->receiptsOptions);
    }

    /**
     * @return array{disk: string, key: string, sha256: string, bytes: int, meta_json: string}
     */
    public function put(ProviderWireRequest $wire, string $batchOrCallUuid): array
    {
        TransactionGuard::forbidActive('DirectBatch wire I/O');
        self::assertIdentifier($batchOrCallUuid, 'batchOrCallUuid');

        $operation = $wire->operation;
        $generation = $operation->generation;
        $taskPurpose = $generation?->purpose;
        $taskPurposeValue = $taskPurpose instanceof LlmPurpose
            ? $taskPurpose->value
            : (is_string($taskPurpose) ? $taskPurpose : null);

        $isUtf8 = mb_check_encoding($wire->body, 'UTF-8');
        $bodyEncoding = $isUtf8 ? 'utf8' : 'base64';
        $encodedBody = $isUtf8 ? $wire->body : base64_encode($wire->body);
        $allowedHeaders = self::filterAllowedHeaders($wire->headers);

        $envelope = [
            'version' => self::ENVELOPE_VERSION,
            'fingerprint' => $wire->fingerprint,
            'body_sha256' => $wire->bodyHash,
            'body_encoding' => $bodyEncoding,
            'body' => $encodedBody,
            'method' => $wire->method,
            'endpoint' => $wire->endpoint,
            'allowed_origin' => $wire->allowedOrigin,
            'content_type' => $wire->contentType,
            'headers' => $allowedHeaders,
            'auth_scheme' => $wire->authScheme->value,
            'idempotency_header' => $wire->idempotencyHeader,
            'asset_key' => self::serializeAssetKey($wire->assetKey),
            'capabilities' => self::serializeCapabilities($wire->capabilities),
            'operation' => [
                'identity' => [
                    'recipe_hash' => $operation->identity->recipeHash,
                    'input_hash' => $operation->identity->inputHash,
                    'purpose' => $operation->identity->purpose->value,
                    'semantic_reask_ordinal' => $operation->identity->semanticReaskOrdinal,
                    'replay_intent_id' => $operation->identity->replayIntentId,
                    'task_purpose' => $operation->identity->taskPurpose,
                    'target_identity' => $operation->identity->targetIdentity,
                ],
                'context_json' => $operation->context->json,
                'pricing_snapshot_json' => $operation->pricing->json,
                'consumer_correlation_id' => $operation->consumerCorrelationId,
                'spend_scope_key' => $operation->spendScopeKey,
                'max_physical_attempts' => $operation->maxPhysicalAttempts,
                'task_purpose' => $taskPurposeValue,
                'generation' => self::serializeGeneration($generation),
            ],
        ];

        $payload = CanonicalJson::encode($envelope);
        $sha256 = hash('sha256', $payload);
        $diskName = $this->diskName();
        $key = 'direct-batch-wires/v1/'.$batchOrCallUuid.'.json';

        $this->writeImmutable($diskName, $key, $payload, $sha256, 'DirectBatch wire conflict.');

        $metaJson = CanonicalJson::encode([
            'version' => self::ENVELOPE_VERSION,
            'method' => $wire->method,
            'endpoint' => $wire->endpoint,
            'allowed_origin' => $wire->allowedOrigin,
            'content_type' => $wire->contentType,
            'headers' => $allowedHeaders,
            'auth_scheme' => $wire->authScheme->value,
            'task_purpose' => $taskPurposeValue,
            'body_sha256' => $wire->bodyHash,
            'body_bytes' => strlen($wire->body),
        ]);

        return [
            'disk' => $diskName,
            'key' => $key,
            'sha256' => $sha256,
            'bytes' => strlen($wire->body),
            'meta_json' => $metaJson,
        ];
    }

    public function restore(DirectBatchItemRecord $item): ProviderWireRequest
    {
        TransactionGuard::forbidActive('DirectBatch wire I/O');

        $raw = $this->readVerified($item->wireDisk, $item->wireKey, $item->wireSha256, 'DirectBatch wire');

        try {
            $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new ReceiptUnavailable('DirectBatch wire JSON corrupt.', previous: $failure);
        }

        if (! is_array($data) || ($data['version'] ?? null) !== self::ENVELOPE_VERSION) {
            throw new ReceiptUnavailable('DirectBatch wire envelope invalid.');
        }

        try {
            $bodyEncoding = self::requireString($data, 'body_encoding');
            $rawBodyField = self::requireString($data, 'body');
            $body = match ($bodyEncoding) {
                'utf8' => $rawBodyField,
                'base64' => base64_decode($rawBodyField, true),
                default => throw new ReceiptUnavailable('Unsupported DirectBatch wire body encoding.'),
            };
            if (! is_string($body) || hash('sha256', $body) !== self::requireString($data, 'body_sha256')) {
                throw new ReceiptUnavailable('DirectBatch wire body hash mismatch.');
            }

            $op = self::requireArray($data, 'operation');
            $id = self::requireArray($op, 'identity');
            $identity = new RequestIdentity(
                recipeHash: self::requireString($id, 'recipe_hash'),
                inputHash: self::requireString($id, 'input_hash'),
                purpose: OperationPurpose::from(self::requireString($id, 'purpose')),
                semanticReaskOrdinal: self::requireInt($id, 'semantic_reask_ordinal'),
                replayIntentId: self::requireString($id, 'replay_intent_id'),
                taskPurpose: self::nullableString($id, 'task_purpose'),
                targetIdentity: self::nullableString($id, 'target_identity'),
            );

            $context = PinnedLlmContext::restore(self::requireString($op, 'context_json'));
            $pricing = PricingSnapshot::restore(self::requireString($op, 'pricing_snapshot_json'));
            $capabilities = self::restoreCapabilities($data['capabilities'] ?? null);
            $assetKey = self::restoreAssetKey($data['asset_key'] ?? null);
            $taskPurpose = self::nullableString($op, 'task_purpose');
            $generation = self::restoreGeneration($op['generation'] ?? null, $capabilities, $taskPurpose);

            $plan = new ProviderOperationPlan(
                identity: $identity,
                context: $context,
                pricing: $pricing,
                consumerCorrelationId: self::requireString($op, 'consumer_correlation_id'),
                maxPhysicalAttempts: self::requireInt($op, 'max_physical_attempts'),
                generation: $generation,
                spendScopeKey: self::nullableString($op, 'spend_scope_key'),
            );

            $wire = new ProviderWireRequest(
                operation: $plan,
                method: self::requireString($data, 'method'),
                endpoint: self::requireString($data, 'endpoint'),
                allowedOrigin: self::requireString($data, 'allowed_origin'),
                body: $body,
                contentType: self::requireString($data, 'content_type'),
                headers: self::filterAllowedHeaders(self::requireStringMap(self::requireArray($data, 'headers'))),
                assetKey: $assetKey,
                capabilities: $capabilities,
                authScheme: AuthHeaderScheme::from(self::requireString($data, 'auth_scheme')),
                wireOptions: $this->wireOptions,
                idempotencyHeader: self::nullableString($data, 'idempotency_header'),
            );
        } catch (ReceiptUnavailable $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new ReceiptUnavailable('DirectBatch wire reconstruction failed.', previous: $failure);
        }

        if ($wire->fingerprint !== $item->wireFingerprint) {
            throw new ReceiptUnavailable('DirectBatch wire fingerprint mismatch.');
        }

        return $wire;
    }

    /**
     * @return array{disk: string, key: string, sha256: string, bytes: int}
     */
    public function putArtifact(string $batchId, string $kind, string $content, ?string $diskName = null): array
    {
        TransactionGuard::forbidActive('DirectBatch artifact I/O');
        self::assertIdentifier($batchId, 'batchId');
        self::assertArtifactKind($kind);

        $resolvedDisk = $diskName ?? $this->diskName();
        $sha256 = hash('sha256', $content);
        $key = sprintf('direct-batch-artifacts/v1/%s/%s-%s.json', $batchId, $kind, substr($sha256, 0, 16));

        $this->writeImmutable($resolvedDisk, $key, $content, $sha256, 'DirectBatch artifact conflict.');

        return [
            'disk' => $resolvedDisk,
            'key' => $key,
            'sha256' => $sha256,
            'bytes' => strlen($content),
        ];
    }

    public function getArtifact(string $disk, string $key, string $expectedSha256): string
    {
        TransactionGuard::forbidActive('DirectBatch artifact I/O');

        return $this->readVerified($disk, $key, $expectedSha256, 'DirectBatch artifact');
    }

    private function disk(string $name): Filesystem
    {
        if ($this->filesystem !== null) {
            return $this->filesystem->disk($name);
        }

        return Storage::disk($name);
    }

    private function writeImmutable(string $diskName, string $key, string $content, string $sha256, string $conflictMessage): void
    {
        try {
            $disk = $this->disk($diskName);
            if ($disk->exists($key)) {
                $existing = $disk->get($key);
                if (is_string($existing) && hash('sha256', $existing) === $sha256) {
                    return;
                }

                throw new ReceiptUnavailable($conflictMessage);
            }

            if (! $disk->put($key, $content)) {
                throw new ReceiptUnavailable('DirectBatch storage write failed.');
            }
        } catch (ReceiptUnavailable $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new ReceiptUnavailable('DirectBatch storage unavailable.', previous: $failure);
        }
    }

    private function readVerified(string $diskName, string $key, string $expectedSha256, string $label): string
    {
        try {
            $disk = $this->disk($diskName);
            if (! $disk->exists($key)) {
                throw new ReceiptUnavailable("{$label} object missing.");
            }
            $bytes = $disk->get($key);
            if (! is_string($bytes)) {
                throw new ReceiptUnavailable("{$label} read unavailable.");
            }
        } catch (ReceiptUnavailable $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new ReceiptUnavailable("{$label} storage unavailable.", previous: $failure);
        }

        if (hash('sha256', $bytes) !== $expectedSha256) {
            throw new ReceiptUnavailable("{$label} SHA-256 mismatch.");
        }

        return $bytes;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function filterAllowedHeaders(array $headers): array
    {
        $filtered = [];
        foreach ($headers as $name => $value) {
            if (in_array($name, self::ALLOWED_HEADERS, true)) {
                $filtered[$name] = $value;
            }
        }

        return $filtered;
    }

    /** @return array<string, string>|null */
    private static function serializeAssetKey(FileAssetKey|ContextCacheKey|null $assetKey): ?array
    {
        if ($assetKey instanceof FileAssetKey) {
            return [
                'kind' => 'file',
                'context_json' => $assetKey->context->json,
                'content_hash' => $assetKey->contentHash,
                'mime' => $assetKey->mime,
            ];
        }

        if ($assetKey instanceof ContextCacheKey) {
            return [
                'kind' => 'cache',
                'context_json' => $assetKey->context->json,
                'system_hash' => $assetKey->systemHash,
                'schema_tool_policy_hash' => $assetKey->schemaToolPolicyHash,
                'representation_hash' => $assetKey->representationHash,
                'content_ordering_hash' => $assetKey->contentOrderingHash,
            ];
        }

        return null;
    }

    private static function restoreAssetKey(mixed $raw): FileAssetKey|ContextCacheKey|null
    {
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw)) {
            throw new ReceiptUnavailable('Invalid DirectBatch asset_key.');
        }

        $kind = self::requireString($raw, 'kind');
        $context = PinnedLlmContext::restore(self::requireString($raw, 'context_json'));

        return match ($kind) {
            'file' => new FileAssetKey(
                context: $context,
                contentHash: self::requireString($raw, 'content_hash'),
                mime: self::requireString($raw, 'mime'),
            ),
            'cache' => new ContextCacheKey(
                context: $context,
                systemHash: self::requireString($raw, 'system_hash'),
                schemaToolPolicyHash: self::requireString($raw, 'schema_tool_policy_hash'),
                representationHash: self::requireString($raw, 'representation_hash'),
                contentOrderingHash: self::requireString($raw, 'content_ordering_hash'),
            ),
            default => throw new ReceiptUnavailable('Unknown DirectBatch asset_key kind.'),
        };
    }

    /** @return array<string, mixed>|null */
    private static function serializeCapabilities(?ProviderCapabilities $capabilities): ?array
    {
        if ($capabilities === null) {
            return null;
        }

        return [
            'context_json' => $capabilities->context->json,
            'api_surface' => $capabilities->apiSurface,
            'version' => $capabilities->version,
            'valid_until' => $capabilities->validUntil,
            'files' => $capabilities->files,
            'explicit_cache' => $capabilities->explicitCache,
            'implicit_cache' => $capabilities->implicitCache,
            'minimum_cache_tokens' => $capabilities->minimumCacheTokens,
            'maximum_file_bytes' => $capabilities->maximumFileBytes,
            'maximum_ttl_seconds' => $capabilities->maximumTtlSeconds,
            'evidence' => $capabilities->evidence,
            'prompt_cache_ttls' => $capabilities->promptCacheTtls,
            'prompt_cache_breakpoints' => $capabilities->promptCacheBreakpoints,
        ];
    }

    private static function restoreCapabilities(mixed $raw): ?ProviderCapabilities
    {
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw)) {
            throw new ReceiptUnavailable('Invalid DirectBatch capabilities.');
        }

        return new ProviderCapabilities(
            context: PinnedLlmContext::restore(self::requireString($raw, 'context_json')),
            apiSurface: self::requireString($raw, 'api_surface'),
            version: self::requireString($raw, 'version'),
            validUntil: self::requireString($raw, 'valid_until'),
            files: self::requireBool($raw, 'files'),
            explicitCache: self::requireBool($raw, 'explicit_cache'),
            implicitCache: self::requireBool($raw, 'implicit_cache'),
            minimumCacheTokens: self::requireInt($raw, 'minimum_cache_tokens'),
            maximumFileBytes: self::requireInt($raw, 'maximum_file_bytes'),
            maximumTtlSeconds: self::requireInt($raw, 'maximum_ttl_seconds'),
            evidence: self::requireString($raw, 'evidence'),
            promptCacheTtls: self::requireStringList(self::requireArray($raw, 'prompt_cache_ttls')),
            promptCacheBreakpoints: self::requireBool($raw, 'prompt_cache_breakpoints'),
        );
    }

    /** @return array<string, mixed>|null */
    private static function serializeGeneration(?ProviderGenerationInput $generation): ?array
    {
        if ($generation === null) {
            return null;
        }

        $purpose = $generation->purpose instanceof LlmPurpose
            ? $generation->purpose->value
            : $generation->purpose;

        return [
            'purpose' => $purpose,
            'system' => [
                'content' => $generation->system->content,
                'version' => $generation->system->version,
            ],
            'user' => $generation->user,
            'schema' => [
                'definition' => $generation->schema->definition,
                'local_only_constraints' => $generation->schema->localOnlyConstraints,
                'canonical_hash' => $generation->schema->canonicalHash,
            ],
            'files' => array_map(
                static fn (ProviderFileAsset $file): array => [
                    'context_json' => $file->key->context->json,
                    'content_hash' => $file->key->contentHash,
                    'mime' => $file->key->mime,
                    'uri' => $file->uri,
                    'state' => $file->state,
                    'expires_at' => $file->expiresAt,
                    'file_size_bytes' => $file->fileSizeBytes,
                ],
                $generation->files,
            ),
            'inline_files' => array_map(
                static fn (InlineFileAttachment $attachment): array => [
                    'filename' => $attachment->filename,
                    'mime_type' => $attachment->mimeType,
                    'base64_data' => $attachment->base64Data,
                    'detail' => $attachment->detail,
                ],
                $generation->inlineFiles,
            ),
        ];
    }

    private static function restoreGeneration(
        mixed $raw,
        ?ProviderCapabilities $capabilities,
        ?string $taskPurpose,
    ): ?ProviderGenerationInput {
        if ($raw === null) {
            if ($taskPurpose === null) {
                return null;
            }

            $resolvedPurpose = TaskPurpose::tryFrom($taskPurpose) ?? $taskPurpose;

            return new ProviderGenerationInput(
                system: new PromptSnapshot('restored', 1),
                user: 'restored',
                schema: new ProviderSchema([], [], hash('sha256', '[]')),
                capabilities: $capabilities,
                purpose: $resolvedPurpose,
            );
        }

        if (! is_array($raw)) {
            throw new ReceiptUnavailable('Invalid DirectBatch generation payload.');
        }

        $purposeRaw = self::requireString($raw, 'purpose');
        $purpose = TaskPurpose::tryFrom($purposeRaw) ?? $purposeRaw;

        $systemData = self::requireArray($raw, 'system');
        $system = new PromptSnapshot(
            content: self::requireString($systemData, 'content'),
            version: self::requireInt($systemData, 'version'),
        );

        $schemaData = self::requireArray($raw, 'schema');
        /** @var array<string, mixed> $definition */
        $definition = self::requireArray($schemaData, 'definition');
        $schema = new ProviderSchema(
            definition: $definition,
            localOnlyConstraints: self::requireStringList(self::requireArray($schemaData, 'local_only_constraints')),
            canonicalHash: self::requireString($schemaData, 'canonical_hash'),
        );

        $files = [];
        foreach (self::requireArray($raw, 'files') as $fileItem) {
            if (! is_array($fileItem)) {
                throw new ReceiptUnavailable('Invalid DirectBatch file asset.');
            }
            $fileContext = PinnedLlmContext::restore(self::requireString($fileItem, 'context_json'));
            $files[] = new ProviderFileAsset(
                key: new FileAssetKey(
                    context: $fileContext,
                    contentHash: self::requireString($fileItem, 'content_hash'),
                    mime: self::requireString($fileItem, 'mime'),
                ),
                uri: self::requireString($fileItem, 'uri'),
                state: self::requireString($fileItem, 'state'),
                expiresAt: self::requireString($fileItem, 'expires_at'),
                fileSizeBytes: self::nullableInt($fileItem, 'file_size_bytes'),
            );
        }

        $inlineFiles = [];
        foreach (self::requireArray($raw, 'inline_files') as $inlineItem) {
            if (! is_array($inlineItem)) {
                throw new ReceiptUnavailable('Invalid DirectBatch inline file.');
            }
            $inlineFiles[] = new InlineFileAttachment(
                filename: self::requireString($inlineItem, 'filename'),
                mimeType: self::requireString($inlineItem, 'mime_type'),
                base64Data: self::requireString($inlineItem, 'base64_data'),
                detail: self::requireString($inlineItem, 'detail'),
            );
        }

        return new ProviderGenerationInput(
            system: $system,
            user: self::requireString($raw, 'user'),
            schema: $schema,
            files: $files,
            capabilities: $capabilities,
            purpose: $purpose,
            inlineFiles: $inlineFiles,
        );
    }

    private static function assertIdentifier(string $value, string $field): void
    {
        if (preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $value) !== 1) {
            throw new InvalidArgumentException("Invalid DirectBatch identifier: {$field}.");
        }
    }

    private static function assertArtifactKind(string $kind): void
    {
        if (preg_match('/^[a-z0-9_-]{1,64}$/D', $kind) !== 1) {
            throw new InvalidArgumentException('Invalid DirectBatch artifact kind.');
        }
    }

    /** @param array<array-key, mixed> $data */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            throw new ReceiptUnavailable("Missing or invalid DirectBatch wire string: {$key}.");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    private static function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new ReceiptUnavailable("Invalid DirectBatch wire nullable string: {$key}.");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    private static function requireInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (! is_int($value)) {
            throw new ReceiptUnavailable("Missing or invalid DirectBatch wire integer: {$key}.");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    private static function nullableInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_int($value)) {
            throw new ReceiptUnavailable("Invalid DirectBatch wire nullable integer: {$key}.");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    private static function requireBool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        if (! is_bool($value)) {
            throw new ReceiptUnavailable("Missing or invalid DirectBatch wire boolean: {$key}.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function requireArray(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (! is_array($value)) {
            throw new ReceiptUnavailable("Missing or invalid DirectBatch wire array: {$key}.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    private static function requireStringMap(array $data): array
    {
        $map = [];
        foreach ($data as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                throw new ReceiptUnavailable('Invalid DirectBatch wire string map.');
            }
            $map[$key] = $value;
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private static function requireStringList(array $data): array
    {
        $list = [];
        foreach ($data as $item) {
            if (! is_string($item)) {
                throw new ReceiptUnavailable('Invalid DirectBatch wire string list.');
            }
            $list[] = $item;
        }

        return $list;
    }
}
