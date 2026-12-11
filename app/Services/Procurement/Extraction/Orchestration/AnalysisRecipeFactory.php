<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\Extraction\Pipeline\ColumnMapperSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\DiscoverySemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Screening\ScreeningContract;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;

/** Resolve lazily on make() so daemon instances pick up newly activated DB prompts without restart. */
final readonly class AnalysisRecipeFactory
{
    public function __construct(
        private ?PromptComposer $prompts = null,
        private ?PromptScopeRegistry $scopes = null,
    ) {}

    private function prompt(PromptComposer $prompts, PromptStep $step): PromptSnapshot
    {
        $composed = $prompts->compose($step);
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
        $schemas = new JsonSchemaGenerator;
        $screening = (new ScreeningContract)->task($this->prompt($prompts, CorePromptStep::ScreeningClassify));
        $discovery = new StructuredTask(
            PageDiscoveryOutput::class,
            $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:discovery')),
            TaskPurpose::Discovery,
            new DiscoverySemanticValidator(new PageRange(0, 1)),
            new CanonicalSchema($schemas->generate(PageDiscoveryOutput::class, canonical: true)),
        );
        $rows = new StructuredTask(
            PageExtractionOutputV2::class,
            $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:rows')),
            TaskPurpose::Rows,
            new ExtractionSemanticValidator(new PageRange(0, 1), 1, ['page:0' => 0]),
            new CanonicalSchema($schemas->generate(PageExtractionOutputV2::class, canonical: true)),
        );
        $columnMapper = new StructuredTask(
            ColumnMapperOutput::class,
            $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:column_mapper')),
            TaskPurpose::ColumnMapper,
            new ColumnMapperSemanticValidator,
            new CanonicalSchema($schemas->generate(ColumnMapperOutput::class, canonical: true)),
        );
        $repair = new StructuredTask(
            PageExtractionOutputV2::class,
            $this->prompt($prompts, $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:repair')),
            TaskPurpose::Repair,
            new ExtractionSemanticValidator(new PageRange(0, 1), 1, ['page:0' => 0]),
            new CanonicalSchema($schemas->generate(PageExtractionOutputV2::class, canonical: true)),
        );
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
