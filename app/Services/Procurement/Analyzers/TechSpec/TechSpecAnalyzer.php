<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec;

use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Contracts\Prompts\PromptStep;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecLlmPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use ControLlm\Errors\UnsupportedConsumer;
use App\Models\Procurement\Ai\Analysis;
use App\Services\Procurement\Contracts\DocumentAnalyzer;
use App\Services\Procurement\Contracts\Dto\AnalysisSummary;
use App\Services\Procurement\Contracts\Dto\SummaryMetric;

/**
 * Плагин анализатора технических заданий (`tech_spec`).
 * Демонстрирует и закрепляет мульти-документную архитектуру Agelto:
 * по умолчанию работает в режиме `retain` (`hasExtraction() = false`), включается
 * через `AI_TECH_SPEC_EXTRACTION_ENABLED=true` без правки ядра конвейера.
 */
final readonly class TechSpecAnalyzer implements DocumentAnalyzer
{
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
        // `result` is cast to a Collection, so an is_array() check would always report zero items.
        $requirements = $analysis->result?->get('key_requirements');
        $risks = $analysis->result?->get('risks');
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
