<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec;

use App\Enums\Llm\LlmPurpose;
use App\Enums\Llm\PromptStep;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecLlmPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Exceptions\Llm\UnsupportedConsumer;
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
        $result = is_array($analysis->result) ? $analysis->result : [];
        $requirementsCount = is_array($result['key_requirements'] ?? null) ? count($result['key_requirements']) : 0;
        $risksCount = is_array($result['risks'] ?? null) ? count($result['risks']) : 0;

        return new AnalysisSummary(
            title: "ТЗ: {$requirementsCount} треб., {$risksCount} рисков",
            metrics: [
                new SummaryMetric(label: 'Требования', value: $requirementsCount),
                new SummaryMetric(label: 'Риски', value: $risksCount),
            ],
        );
    }
}
