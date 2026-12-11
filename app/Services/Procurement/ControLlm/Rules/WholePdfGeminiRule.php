<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Rules;

use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;

/**
 * Prefers Gemini 4 models when the document page count exceeds the whole-PDF threshold
 * (75 for digital PDFs by default or 111 for scanned PDFs).
 */
final readonly class WholePdfGeminiRule implements TargetEligibilityRule, TargetScoringRule
{
    public const int SCANNED_MIN_PAGES = 111;

    public const int DEFAULT_DIGITAL_MIN_PAGES = 75;

    private const int GEMINI_4_BOOST_SCORE = 1000;

    public function key(): string
    {
        return 'agelto_whole_pdf_gemini';
    }

    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        return RuleVerdict::allow();
    }

    public function score(TargetCandidate $candidate, RoutingContext $context): int
    {
        if (! self::prefersWholePdf($context)) {
            return 0;
        }

        return GeminiGenerateContentClient::isGemini4($candidate->modelKey)
            ? self::GEMINI_4_BOOST_SCORE
            : 0;
    }

    public static function prefersWholePdf(RoutingContext $context): bool
    {
        $digitalMinPages = is_int($context->attributes['gemini_whole_pdf_min_pages'] ?? null)
            ? $context->attributes['gemini_whole_pdf_min_pages']
            : self::DEFAULT_DIGITAL_MIN_PAGES;

        $threshold = $context->scannedPdf ? self::SCANNED_MIN_PAGES : $digitalMinPages;
        $pageCount = $context->pageCount ?? 1;

        return $pageCount > $threshold;
    }
}
