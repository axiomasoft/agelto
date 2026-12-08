<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Cache\CachePrefix;
use App\Dto\Llm\Cache\ProviderFileAsset;
use App\Dto\Llm\Requests\GenerationResponse;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Enums\Llm\OperationPurpose;
use App\Exceptions\Llm\OperationDenied;
use App\Models\Llm\LlmModel;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Schema\CanonicalJson;

/** Narrow codec only. No SDK, HTTP, route/config lookup, retry or mutable client. */
final readonly class GeminiGenerateContentClient
{
    private const array ALLOWED_OPTIONS = [
        'max_output_tokens',
        'temperature',
        'top_p',
        'top_k',
        'media_resolution',
        'api_surface',
    ];

    private const array GEMINI4_THINKING_LEVELS = ['low', 'medium', 'high', 'xhigh'];

    private const array LEGACY_THINKING_LEVELS = ['minimal', 'low', 'medium', 'high', 'xhigh'];

    private const array ALLOWED_MEDIA_RESOLUTIONS = [
        'MEDIA_RESOLUTION_HIGH',
        'MEDIA_RESOLUTION_MEDIUM',
        'MEDIA_RESOLUTION_LOW',
    ];

    public function __construct(private string $origin = 'https://generativelanguage.googleapis.com') {}

    public static function isGemini4(string $model): bool
    {
        return str_starts_with(strtolower($model), 'gemini-4-');
    }

    public static function isAllowedThinkingLevel(string $model, string $level): bool
    {
        $normalized = strtolower($level);
        $allowed = self::isGemini4($model) ? self::GEMINI4_THINKING_LEVELS : self::LEGACY_THINKING_LEVELS;

        return in_array($normalized, $allowed, true);
    }

    public function decode(string $body): GenerationResponse
    {
        $value = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }
        $feedback = $value['promptFeedback'] ?? null;
        if (is_array($feedback) && isset($feedback['blockReason'])) {
            return new GenerationResponse('', 'REFUSAL');
        }
        $candidates = $value['candidates'] ?? [];
        if (! is_array($candidates) || ! array_is_list($candidates) || count($candidates) > 1) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }
        if ($candidates === []) {
            return new GenerationResponse('', 'STOP');
        }
        $candidate = $candidates[0];
        if (! is_array($candidate) || ! is_string($candidate['finishReason'] ?? null)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }
        $content = $candidate['content'] ?? null;
        $parts = is_array($content) ? ($content['parts'] ?? []) : [];
        if (! is_array($parts) || ! array_is_list($parts)) {
            return new GenerationResponse('', $candidate['finishReason'], true);
        }
        $text = '';
        foreach ($parts as $part) {
            if (! is_array($part) || ! is_string($part['text'] ?? null) || array_diff(array_keys($part), ['text', 'thought', 'thoughtSignature']) !== []) {
                return new GenerationResponse('', $candidate['finishReason'], true);
            }
            if (($part['thought'] ?? false) !== true) {
                $text .= $part['text'];
            }
        }

        return new GenerationResponse($text, $candidate['finishReason']);
    }

    public function compile(ProviderOperationPlan $plan): ProviderWireRequest
    {
        $context = $plan->context;
        $input = $plan->generation;
        if ($plan->identity->purpose !== OperationPurpose::Generate || $input === null
            || preg_match('/^v1(?:beta)?$/D', $context->apiVersion) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $context->model) !== 1
            || array_diff(array_keys($context->options), self::ALLOWED_OPTIONS) !== []
            || array_diff(array_keys($context->thinking), ['budget', 'level', 'include_thoughts']) !== []) {
            throw new \InvalidArgumentException('Unsupported pinned Gemini operation/options.');
        }

        LlmModel::assertAllowedModelKey($context->model);

        $isGemini4 = self::isGemini4($context->model);
        if ($isGemini4 && $context->apiVersion !== 'v1') {
            throw new \InvalidArgumentException('Gemini 4 requires GA v1 endpoint; v1beta is not permitted.');
        }

        $apiSurface = $context->options['api_surface'] ?? null;
        if ($apiSurface !== null && ! in_array($apiSurface, ['generate_content', 'generateContent'], true)) {
            throw new \InvalidArgumentException('Unsupported pinned Gemini generateContent api_surface.');
        }

        $max = $context->options['max_output_tokens'] ?? null;
        $temperature = $context->options['temperature'] ?? null;
        $topP = $context->options['top_p'] ?? null;
        $topK = $context->options['top_k'] ?? null;
        $mediaResolution = $context->options['media_resolution'] ?? null;

        if (! is_int($max) || $max < 1) {
            throw new \InvalidArgumentException('Invalid pinned generation bounds.');
        }
        if ($temperature !== null && ((! is_string($temperature) && ! is_int($temperature))
            || ! is_numeric((string) $temperature)
            || bccomp((string) $temperature, '0', 6) < 0
            || bccomp((string) $temperature, '2', 6) > 0)) {
            throw new \InvalidArgumentException('Invalid pinned generation bounds.');
        }
        if ($topP !== null && ((! is_string($topP) && ! is_int($topP))
            || ! is_numeric((string) $topP)
            || bccomp((string) $topP, '0', 6) < 0
            || bccomp((string) $topP, '1', 6) > 0)) {
            throw new \InvalidArgumentException('Invalid pinned generation bounds.');
        }
        if ($topK !== null && (! is_int($topK) || $topK < 1)) {
            throw new \InvalidArgumentException('Invalid pinned generation bounds.');
        }
        if ($mediaResolution !== null && (! is_string($mediaResolution) || ! in_array($mediaResolution, self::ALLOWED_MEDIA_RESOLUTIONS, true))) {
            throw new \InvalidArgumentException('Invalid pinned Gemini media_resolution.');
        }

        $thinking = [];
        foreach (['budget' => 'thinkingBudget', 'level' => 'thinkingLevel', 'include_thoughts' => 'includeThoughts'] as $source => $target) {
            if (! array_key_exists($source, $context->thinking)) {
                continue;
            }
            $value = $context->thinking[$source];
            if ($source === 'budget') {
                if ($isGemini4) {
                    throw new \InvalidArgumentException('thinkingBudget is forbidden on Gemini 4 models; use thinkingLevel.');
                }
                if (! is_int($value) || $value < -1) {
                    throw new \InvalidArgumentException('Invalid pinned thinking option.');
                }
                $thinking[$target] = $value;
            } elseif ($source === 'level') {
                if (! is_string($value)) {
                    throw new \InvalidArgumentException('Invalid pinned thinking option.');
                }
                $normalizedLevel = strtolower($value);
                $allowedLevels = $isGemini4 ? self::GEMINI4_THINKING_LEVELS : self::LEGACY_THINKING_LEVELS;
                if (! in_array($normalizedLevel, $allowedLevels, true)) {
                    throw new \InvalidArgumentException("Invalid pinned Gemini thinkingLevel '{$value}'.");
                }
                // GenerateContent API strictly requires UPPERCASE thinkingLevel (LOW|MEDIUM|HIGH|XHIGH).
                $thinking[$target] = strtoupper($normalizedLevel);
            } else {
                if (! is_bool($value)) {
                    throw new \InvalidArgumentException('Invalid pinned thinking option.');
                }
                $thinking[$target] = $value;
            }
        }
        if (isset($thinking['thinkingBudget'], $thinking['thinkingLevel'])) {
            throw new \InvalidArgumentException('Thinking budget and level are mutually exclusive.');
        }

        $config = [
            'maxOutputTokens' => $max,
            'responseMimeType' => 'application/json',
            'responseJsonSchema' => $input->schema->definition,
        ];

        // Gemini 4 strictly omits temperature, topP, and topK from generationConfig.
        if (! $isGemini4) {
            if ($temperature !== null) {
                $config['temperature'] = (float) $temperature;
            }
            if ($topP !== null) {
                $config['topP'] = (float) $topP;
            }
            if ($topK !== null) {
                $config['topK'] = $topK;
            }
        }

        if ($mediaResolution !== null) {
            $config['mediaResolution'] = $mediaResolution;
        } elseif ($isGemini4 && $input->files !== []) {
            $config['mediaResolution'] = 'MEDIA_RESOLUTION_HIGH';
        }

        if ($thinking !== []) {
            $config['thinkingConfig'] = $thinking;
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $input->system->content]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $input->user]]]],
            'generationConfig' => $config,
        ];

        if ($input->files !== [] || $input->cache !== null) {
            $capabilities = $input->capabilities ?? throw new OperationDenied('capability_configuration_hold');
            $capabilities->assertContext($context, 'generateContent');
            if (! $capabilities->files) {
                throw new OperationDenied('files_unsupported');
            }
            foreach ($input->files as $file) {
                self::assertOwnedGenerationFile($file, $context);
                if (! $file->usable() || preg_match('~^https://generativelanguage\.googleapis\.com/v1(?:beta)?/files/[a-z0-9-]+$~D', $file->uri) !== 1) {
                    throw new OperationDenied('file_asset_unavailable');
                }
            }
            $cached = $input->cache;
            // NEVER use removed cachedContents for Gemini 4 or when explicit_context_cache === false.
            if (! $isGemini4 && $cached !== null && $capabilities->explicitCache && $cached->usable()) {
                if ($cached->key->context != $context || preg_match('~^cachedContents/[a-zA-Z0-9_-]+$~D', $cached->name) !== 1
                    || $cached->key->schemaToolPolicyHash !== self::schemaPolicyHash($input->schema->canonicalHash)) {
                    throw new OperationDenied('cache_identity_drift');
                }
                unset($payload['systemInstruction']);
                $payload['cachedContent'] = $cached->name;
            } else {
                // Append-only order (fileData BEFORE variable user prompt) maximizes Gemini 4 free Implicit Caching (-95%).
                $payload['contents'][0]['parts'] = [
                    ...self::fileParts($input->prefix),
                    ...array_map(
                        static fn ($file): array => ['fileData' => ['mimeType' => $file->key->mime, 'fileUri' => $file->uri]],
                        $input->prefix === null ? $input->files : [],
                    ),
                    ['text' => $input->user],
                ];
            }
        }

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/'.$context->apiVersion.'/models/'.$context->model.':generateContent',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode($payload),
            capabilities: $input->capabilities,
        );
    }

    public static function schemaPolicyHash(string $canonicalSchemaHash): string
    {
        return hash('sha256', CanonicalJson::encode(['canonical_schema' => $canonicalSchemaHash, 'tools' => 'forbidden', 'version' => 1]));
    }

    private static function assertOwnedGenerationFile(ProviderFileAsset $file, PinnedLlmContext $context): void
    {
        if ($file->key->context->provider !== $context->provider || $file->key->context->account !== $context->account) {
            throw new \InvalidArgumentException('File belongs to a different provider/account/API.');
        }

        if ($file->key->context->apiVersion === $context->apiVersion) {
            return;
        }

        if ($context->apiVersion === 'v1'
            && $file->key->context->apiVersion === 'v1beta'
            && preg_match('~^https://generativelanguage\.googleapis\.com/v1beta/files/[a-z0-9-]+$~D', $file->uri) === 1) {
            return;
        }

        throw new \InvalidArgumentException('File belongs to a different provider/account/API.');
    }

    /** @return list<array{fileData: array{mimeType: string, fileUri: string}}> */
    public static function fileParts(?CachePrefix $prefix): array
    {
        return $prefix === null ? [] : array_map(static fn ($file): array => ['fileData' => ['mimeType' => $file->key->mime, 'fileUri' => $file->uri]], $prefix->files);
    }
}
