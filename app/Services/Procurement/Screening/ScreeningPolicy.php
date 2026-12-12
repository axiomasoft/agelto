<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;

/** Model confidence never declares an estimate verified; no route/model escalation on resume. */
final readonly class ScreeningPolicy
{
    public function __construct(
        private ?DocumentAnalyzerRegistry $analyzers = null,
    ) {}

    public function decide(ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result, ScreeningPolicySnapshot $policy): ScreeningDecision
    {
        $hasAnalyzer = $this->hasExtractionAnalyzer($result->document_type);

        [$disposition, $reason] = match (true) {
            $policy->ignoredByRule => [ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule],
            $result->confidence < $policy->confidenceLow => [ScreeningDisposition::Ignore, ScreeningDecisionReason::LowConfidence],
            $result->confidence <= $policy->confidenceHigh => [ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence],
            $result->document_type === AiDocumentType::Unknown => [ScreeningDisposition::Ignore, ScreeningDecisionReason::UnknownType],
            $hasAnalyzer => [ScreeningDisposition::Extract, ScreeningDecisionReason::AnalyzerAvailable],
            default => [ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer],
        };

        return new ScreeningDecision($disposition, $reason, $disposition === ScreeningDisposition::Extract);
    }

    /** Учитывает доступность исполнителя и фиксации результата в Process Core. */
    public function decideForRun(ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result, ScreeningPolicySnapshot $policy): ScreeningDecision
    {
        $decision = $this->decide($result, $policy);
        if ($decision->disposition === ScreeningDisposition::Extract && $this->pipeline($result->document_type) === null) {
            return new ScreeningDecision(ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer, false);
        }

        return $decision;
    }

    public function pipeline(AiDocumentType $type): ?SupportsAnalysisPipeline
    {
        return ($this->analyzers ?? app(DocumentAnalyzerRegistry::class))->pipeline($type);
    }

    private function hasExtractionAnalyzer(AiDocumentType $type): bool
    {
        if ($this->analyzers !== null) {
            return $this->analyzers->for($type)?->hasExtraction() === true;
        }

        if ($type === AiDocumentType::Estimate) {
            return true;
        }

        return $type === AiDocumentType::TechSpec && (bool) config('ai.tech_spec_extraction_enabled', false);
    }
}
