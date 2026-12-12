<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Services\Procurement\Screening\ComplexityGuard;
use ControLlm\Domain\Enums\ComplexityTier;

/**
 * Authoritative backend complexity & track routing decision produced by
 * {@see ComplexityGuard}.
 */
final readonly class ComplexityGuardResult
{
    /**
     * @param  list<string>  $triggeredSignals
     * @param  array<string, mixed>  $signalValues
     */
    public function __construct(
        public ComplexityTier $complexityTier,
        public bool $requiresRawPdfVision,
        public string $analysisTrack,
        public array $triggeredSignals,
        public array $signalValues = [],
    ) {}
}
