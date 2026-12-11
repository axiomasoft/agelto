<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\CorePromptStep;
use ControLlm\Contracts\Prompts\PromptStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Ai\AiDocumentType;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use App\Services\Procurement\Extraction\Pipeline\ColumnMapperSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\DiscoverySemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Screening\ScreeningContract;

/** Resolve lazily on make() so daemon instances pick up newly activated DB prompts without restart. */
final readonly class AnalysisRecipeFactory
{
    public function __construct(
        private ?PromptComposer $prompts = null,
        private ?PromptScopeRegistry $scopes = null,
    ) {}

    /** @param class-string $schemaClass */
    private function prompt(PromptComposer $prompts, PromptStep $step, string $schemaClass): PromptSnapshot
    {
        $composed = $prompts->compose($step, [$schemaClass]);
        if ($composed->systemPart === '') {
            throw new \LogicException("Missing canonical analysis prompt for step {$step->value}.");
        }
        $version = max(1, ...array_values($composed->promptVersionSet));

        return new PromptSnapshot($composed->systemPart, $version);
    }

    private function manifest(): TaskManifest
    {
        $prompts = $this->prompts ?? app(PromptComposer::class);
        $scopes = $this->scopes ?? app(PromptScopeRegistry::class);
        $screening = (new ScreeningContract)->task($this->prompt($prompts, CorePromptStep::ScreeningClassify, ScreeningOutputV2::class));
        $discovery = new StructuredTask(PageDiscoveryOutput::class, $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:discovery'), PageDiscoveryOutput::class), TaskPurpose::Discovery,
            new DiscoverySemanticValidator(new PageRange(0, 1)));
        $rows = new StructuredTask(PageExtractionOutputV2::class, $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:rows'), PageExtractionOutputV2::class), TaskPurpose::Rows,
            new ExtractionSemanticValidator(new PageRange(0, 1), 1, ['page:0' => 0]));
        $columnMapper = new StructuredTask(ColumnMapperOutput::class, $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:column_mapper'), ColumnMapperOutput::class), TaskPurpose::ColumnMapper,
            new ColumnMapperSemanticValidator);
        $repair = new StructuredTask(PageExtractionOutputV2::class, $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:repair'), PageExtractionOutputV2::class), TaskPurpose::Repair,
            new ExtractionSemanticValidator(new PageRange(0, 1), 1, ['page:0' => 0]));
        $manifest = new TaskManifest(array_map(static fn (StructuredTask $task): TaskSnapshot => new TaskSnapshot($task->purpose, $task->prompt, $task->schema), [$screening, $discovery, $rows, $columnMapper, $repair]));
        foreach ($manifest->tasks as $task) {
            (new ProviderSchemaCompiler)->compile($task->schema);
        }

        return $manifest;
    }

    public function make(ContentHash $preparation, PinnedLlmContext $context, CoverageStrategy $coverage,
        string $currency = 'RUB', string $locale = 'ru-RU', ?ScreeningPolicySnapshot $screening = null,
        string $analyzerVersion = 'estimate-pages/1'): AnalysisRecipe
    {
        return new AnalysisRecipe($preparation, $analyzerVersion, $this->manifest(), $context, $coverage, $currency, $locale,
            $screening ?? new ScreeningPolicySnapshot, ExtractionSemanticValidator::configuredArithmetic());
    }
}
