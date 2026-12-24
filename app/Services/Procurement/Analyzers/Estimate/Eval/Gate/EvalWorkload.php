<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Llm\ParsingDictionary;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Support\Json\StringKeyMap;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class EvalWorkload
{
    public function __construct(
        private EvalRunReadRepository $evalRunReads,
        private SmartTargetResolver $targetResolver,
        private PromptComposer $promptComposer,
    ) {}

    /**
     * @param  array{estimated_input_tokens: int, page_count: int, is_scanned: bool, expected_prefix_reuses: int, document_version_id: ?int}  $workloadRouting
     */
    public function resolveExecutionTarget(string $task, ?int $routingPolicyId, array $workloadRouting): ResolvedExecutionTarget
    {
        $request = new TargetSelectionRequest(
            docType: $task === 'screening' ? 'any' : AiDocumentType::Estimate->value,
            purpose: $task === 'screening' ? TaskPurpose::Screening : TaskPurpose::AttachedFull,
            tier: $task === 'screening' ? ComplexityTier::Triage : ComplexityTier::Any,
            estimatedInputTokens: $workloadRouting['estimated_input_tokens'],
            pageCount: $workloadRouting['page_count'],
            expectedPrefixReuses: $workloadRouting['expected_prefix_reuses'],
            isBackgroundRun: true,
            isScanned: $workloadRouting['is_scanned'],
            spendScopeKey: is_int($workloadRouting['document_version_id'] ?? null) ? DocumentSpendScope::forVersion($workloadRouting['document_version_id'])->value : null,
        );

        if ($routingPolicyId !== null) {
            /** @var LlmRoutingPolicy|null $policy */
            $policy = $this->evalRunReads->routingPolicy($routingPolicyId);

            if ($policy === null) {
                throw new RuntimeException("Политика маршрутизации #{$routingPolicyId} не найдена.");
            }

            $resolved = $this->targetResolver->resolveForCandidatePolicy($request, $policy);
            if ($resolved instanceof AllTargetsExhausted && $task !== 'screening') {
                $fallbackRequest = new TargetSelectionRequest(
                    docType: AiDocumentType::Estimate->value,
                    purpose: TaskPurpose::Rows,
                    tier: ComplexityTier::Any,
                    estimatedInputTokens: $workloadRouting['estimated_input_tokens'],
                    pageCount: $workloadRouting['page_count'],
                    expectedPrefixReuses: $workloadRouting['expected_prefix_reuses'],
                    isBackgroundRun: true,
                    isScanned: $workloadRouting['is_scanned'],
                    spendScopeKey: is_int($workloadRouting['document_version_id'] ?? null) ? DocumentSpendScope::forVersion($workloadRouting['document_version_id'])->value : null,
                );
                $resolved = $this->targetResolver->resolveForCandidatePolicy($fallbackRequest, $policy);
            }
            if ($resolved instanceof AllTargetsExhausted) {
                throw new OperationDenied('llm_all_routes_exhausted');
            }

            return $resolved;
        }

        $resolved = $this->targetResolver->resolve($request);
        if ($resolved instanceof AllTargetsExhausted && $task !== 'screening') {
            $fallbackRequest = new TargetSelectionRequest(
                docType: AiDocumentType::Estimate->value,
                purpose: TaskPurpose::Rows,
                tier: ComplexityTier::Any,
                estimatedInputTokens: $workloadRouting['estimated_input_tokens'],
                pageCount: $workloadRouting['page_count'],
                expectedPrefixReuses: $workloadRouting['expected_prefix_reuses'],
                isBackgroundRun: true,
                isScanned: $workloadRouting['is_scanned'],
                spendScopeKey: is_int($workloadRouting['document_version_id'] ?? null) ? DocumentSpendScope::forVersion($workloadRouting['document_version_id'])->value : null,
            );
            $resolved = $this->targetResolver->resolve($fallbackRequest);
        }
        if ($resolved instanceof AllTargetsExhausted) {
            throw new OperationDenied('llm_all_routes_exhausted');
        }

        return $resolved;
    }

    public function composePinnedPrompt(string $task, ?int $promptId, ?int $dictionaryId): ComposedPrompt
    {
        $candidatePrompt = $promptId !== null ? $this->evalRunReads->candidatePrompt($promptId) : null;
        $candidateDictionary = $dictionaryId !== null
            ? $this->evalRunReads->candidateDictionary($dictionaryId)
            : null;

        $step = $this->resolvePromptStepForCandidate($task, $candidatePrompt, $candidateDictionary);

        $composed = $this->promptComposer->compose(
            step: $step,
            candidatePrompt: $candidatePrompt,
            context: $candidateDictionary !== null ? ['candidate_dictionary' => $candidateDictionary] : [],
        );

        if ($step === EstimatePromptStep::ExtractionAttachedFull) {
            $attachedUser = AttachedEstimateContract::resolveAttachedUserInstructionWithCandidate($step, $candidatePrompt);
            if ($attachedUser !== null) {
                return new ComposedPrompt(
                    systemPart: $composed->systemPart,
                    rulesHash: $composed->rulesHash,
                    promptVersionSet: $composed->promptVersionSet,
                    attachedUserInstruction: $attachedUser,
                );
            }
        }

        return $composed;
    }

    private function resolvePromptStepForCandidate(string $task, ?Prompt $candidatePrompt, ?ParsingDictionary $candidateDictionary): PromptStep
    {
        if ($task === 'screening') {
            return CorePromptStep::ScreeningClassify;
        }

        if ($candidatePrompt !== null) {
            if ($candidatePrompt->step === CorePromptStep::Global->value
                || $candidatePrompt->step === EstimatePromptStep::ExtractionGlobal->value) {
                return EstimatePromptStep::ExtractionAttachedFull;
            }

            $resolved = EstimatePromptStep::tryFrom($candidatePrompt->step);
            if ($resolved === null) {
                throw new InvalidArgumentException("Candidate prompt '{$candidatePrompt->key}' step '{$candidatePrompt->step}' is incompatible with task '{$task}'.");
            }

            return $resolved;
        }

        if ($candidateDictionary !== null) {
            $steps = $candidateDictionary->applies_to_steps;
            if (in_array(EstimatePromptStep::ExtractionAttachedFull->value, $steps, true)) {
                return EstimatePromptStep::ExtractionAttachedFull;
            }
            foreach ($steps as $stepValue) {
                $candidateStep = EstimatePromptStep::tryFrom($stepValue);
                if ($candidateStep !== null) {
                    return $candidateStep;
                }
            }

            throw new InvalidArgumentException("Candidate dictionary '{$candidateDictionary->code}' does not apply to any extraction step.");
        }

        return EstimatePromptStep::ExtractionAttachedFull;
    }

    /**
     * @param  Collection<int, DatasetExample>  $examples
     * @param  array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}>  $resolvedInputs
     * @return array{estimated_input_tokens: int, page_count: int, is_scanned: bool, expected_prefix_reuses: int, document_version_id: ?int}
     */
    public function deriveWorkloadRoutingInputs(ComposedPrompt $composed, Collection $examples, array $resolvedInputs): array
    {
        $systemTokens = $composed->systemPart === '' ? 0 : (int) ceil(strlen($composed->systemPart) / 4);
        $versionIds = $examples
            ->map(static fn (DatasetExample $example): int => (int) $example->document_version_id)
            ->filter()->unique()->values()->all();

        /** @var array<int, list<DocumentRepresentation>> $repsByVersion */
        $repsByVersion = [];
        if ($versionIds !== []) {
            foreach ($this->evalRunReads->representations($versionIds) as $repRow) {
                $repsByVersion[(int) $repRow->document_version_id][] = $repRow;
            }
        }

        $maxExampleTokens = 0;
        $maxPageCount = 1;
        $anyScanned = false;

        foreach ($examples as $example) {
            /** @var DatasetExample $example */
            $resolvedInput = $resolvedInputs[$example->id] ?? null;
            $versionReps = $repsByVersion[(int) $example->document_version_id] ?? [];
            $repr = null;
            if (is_array($resolvedInput) && isset($resolvedInput['representation_kind'])) {
                foreach ($versionReps as $candidateRep) {
                    if ($candidateRep->kind === $resolvedInput['representation_kind']) {
                        $repr = $candidateRep;
                        break;
                    }
                }
            }
            $repr ??= $versionReps[0] ?? null;

            $pageCount = 1;
            $isScanned = false;
            if ($repr !== null) {
                $manifest = $this->decodeJsonMap($repr->getAttribute('coverage_manifest'));
                $meta = $this->decodeJsonMap($repr->meta);
                $sourceUnits = is_int($manifest['source_units'] ?? null) ? $manifest['source_units'] : null;
                $pageCount = max(1, (int) ($sourceUnits ?? $repr->page_count ?? 1));

                $pages = $manifest['pages'] ?? null;
                if (is_array($pages) && $pages !== []) {
                    $ocrPages = 0;
                    $nativePages = 0;
                    foreach ($pages as $page) {
                        if (! is_array($page)) {
                            continue;
                        }
                        $status = $page['status'] ?? null;
                        if ($status === PageTextStatus::OcrText->value) {
                            $ocrPages++;
                        } elseif ($status === PageTextStatus::NativeText->value) {
                            $nativePages++;
                        }
                    }
                    if ($ocrPages > 0 && $ocrPages >= $nativePages) {
                        $isScanned = true;
                    }
                } elseif ($meta !== []) {
                    $isScanned = ($meta['is_scanned'] ?? $meta['scanned'] ?? false) === true;
                }
            }

            $exampleTokens = 0;
            if ($repr !== null && is_int($repr->token_estimate) && $repr->token_estimate > 0) {
                $exampleTokens = $repr->token_estimate;
            } elseif (is_array($resolvedInput) && isset($resolvedInput['text'])) {
                $exampleTokens = (int) ceil(strlen($resolvedInput['text']) / 4);
            } elseif ($repr !== null && is_int($repr->size_bytes) && $repr->size_bytes > 0) {
                $exampleTokens = (int) ceil($repr->size_bytes / 4);
            }

            $maxExampleTokens = max($maxExampleTokens, $exampleTokens);
            $maxPageCount = max($maxPageCount, $pageCount);
            $anyScanned = $anyScanned || $isScanned;
        }

        return [
            'estimated_input_tokens' => $systemTokens + $maxExampleTokens,
            'page_count' => $maxPageCount,
            'is_scanned' => $anyScanned,
            'expected_prefix_reuses' => max(1, $examples->count()),
            'document_version_id' => $examples->count() === 1 ? $examples->first()?->document_version_id : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonMap(mixed $value): array
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        return is_string($value) ? StringKeyMap::decodeOrEmpty($value) : StringKeyMap::from($value);
    }

    /**
     * @param  array<string, int>  $promptVersionSet
     * @param  Collection<int, DatasetExample>  $examples
     * @param  array<int, array{representation_kind: RepresentationKind, text: string}|array{skip: string}>  $resolvedInputs
     * @param  array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}  $splitMeta
     * @param  list<int>  $crossSplitVersionIds
     * @param  array{estimated_input_tokens: int, page_count: int, is_scanned: bool, expected_prefix_reuses: int, document_version_id: ?int}  $workloadRouting
     */
    public function computeRunFingerprint(
        string $task,
        string $documentType,
        string $datasetVersion,
        string $split,
        ResolvedExecutionTarget $target,
        array $promptVersionSet,
        string $rulesHash,
        ?string $attachedUserInstruction,
        Collection $examples,
        array $resolvedInputs,
        array $splitMeta,
        array $crossSplitVersionIds,
        array $workloadRouting,
        ?int $promptId,
        ?int $dictionaryId,
        ?int $routingPolicyId,
    ): string {
        ksort($promptVersionSet);
        $holdoutCodes = $splitMeta['holdout'];
        $sortedHoldout = $holdoutCodes;
        sort($sortedHoldout);
        $sortedTune = $splitMeta['tune'];
        sort($sortedTune);
        $sortedOverlap = $splitMeta['overlap'];
        sort($sortedOverlap);

        $examplePins = $examples
            ->sortBy('id')
            ->map(static function (DatasetExample $ex) use ($resolvedInputs, $holdoutCodes): array {
                $input = $resolvedInputs[$ex->id] ?? ['skip' => 'unresolved'];
                $inputHash = isset($input['skip'])
                    ? 'skip:'.$input['skip']
                    : hash('sha256', $input['representation_kind']->value.':'.$input['text']);
                $code = $ex->fixture?->code;

                return [
                    'id' => $ex->id,
                    'version' => $ex->version,
                    'document_version_id' => $ex->document_version_id,
                    'split_membership' => ($code !== null && in_array($code, $holdoutCodes, true)) ? 'holdout' : 'tune',
                    'gold_hash' => hash('sha256', CanonicalJson::encode($ex->gold?->all() ?? [])),
                    'input_hash' => $inputHash,
                ];
            })
            ->values()
            ->all();

        return hash('sha256', CanonicalJson::encode([
            'task' => $task,
            ...($task === 'extraction' ? ['metrics_version' => EvalMetrics::VERSION] : []),
            'document_type' => $documentType,
            'dataset_version' => $datasetVersion,
            'split' => $split,
            'provider' => $target->account->provider->code,
            'account_id' => $target->account->id,
            'execution_via' => $target->account->execution_via,
            'model' => $target->model->model_key,
            'remote_model_id' => $target->target->remote_model_id,
            'policy_settings' => [
                'policy_id' => $target->policy->id,
                'document_type' => $target->policy->scope_key,
                'purpose' => $target->policy->purpose,
                'complexity_tier' => $target->policy->complexity_tier,
                'min_pages' => $target->policy->minPages(),
                'max_pages' => $target->policy->maxPages(),
                'effort' => $target->policy->effort,
                'input_mode' => $target->inputMode,
                'service_tier' => $target->serviceTier,
                'resolved_effort' => $target->resolvedEffort,
                'max_output_tokens' => $target->policy->max_output_tokens,
                'max_cost_usd_micros' => $target->policy->max_cost_usd_micros,
                'preferred_execution_via' => $target->policy->preferred_execution_via,
                'pinned_account_id' => $target->policy->pinned_account_id,
                'requires_raw_pdf_vision' => $target->policy->requiresRawPdfVision(),
                'api_surface' => $target->apiSurface,
                'planned_cache_ttl' => $target->plannedCacheTtl,
            ],
            'workload_routing_inputs' => $workloadRouting,
            'prompt_version_set' => $promptVersionSet,
            'rules_hash' => $rulesHash,
            'attached_user_hash' => $attachedUserInstruction !== null ? hash('sha256', $attachedUserInstruction) : null,
            'split_snapshot' => [
                'exists' => $splitMeta['exists'],
                'holdout' => $sortedHoldout,
                'tune' => $sortedTune,
                'overlap' => $sortedOverlap,
                'cross_split_version_ids' => $crossSplitVersionIds,
            ],
            'examples' => $examplePins,
            'prompt_id' => $promptId,
            'dictionary_id' => $dictionaryId,
            'routing_policy_id' => $routingPolicyId,
        ]));
    }
}
