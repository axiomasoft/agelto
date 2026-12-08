<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Requests\GenerationResponse;
use App\Dto\Llm\Requests\InlineFileAttachment;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Enums\Llm\AuthHeaderScheme;
use App\Enums\Llm\OperationPurpose;
use App\Exceptions\Llm\OperationDenied;
use App\Models\Llm\LlmModel;
use App\Services\Llm\Contracts\ProviderWireCodec;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Schema\OpenAiStrictSchemaCompiler;

/**
 * Pure wire codec for OpenAI Responses API (POST /v1/responses).
 * Enforces 2026 GPT-6 contracts: developer role in input[0], store=false,
 * strict structured outputs, explicit prompt caching (no breakpoint on N=1,
 * breakpoint on developer content when N>=2), PDF input_file detail=high,
 * and omission of temperature/top_p whenever reasoning.effort != 'none'.
 */
final readonly class OpenAiResponsesClient implements ProviderWireCodec
{
    private const array ALLOWED_OPTIONS = [
        'max_output_tokens',
        'temperature',
        'top_p',
        'expected_prefix_reuses',
        'prompt_cache_ttl',
        'prompt_cache_breakpoints',
        'prompt_cache_ttls',
        'prompt_cache_key',
        'service_tier',
        'background',
        'include_encrypted_reasoning',
        'file_detail',
    ];

    private const array ALLOWED_EFFORTS = [
        'none',
        'low',
        'medium',
        'high',
        'xhigh',
        'max',
    ];

    private const array ALLOWED_CACHE_TTLS = ['none', '30m', '12h'];

    private const array ALLOWED_SERVICE_TIERS = ['auto', 'default', 'flex', 'priority', 'scale'];

    public function __construct(
        private string $defaultOrigin = 'https://api.openai.com',
        private ?OpenAiStrictSchemaCompiler $schemaCompiler = null,
    ) {}

    /**
     * Resolves the effective prompt-cache TTL once before cost reservation and wire sealing.
     * Enforces N=1 -> 'none' (explicit mode without breakpoints) and N>=2 -> '30m' or '12h' (rejecting 'none').
     * When $snapshotPlannedCacheTtl is provided, rejects contradictory TTL settings.
     */
    public static function resolvePlannedCacheTtl(
        int $expectedPrefixReuses = 1,
        ?string $requestedCacheTtl = null,
        ?string $snapshotPlannedCacheTtl = null,
    ): string {
        if ($expectedPrefixReuses < 1) {
            throw new \InvalidArgumentException('Invalid expected_prefix_reuses option.');
        }
        if ($requestedCacheTtl !== null && ! in_array($requestedCacheTtl, self::ALLOWED_CACHE_TTLS, true)) {
            throw new \InvalidArgumentException('Invalid prompt_cache_ttl option.');
        }
        if ($snapshotPlannedCacheTtl !== null && ! in_array($snapshotPlannedCacheTtl, self::ALLOWED_CACHE_TTLS, true)) {
            throw new \InvalidArgumentException('Invalid snapshot plannedCacheTtl.');
        }
        if ($expectedPrefixReuses >= 2 && $requestedCacheTtl === 'none') {
            throw new \InvalidArgumentException("Contradictory prompt cache options: expected_prefix_reuses >= 2 requires prompt_cache_ttl '30m' or '12h', got 'none'.");
        }

        $resolved = $expectedPrefixReuses < 2 ? 'none' : ($requestedCacheTtl ?? '30m');

        if ($snapshotPlannedCacheTtl !== null && $resolved !== $snapshotPlannedCacheTtl) {
            throw new \InvalidArgumentException(sprintf(
                "OpenAI Responses plannedCacheTtl mismatch: wire resolved '%s' while PricingSnapshot reserved '%s'.",
                $resolved,
                $snapshotPlannedCacheTtl,
            ));
        }

        return $resolved;
    }

    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        $resolvedOrigin = rtrim($origin !== '' ? $origin : $this->defaultOrigin, '/');
        $context = $plan->context;
        $input = $plan->generation;

        if ($plan->identity->purpose !== OperationPurpose::Generate || $input === null) {
            throw new \InvalidArgumentException('Unsupported pinned OpenAI Responses operation/options.');
        }

        $payload = $this->buildGenerationPayload($plan);

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/'.$context->apiVersion.'/responses',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode($payload),
            capabilities: $input->capabilities,
            authScheme: AuthHeaderScheme::Bearer,
        );
    }

    /**
     * Compiles a preflight token-count request (POST /v1/responses/input_tokens) sharing the exact
     * serialized input, instructions, tools, text schema, and reasoning fields as generation.
     */
    public function compileInputTokenCount(ProviderOperationPlan $plan, string $origin = ''): ProviderWireRequest
    {
        $resolvedOrigin = rtrim($origin !== '' ? $origin : $this->defaultOrigin, '/');
        $context = $plan->context;
        $input = $plan->generation;

        if ($plan->identity->purpose !== OperationPurpose::InputTokenCount || $input === null) {
            throw new \InvalidArgumentException('Unsupported pinned OpenAI Responses input_tokens operation.');
        }

        $generationPayload = $this->buildGenerationPayload($plan);
        $payload = [
            'model' => $generationPayload['model'],
            'input' => $generationPayload['input'],
        ];
        foreach (['instructions', 'tools', 'text', 'reasoning'] as $sharedKey) {
            if (array_key_exists($sharedKey, $generationPayload)) {
                $payload[$sharedKey] = $generationPayload[$sharedKey];
            }
        }

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/'.$context->apiVersion.'/responses/input_tokens',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode($payload),
            capabilities: $input->capabilities,
            authScheme: AuthHeaderScheme::Bearer,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGenerationPayload(ProviderOperationPlan $plan): array
    {
        $context = $plan->context;
        $input = $plan->generation;

        if ($input === null
            || preg_match('/^v[0-9]+(?:alpha|beta)?$/D', $context->apiVersion) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:-]*$/D', $context->model) !== 1
            || array_diff(array_keys($context->options), self::ALLOWED_OPTIONS) !== []
            || array_diff(array_keys($context->thinking), ['effort', 'level']) !== []) {
            throw new \InvalidArgumentException('Unsupported pinned OpenAI Responses operation/options.');
        }

        LlmModel::assertAllowedModelKey($context->model);

        $max = $context->options['max_output_tokens'] ?? null;
        if (! is_int($max) || $max < 1) {
            throw new \InvalidArgumentException('Invalid pinned OpenAI max_output_tokens.');
        }

        $temperature = $context->options['temperature'] ?? null;
        if ($temperature !== null && ((! is_string($temperature) && ! is_int($temperature))
            || ! is_numeric((string) $temperature)
            || bccomp((string) $temperature, '0', 6) < 0
            || bccomp((string) $temperature, '2', 6) > 0)) {
            throw new \InvalidArgumentException('Invalid pinned OpenAI temperature.');
        }

        $topP = $context->options['top_p'] ?? null;
        if ($topP !== null && ((! is_string($topP) && ! is_int($topP))
            || ! is_numeric((string) $topP)
            || bccomp((string) $topP, '0', 6) < 0
            || bccomp((string) $topP, '1', 6) > 0)) {
            throw new \InvalidArgumentException('Invalid pinned OpenAI top_p.');
        }

        $effort = $context->thinking['effort'] ?? $context->thinking['level'] ?? null;
        if ($effort !== null) {
            if (! is_string($effort) || ! self::isAllowedEffort($context->model, $effort)) {
                throw new \InvalidArgumentException("Invalid or unsupported OpenAI reasoning effort '{$effort}' for model '{$context->model}'.");
            }
        }

        $expectedPrefixReuses = $context->options['expected_prefix_reuses'] ?? 1;
        if (! is_int($expectedPrefixReuses) || $expectedPrefixReuses < 1) {
            throw new \InvalidArgumentException('Invalid expected_prefix_reuses option.');
        }

        $requestedCacheTtl = $context->options['prompt_cache_ttl'] ?? null;
        if ($requestedCacheTtl !== null && (! is_string($requestedCacheTtl) || ! in_array($requestedCacheTtl, self::ALLOWED_CACHE_TTLS, true))) {
            throw new \InvalidArgumentException('Invalid prompt_cache_ttl option.');
        }

        $plannedCacheTtl = self::resolvePlannedCacheTtl($expectedPrefixReuses, $requestedCacheTtl, $plan->pricing->plannedCacheTtl);

        $fileDetail = $context->options['file_detail'] ?? 'high';
        if ($fileDetail !== 'high') {
            throw new \InvalidArgumentException("Unsupported OpenAI input_file detail '{$fileDetail}': detail='low' is prohibited.");
        }

        $promptCacheKey = $context->options['prompt_cache_key'] ?? null;
        if ($promptCacheKey !== null && (! is_string($promptCacheKey) || $promptCacheKey === '' || strlen($promptCacheKey) > 128)) {
            throw new \InvalidArgumentException('Invalid prompt_cache_key option.');
        }

        $serviceTier = $context->options['service_tier'] ?? null;
        if ($serviceTier !== null && (! is_string($serviceTier) || ! in_array($serviceTier, self::ALLOWED_SERVICE_TIERS, true))) {
            throw new \InvalidArgumentException('Invalid service_tier option.');
        }

        $background = $context->options['background'] ?? null;
        if ($background !== null && ! is_bool($background)) {
            throw new \InvalidArgumentException('Invalid background option.');
        }
        if ($background === true) {
            throw new \InvalidArgumentException('OpenAI Responses background=true is not supported until async Responses polling exists.');
        }

        $includeEncryptedReasoning = $context->options['include_encrypted_reasoning'] ?? false;
        if (! is_bool($includeEncryptedReasoning)) {
            throw new \InvalidArgumentException('Invalid include_encrypted_reasoning option.');
        }

        $supportsBreakpoints = null;
        $supportedTtls = null;
        if ($input->capabilities !== null) {
            $supportsBreakpoints = $input->capabilities->promptCacheBreakpoints;
            $supportedTtls = $input->capabilities->promptCacheTtls;
        } else {
            $rawSupportsBreakpoints = $context->options['prompt_cache_breakpoints'] ?? null;
            if ($rawSupportsBreakpoints !== null) {
                if (! is_bool($rawSupportsBreakpoints)) {
                    throw new \InvalidArgumentException('Invalid prompt_cache_breakpoints option.');
                }
                $supportsBreakpoints = $rawSupportsBreakpoints;
            }
            $rawSupportedTtls = $context->options['prompt_cache_ttls'] ?? null;
            if ($rawSupportedTtls !== null) {
                if (! is_string($rawSupportedTtls)) {
                    throw new \InvalidArgumentException('Invalid prompt_cache_ttls option.');
                }
                $supportedTtls = array_values(array_filter(
                    explode(',', $rawSupportedTtls),
                    static fn (string $v): bool => $v !== '',
                ));
                foreach ($supportedTtls as $ttlEntry) {
                    if (! in_array($ttlEntry, ['30m', '12h'], true)) {
                        throw new \InvalidArgumentException('Invalid prompt_cache_ttls option.');
                    }
                }
            }
        }

        $developerPart = [
            'type' => 'input_text',
            'text' => $input->system->content,
        ];
        if ($expectedPrefixReuses >= 2) {
            if ($plannedCacheTtl === 'none') {
                throw new \InvalidArgumentException('OpenAI Responses requires a prompt_cache_breakpoint when expected_prefix_reuses >= 2.');
            }
            if ($supportsBreakpoints !== true) {
                throw new \InvalidArgumentException('Model capabilities do not support prompt_cache_breakpoint.');
            }
            if ($supportedTtls === null || $supportedTtls === [] || ! in_array($plannedCacheTtl, $supportedTtls, true)) {
                throw new \InvalidArgumentException("Prompt cache TTL '{$plannedCacheTtl}' is not supported by model capabilities.");
            }
            $developerPart['prompt_cache_breakpoint'] = ['ttl' => $plannedCacheTtl];
            $promptCacheOptions = ['mode' => 'explicit', 'ttl' => $plannedCacheTtl];
        } else {
            // N=1: explicit mode WITHOUT breakpoints avoids GPT-6 +25% implicit cache write tax.
            $promptCacheOptions = ['mode' => 'explicit'];
        }

        $userContent = [];
        $totalAttachmentBytes = 0;
        if ($input->files !== []) {
            if ($input->capabilities !== null) {
                $input->capabilities->assertContext($context, 'responses');
                if (! $input->capabilities->files) {
                    throw new OperationDenied('files_unsupported');
                }
            }
            foreach ($input->files as $file) {
                $file->key->assertContext($context);
                if (! $file->usable()) {
                    throw new OperationDenied('file_asset_unavailable');
                }
                if ($file->fileSizeBytes === null) {
                    throw new \InvalidArgumentException('Uploaded OpenAI Responses PDF attachment requires known fileSizeBytes.');
                }
                $totalAttachmentBytes += $file->fileSizeBytes;
                if ($totalAttachmentBytes > InlineFileAttachment::MAX_DECODED_BYTES) {
                    throw new \InvalidArgumentException('Total PDF attachment size exceeds 50 MiB OpenAI Responses limit.');
                }
                $fileId = OpenAiFileClient::extractFileId($file->uri);
                $userContent[] = [
                    'type' => 'input_file',
                    'file_id' => $fileId,
                    'detail' => $fileDetail,
                ];
            }
        }

        foreach ($input->inlineFiles as $inlineFile) {
            $totalAttachmentBytes += $inlineFile->decodedBytes;
            if ($totalAttachmentBytes > InlineFileAttachment::MAX_DECODED_BYTES) {
                throw new \InvalidArgumentException('Total PDF attachment size exceeds 50 MiB OpenAI Responses limit.');
            }
            $userContent[] = [
                'type' => 'input_file',
                'filename' => $inlineFile->filename,
                'file_data' => $inlineFile->dataUri(),
                'detail' => $inlineFile->detail,
            ];
        }

        $userContent[] = [
            'type' => 'input_text',
            'text' => $input->user,
        ];

        $taskName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $input->purpose->value) ?: 'structured_output';
        $taskName = substr($taskName, 0, 64);

        $compiler = $this->schemaCompiler ?? new OpenAiStrictSchemaCompiler;
        $payload = [
            'model' => $context->model,
            'store' => false,
            'input' => [
                [
                    'role' => 'developer',
                    'content' => [$developerPart],
                ],
                [
                    'role' => 'user',
                    'content' => $userContent,
                ],
            ],
            'prompt_cache_options' => $promptCacheOptions,
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => $taskName,
                    'strict' => true,
                    'schema' => $compiler->strictify($input->schema->definition),
                ],
            ],
            'max_output_tokens' => $max,
        ];

        if ($effort !== null) {
            $payload['reasoning'] = ['effort' => $effort];
        }

        // Strict GPT-6 invariant: omit temperature and top_p whenever reasoning.effort !== 'none'.
        $allowSampling = $effort === 'none' && self::supportsEffortNone($context->model);
        if ($allowSampling) {
            if ($temperature !== null) {
                $payload['temperature'] = self::normalizeSamplingValue($temperature);
            }
            if ($topP !== null) {
                $payload['top_p'] = self::normalizeSamplingValue($topP);
            }
        }

        if ($promptCacheKey !== null) {
            $payload['prompt_cache_key'] = $promptCacheKey;
        }
        if ($serviceTier !== null) {
            $payload['service_tier'] = $serviceTier;
        }
        if ($background !== null) {
            $payload['background'] = $background;
        }
        if ($includeEncryptedReasoning) {
            $payload['include'] = ['reasoning.encrypted_content'];
        }

        return $payload;
    }

    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        $value = json_decode($receipt->body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        // Preserve backwards-compatible decoding for stored historical Chat Completions receipts during recovery.
        if (! array_key_exists('output', $value) && is_array($value['choices'] ?? null)) {
            return (new OpenAiChatCompletionsClient($this->defaultOrigin, $this->schemaCompiler))->decodeGeneration($receipt);
        }

        $status = $value['status'] ?? null;
        if ($status === 'incomplete') {
            $details = is_array($value['incomplete_details'] ?? null) ? $value['incomplete_details'] : [];
            $reason = match ($details['reason'] ?? null) {
                'max_output_tokens', 'max_tokens' => 'MAX_TOKENS',
                'content_filter' => 'SAFETY',
                default => 'UNSUPPORTED',
            };

            // Never parse truncated JSON on incomplete responses; allow window splitting cleanly.
            return new GenerationResponse('', $reason, $reason === 'UNSUPPORTED');
        }

        if ($status !== 'completed') {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $output = $value['output'] ?? null;
        if (! is_array($output) || ! array_is_list($output)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $text = '';
        $sawMessage = false;
        foreach ($output as $item) {
            if (! is_array($item)) {
                return new GenerationResponse('', 'UNSUPPORTED', true);
            }
            $type = $item['type'] ?? null;
            if ($type === 'reasoning') {
                continue;
            }
            if (in_array($type, ['function_call', 'tool_call', 'custom_tool_call'], true)) {
                return new GenerationResponse('', 'UNSUPPORTED', true);
            }
            if ($type !== 'message') {
                continue;
            }
            $sawMessage = true;
            $content = $item['content'] ?? null;
            if (! is_array($content) || ! array_is_list($content)) {
                return new GenerationResponse('', 'UNSUPPORTED', true);
            }
            foreach ($content as $part) {
                if (! is_array($part)) {
                    return new GenerationResponse('', 'UNSUPPORTED', true);
                }
                $partType = $part['type'] ?? null;
                if ($partType === 'refusal') {
                    return new GenerationResponse('', 'REFUSAL');
                }
                if ($partType === 'output_text') {
                    if (! is_string($part['text'] ?? null)) {
                        return new GenerationResponse('', 'UNSUPPORTED', true);
                    }
                    $text .= $part['text'];
                }
            }
        }

        if (! $sawMessage) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        return new GenerationResponse($text, 'STOP');
    }

    public function isUncachedGenerationBody(string $body): bool
    {
        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! is_array($decoded)) {
            return false;
        }

        $input = $decoded['input'] ?? [];
        if (! is_array($input)) {
            return true;
        }
        foreach ($input as $item) {
            if (! is_array($item) || ! is_array($item['content'] ?? null)) {
                continue;
            }
            foreach ($item['content'] as $part) {
                if (is_array($part) && array_key_exists('prompt_cache_breakpoint', $part)) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function isAllowedEffort(string $model, string $effort): bool
    {
        if (! in_array($effort, self::ALLOWED_EFFORTS, true)) {
            return false;
        }

        return $effort !== 'none' || self::supportsEffortNone($model);
    }

    public static function supportsEffortNone(string $model): bool
    {
        $normalized = strtolower($model);
        foreach (['gpt-6.2-sol', 'gpt-6.1-sol', 'gpt-6.2-astra', 'o1', 'o3', 'o4'] as $reasoningOnlyPrefix) {
            if ($normalized === $reasoningOnlyPrefix || str_starts_with($normalized, $reasoningOnlyPrefix.'-')) {
                return false;
            }
        }

        return true;
    }

    private static function normalizeSamplingValue(int|string $value): int|float
    {
        if (is_int($value)) {
            return $value;
        }
        if (preg_match('/^\d+$/D', $value) === 1) {
            return (int) $value;
        }

        return (float) $value;
    }
}
