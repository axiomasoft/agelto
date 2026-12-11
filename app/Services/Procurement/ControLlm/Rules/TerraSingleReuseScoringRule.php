<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Rules;

use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\TargetCandidate;

/**
 * Prefers `gpt-6.1-terra` for single-pass chunk extraction when whole-PDF Gemini routing is inactive.
 */
final readonly class TerraSingleReuseScoringRule implements TargetScoringRule
{
    private const int TERRA_SINGLE_REUSE_SCORE = 100;

    public function key(): string
    {
        return 'agelto_terra_single_reuse';
    }

    public function score(TargetCandidate $candidate, RoutingContext $context): int
    {
        if (WholePdfGeminiRule::prefersWholePdf($context)) {
            return 0;
        }

        if ($context->expectedPrefixReuses !== 1) {
            return 0;
        }

        return $candidate->modelKey === 'gpt-6.1-terra' ? self::TERRA_SINGLE_REUSE_SCORE : 0;
    }
}
