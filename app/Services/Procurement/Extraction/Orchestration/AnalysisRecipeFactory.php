<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Screening\ScreeningContract;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;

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

    private function manifest(bool $includeTechSpec = false): TaskManifest
    {
        $prompts = $this->prompts ?? app(PromptComposer::class);
        $scopes = $this->scopes ?? app(PromptScopeRegistry::class);
        $screening = (new ScreeningContract)->task($this->prompt($prompts, CorePromptStep::ScreeningClassify));
        $tasks = [new TaskSnapshot($screening->purpose, $screening->prompt, $screening->schema)];
        $registry = app(DocumentAnalyzerRegistry::class);
        // Вариант A (S01 §3): стандартный сметный AnalysisRecipe включает только Screening + Estimate,
        // поэтому переключение AI_TECH_SPEC_EXTRACTION_ENABLED=true оставляет $recipe->hash смет неизменным.
        $allowedTypes = $includeTechSpec
            ? [AiDocumentType::Estimate, AiDocumentType::TechSpec]
            : [AiDocumentType::Estimate];

        foreach ($allowedTypes as $type) {
            $pipeline = $type === AiDocumentType::TechSpec
                ? $registry->registeredPipeline($type)
                : $registry->pipeline($type);
            if ($pipeline !== null) {
                array_push($tasks, ...$pipeline->tasks(fn (string $step): PromptSnapshot => $this->prompt($prompts, $scopes->promptStepFor($type, $step))));
            }
        }
        $manifest = new TaskManifest($tasks);
        foreach ($manifest->tasks as $task) {
            (new ProviderSchemaCompiler)->compile($task->schema);
        }

        return $manifest;
    }

    public function make(ContentHash $preparation, PinnedLlmContext $context, CoverageStrategy $coverage,
        string $currency = 'RUB', string $locale = 'ru-RU', ?ScreeningPolicySnapshot $screening = null,
        string $analyzerVersion = 'estimate-pages/1', bool $includeTechSpec = false): AnalysisRecipe
    {
        return new AnalysisRecipe($preparation, $analyzerVersion, $this->manifest($includeTechSpec), $context, $coverage, $currency, $locale,
            $screening ?? new ScreeningPolicySnapshot, ExtractionSemanticValidator::configuredArithmetic());
    }
}
