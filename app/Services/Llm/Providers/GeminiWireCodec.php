<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Requests\GenerationResponse;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Services\Llm\Contracts\ProviderWireCodec;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;

final readonly class GeminiWireCodec implements ProviderWireCodec
{
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        $surface = $this->resolvePinnedSurface(
            $plan->context->options['api_surface'] ?? null,
            $plan->generation?->capabilities?->apiSurface,
        );

        return $surface === 'interactions'
            ? (new GeminiInteractionsClient($origin))->compileGeneration($plan, $origin)
            : (new GeminiGenerateContentClient($origin))->compile($plan);
    }

    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        $surface = $this->resolvePinnedSurface(
            $receipt->call->context->options['api_surface'] ?? null,
            null,
        );

        return $surface === 'interactions'
            ? (new GeminiInteractionsClient)->decodeGeneration($receipt)
            : (new GeminiGenerateContentClient)->decode($receipt->body);
    }

    public function isUncachedGenerationBody(string $body): bool
    {
        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return is_array($decoded) && ! array_key_exists('cachedContent', $decoded);
    }

    private function resolvePinnedSurface(bool|int|string|null $optionSurface, ?string $capabilitySurface): string
    {
        $normalizedOption = match ($optionSurface) {
            null => null,
            'generate_content', 'generateContent' => 'generate_content',
            'interactions' => 'interactions',
            default => throw new \InvalidArgumentException('Unsupported pinned Gemini api_surface.'),
        };

        $normalizedCap = match ($capabilitySurface) {
            null => null,
            'generate_content', 'generateContent' => 'generate_content',
            'interactions' => 'interactions',
            default => throw new \InvalidArgumentException('Unsupported Gemini capability apiSurface.'),
        };

        if ($normalizedOption !== null && $normalizedCap !== null && $normalizedOption !== $normalizedCap) {
            throw new \InvalidArgumentException('Gemini pinned api_surface option disagrees with capabilities.');
        }

        return $normalizedOption ?? $normalizedCap ?? 'generate_content';
    }
}
