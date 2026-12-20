<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec;

use App\Enums\Procurement\Analyzers\TechSpec\TechSpecLlmPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Models\Procurement\Ai\Analysis;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReviewBuilder;
use App\Services\Procurement\Contracts\DocumentAnalyzer;
use App\Services\Procurement\Contracts\Dto\AnalysisSummary;
use App\Services\Procurement\Contracts\Dto\SummaryMetric;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Errors\UnsupportedConsumer;

/**
 * Плагин анализатора технических заданий (`tech_spec`).
 * Флаг объявляет намерение извлекать данные. Process Core сохраняет retain до подключения
 * исполнителя и фиксации результата через SupportsAnalysisPipeline.
 */
final readonly class TechSpecAnalyzer implements DocumentAnalyzer
{
    public function __construct(
        private TechSpecReviewBuilder $reviewBuilder = new TechSpecReviewBuilder,
    ) {}

    public function hasExtraction(): bool
    {
        return (bool) config('ai.tech_spec_extraction_enabled', false);
    }

    public function dispatchExtraction(int $documentId): void
    {
        throw new UnsupportedConsumer;
    }

    /** @return list<PromptStep> */
    public function promptSteps(): array
    {
        return [
            TechSpecPromptStep::ExtractionSummary,
        ];
    }

    /** @return list<LlmPurpose> */
    public function purposes(): array
    {
        return [
            TechSpecLlmPurpose::ExtractTechSpecSummary,
        ];
    }

    public function summarize(Analysis $analysis): AnalysisSummary
    {
        $result = $analysis->result;

        if ($result?->get('schema') === TechSpecReview::SCHEMA_VERSION) {
            return $this->reviewBuilder->summarizePayload($result->all());
        }

        // `result` is cast to a Collection, so an is_array() check would always report zero items.
        $requirements = $result?->get('key_requirements');
        $risks = $result?->get('risks');
        $requirementsCount = is_array($requirements) ? count($requirements) : 0;
        $risksCount = is_array($risks) ? count($risks) : 0;

        return new AnalysisSummary(
            title: "ТЗ: {$requirementsCount} треб., {$risksCount} рисков",
            metrics: [
                new SummaryMetric(label: 'Требования', value: $requirementsCount),
                new SummaryMetric(label: 'Риски', value: $risksCount),
            ],
        );
    }
}
