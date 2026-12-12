<?php

declare(strict_types=1);

namespace App\Services\Procurement\Tuning;

use App\Dto\Procurement\Ai\Tuning\PromptSuggestionResponse;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CoreLlmPurpose;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\PromptSuggestionKind;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Repositories\Procurement\Ai\PromptSuggestionReadRepository;
use App\Repositories\Procurement\Ai\PromptSuggestionStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalSplitPlanner;
use App\Services\Procurement\Analyzers\Estimate\Eval\StandaloneLlmCallRunner;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * LLM-критик промптов (CorePromptStep::PromptCritic), подключённый к SmartTargetResolver
 * и StandaloneLlmCallRunner (fail-closed при отсутствии активного маршрута или при обращении к holdout).
 */
final readonly class PromptCritic
{
    public function __construct(
        private SmartTargetResolver $targetResolver,
        private PromptComposer $promptComposer,
        private PromptSuggestionReadRepository $suggestionsRead,
        private PromptSuggestionStoreRepository $suggestionsStore,
        private StandaloneLlmCallRunner $runner,
        private StructuredTaskValidator $validator,
        private ?DatasetExampleReadRepository $datasetExamples = null,
        private ?EvalSplitPlanner $splitPlanner = null,
    ) {}

    /** @param array<string,mixed> $diff */
    public function critique(PromptStep $step, array $diff, ?int $analysisId, ?int $fixtureId): ?PromptSuggestion
    {
        $this->assertNotHoldout($analysisId, $fixtureId);

        $target = $this->targetResolver->resolve(new TargetSelectionRequest(
            docType: $step->documentTypeScope()->key(),
            purpose: CoreLlmPurpose::PromptCritic->value,
            tier: ComplexityTier::Any,
            isBackgroundRun: true,
        ));

        if ($target instanceof AllTargetsExhausted) {
            throw new OperationDenied('llm_all_routes_exhausted');
        }

        $criticPrompt = $this->promptComposer->compose(CorePromptStep::PromptCritic);
        $subjectPrompt = $this->promptComposer->compose($step);

        $version = max(1, ...(array_values($criticPrompt->promptVersionSet) ?: [1]));
        $semanticValidator = new /** @implements SemanticValidator<PromptSuggestionResponse> */ class implements SemanticValidator
        {
            public function errors(object $data): array
            {
                if ($data->kind === PromptSuggestionKind::PromptPatch && trim((string) $data->proposed_content) === '') {
                    return ['prompt_patch требует непустой proposed_content.'];
                }
                if ($data->kind === PromptSuggestionKind::CorrectionHint && trim((string) $data->hint) === '') {
                    return ['correction_hint требует непустой hint.'];
                }

                return [];
            }
        };

        $task = new StructuredTask(
            responseType: PromptSuggestionResponse::class,
            prompt: new PromptSnapshot($criticPrompt->systemPart !== '' ? $criticPrompt->systemPart : 'Analyze the diff and propose a prompt patch or correction hint.', $version),
            purpose: TaskPurpose::Repair,
            validator: $semanticValidator,
            schema: new CanonicalSchema((new JsonSchemaGenerator)->generate(PromptSuggestionResponse::class, canonical: true)),
        );

        $userPayload = CanonicalJson::encode([
            'target_step' => $step->value,
            'document_type' => $step->documentTypeScope()->key(),
            'current_prompt_version_set' => $subjectPrompt->promptVersionSet,
            'current_prompt_body' => $subjectPrompt->systemPart,
            'diff' => $diff,
        ]);

        $replayIntentId = Uuid::uuid5(
            Uuid::NAMESPACE_URL,
            'prompt-critic:'.$step->value.':'.($analysisId ?? 0).':'.($fixtureId ?? 0).':'.hash('sha256', $userPayload),
        )->toString();

        $callResult = $this->runner->execute(
            pinnedContext: AnalysisContextFactory::fromTarget($target),
            resolvedPricing: $target->pricing,
            task: $task,
            rulesHash: $criticPrompt->rulesHash,
            userContent: $userPayload,
            correlationId: 'prompt-critic:'.$step->value,
            replayIntentId: $replayIntentId,
        );

        $validated = $this->validator->validate(
            $task,
            $callResult['decoded']->modelJson,
            $callResult['decoded']->finishReason,
            unexpectedContent: $callResult['decoded']->unexpectedContent,
        );
        if ($validated->disposition !== StructuredDisposition::Accepted || ! $validated->data instanceof PromptSuggestionResponse) {
            throw new OperationDenied('prompt_critic_validation_failed: '.implode('; ', $validated->errors));
        }

        $response = $validated->data;
        $promptKey = $response->kind === PromptSuggestionKind::PromptPatch ? $step->value : null;
        $normalizedCandidate = PromptSuggestion::normalizeText(
            $response->kind === PromptSuggestionKind::PromptPatch ? $response->proposed_content : $response->hint,
        );

        if ($this->suggestionsRead->hasDuplicate($response->kind, $promptKey, $normalizedCandidate)) {
            return null;
        }

        $baseVersion = $subjectPrompt->promptVersionSet[$step->value] ?? null;
        $analysisStep = str_starts_with($step->value, 'screening:')
            ? AnalysisStep::Screening->value
            : (str_starts_with($step->value, 'extraction:') ? AnalysisStep::Extraction->value : null);

        return $this->suggestionsStore->create([
            'uuid' => (string) Str::uuid7(),
            'kind' => $response->kind->value,
            'status' => PromptSuggestionStatus::Pending->value,
            'document_type' => $response->document_type ?? $step->documentTypeScope()->key(),
            'analysis_step' => $analysisStep,
            'analysis_id' => $analysisId,
            'fixture_id' => $fixtureId,
            'llm_call_id' => null,
            'prompt_key' => $promptKey,
            'prompt_step' => $response->kind === PromptSuggestionKind::PromptPatch ? $step->value : null,
            'base_version' => $baseVersion,
            'proposed_content' => $response->proposed_content,
            'hint' => $response->hint,
            'rationale' => $response->rationale,
            'evidence' => $response->evidence,
        ]);
    }

    private function assertNotHoldout(?int $analysisId, ?int $fixtureId): void
    {
        $splitsPath = ($this->splitPlanner ?? app(EvalSplitPlanner::class))->configuredSplitsPath();
        if ($splitsPath === null || ! is_file($splitsPath)) {
            throw new OperationDenied('prompt_critic_split_evidence_invalid');
        }

        $raw = file_get_contents($splitsPath);
        if ($raw === false) {
            throw new OperationDenied('prompt_critic_split_evidence_invalid');
        }

        $decoded = json_decode($raw, associative: true);
        if (! is_array($decoded) || ! is_array($decoded['holdout'] ?? null) || $decoded['holdout'] === []) {
            throw new OperationDenied('prompt_critic_split_evidence_invalid');
        }

        $holdoutCodes = [];
        foreach ($decoded['holdout'] as $code) {
            if (! is_string($code) || trim($code) === '') {
                throw new OperationDenied('prompt_critic_split_evidence_invalid');
            }
            $holdoutCodes[] = $code;
        }

        if (array_key_exists('tune', $decoded)) {
            if (! is_array($decoded['tune'])) {
                throw new OperationDenied('prompt_critic_split_evidence_invalid');
            }
            foreach ($decoded['tune'] as $tuneCode) {
                if (! is_string($tuneCode) || trim($tuneCode) === '') {
                    throw new OperationDenied('prompt_critic_split_evidence_invalid');
                }
                if (in_array($tuneCode, $holdoutCodes, true)) {
                    throw new OperationDenied('prompt_critic_holdout_forbidden');
                }
            }
        }

        $examplesRepo = $this->datasetExamples ?? app(DatasetExampleReadRepository::class);
        $holdoutVersionIds = $examplesRepo->holdoutDocumentVersionIds($holdoutCodes);

        if ($fixtureId !== null) {
            /** @var Fixture|null $fixture */
            $fixture = Fixture::query()->find($fixtureId);
            if ($fixture !== null) {
                if (in_array($fixture->code, $holdoutCodes, true)) {
                    throw new OperationDenied('prompt_critic_holdout_forbidden');
                }
                if ($fixture->document_id !== null && $holdoutVersionIds !== []) {
                    $fixtureHasHoldoutVersion = DocumentVersion::query()
                        ->where('document_id', $fixture->document_id)
                        ->whereIn('id', $holdoutVersionIds)
                        ->exists();
                    if ($fixtureHasHoldoutVersion) {
                        throw new OperationDenied('prompt_critic_holdout_forbidden');
                    }
                }
            }
        }

        if ($analysisId !== null) {
            /** @var Analysis|null $analysis */
            $analysis = Analysis::query()->with('documentVersion')->find($analysisId);
            if ($analysis !== null) {
                if (in_array($analysis->document_version_id, $holdoutVersionIds, true)) {
                    throw new OperationDenied('prompt_critic_holdout_forbidden');
                }
                $docId = $analysis->documentVersion?->document_id;
                if ($docId !== null && Fixture::query()->where('document_id', $docId)->whereIn('code', $holdoutCodes)->exists()) {
                    throw new OperationDenied('prompt_critic_holdout_forbidden');
                }
            }
        }
    }
}
