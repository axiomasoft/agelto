<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use App\Services\Procurement\Extraction\Pipeline\DiscoverySemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Screening\ScreeningContract;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Domain\Enums\StructuredDisposition;
use Illuminate\Console\Command;
use Spatie\LaravelData\Data;

final readonly class LiveEstimateCall
{
    public function __construct(
        private StructuredCallExecutor $executor,
        private ProviderSchemaCompiler $schemaCompiler,
        private EvaluationRepository $evaluation,
    ) {}

    /**
     * @param  array{uncached_input: int, cached_input: int, output: int, thinking: int}  $usageTotals
     * @param  numeric-string  $totalCost
     * @return array{operation: AuthorizedProviderOperation, receipt: VerifiedReceipt, decoded: GenerationResponse, validation: ?StructuredResult<Data>, settled_cost: numeric-string}|null
     */
    public function executeLiveCall(
        Command $console,
        LiveEstimateSession $session,
        ExecutionLease $lease,
        TaskPurpose $purpose,
        PageRange $range,
        string $promptText,
        ContentHash $inputHash,
        string $totalCost,
        array &$usageTotals,
        ?AnalysisWindowSnapshot $window = null,
    ): ?array {
        if (bccomp(bcadd($totalCost, $session->connection->pricing->upperBound, 8), $session->capUsd, 8) > 0) {
            $console->error("Превышен --cap={$session->capUsd} USD до запуска {$purpose->value}.");

            return null;
        }

        $snapshot = $session->run->recipe->tasks->task($purpose);
        $token = substr(hash('sha256', $session->run->recipe->hash->hex.':'.$session->run->representationHash->hex), 0, 12);
        $meta = $window !== null
            ? ['estimate_ordinal' => $window->estimateOrdinal, 'range' => $range->fields(), 'semantic_reask_ordinal' => 0]
            : ['range' => $range->fields(), 'semantic_reask_ordinal' => 0];
        $user = (new UntrustedDocumentSanitizer)->wrap($promptText, $token)."\n\n".CanonicalJson::encode($meta);

        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $session->run->recipe->hash->hex,
                inputHash: $inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: $session->run->id->value,
            ),
            context: $session->connection->context,
            pricing: $session->connection->pricing,
            consumerCorrelationId: $lease->workId->value->value,
            generation: new ProviderGenerationInput(
                system: $snapshot->prompt,
                user: $user,
                schema: $this->schemaCompiler->compile($snapshot->schema),
                purpose: $purpose,
            ),
            spendScopeKey: DocumentSpendScope::forVersion($session->run->documentVersionId)->value,
        );

        $wire = $this->executor->compileGeneration($plan, $session->connection->origin);
        $operation = $session->coordinator->authorize(
            lease: $lease,
            runId: $session->run->id,
            plan: $plan,
            periodId: $session->periodId,
            wire: $wire,
        );

        $gate = app()->make(AnalysisProviderSendGate::class, [
            'context' => app(ExecutionContextFactory::class)->open($lease),
            'runId' => $session->run->id,
            'target' => $session->targetId,
            'profile' => $session->connection->profile,
            'urlPolicy' => $session->connection->urlPolicy,
            'apiKey' => $session->connection->credential(),
        ]);

        $outcome = $this->executor->execute($operation, $wire, $gate);
        if ($outcome instanceof SendClaimResult) {
            $console->error('Запрос отклонён SendGate: '.$outcome->denial?->value);

            return null;
        }

        $call = $session->requests->get($operation->physicalCallId);
        $receipt = $session->receipts->inspect($call);
        if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            $console->error("Провайдер вернул неуспешный receipt ({$call->outcome}).");

            return null;
        }

        $usage = $receipt->assessment->usage;
        if ($usage !== null) {
            $usageTotals['uncached_input'] += $usage->uncachedInput;
            $usageTotals['cached_input'] += $usage->cachedInput;
            $usageTotals['output'] += $usage->output;
            $usageTotals['thinking'] += $usage->thinking;
        }
        $settled = $this->evaluation->settledAmount($operation->reservationId);
        $settledCost = is_string($settled) && is_numeric($settled) ? bcadd($settled, '0', 8) : '0.00000000';

        $decoded = $this->executor->decodeGeneration($receipt);
        $validation = $this->validateLiveOutput($session->validator, $purpose, $session->run->recipe, $range, $session->manifest, $decoded, $window);
        if ($validation !== null && $validation->disposition !== StructuredDisposition::Accepted) {
            $console->error("Ответ модели не прошёл валидацию ({$purpose->value}: {$validation->disposition->value}): ".implode(', ', $validation->errors));

            return null;
        }

        return [
            'operation' => $operation,
            'receipt' => $receipt,
            'decoded' => $decoded,
            'validation' => $validation,
            'settled_cost' => $settledCost,
        ];
    }

    /** @return ?StructuredResult<Data> */
    private function validateLiveOutput(
        StructuredTaskValidator $validator,
        TaskPurpose $purpose,
        AnalysisRecipe $recipe,
        PageRange $range,
        PageSourceManifest $manifest,
        GenerationResponse $decoded,
        ?AnalysisWindowSnapshot $window = null,
    ): ?StructuredResult {
        $snapshot = $recipe->tasks->task($purpose);

        if ($purpose === TaskPurpose::Screening) {
            $screeningTask = app(ScreeningContract::class)->taskForSnapshot($snapshot);

            return $screeningTask === null ? null : $validator->validate(
                $screeningTask,
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }
        if ($purpose === TaskPurpose::Discovery) {
            return $validator->validate(
                new StructuredTask(
                    PageDiscoveryOutput::class,
                    $snapshot->prompt,
                    TaskPurpose::Discovery,
                    new DiscoverySemanticValidator($range),
                    new CanonicalSchema((new JsonSchemaGenerator)->generate(PageDiscoveryOutput::class, canonical: true)),
                ),
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }
        if ($purpose === TaskPurpose::Rows) {
            if ($window === null) {
                throw new \LogicException('Rows validation requires a persisted window snapshot.');
            }

            return $validator->validate(
                WindowExtractionTask::for($window, $range),
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }
        if ($purpose === TaskPurpose::Repair) {
            if ($window !== null) {
                return $validator->validate(
                    WindowExtractionTask::forRepair($window, $range),
                    $decoded->modelJson,
                    $decoded->finishReason,
                    unexpectedContent: $decoded->unexpectedContent,
                );
            }

            return $validator->validate(
                new StructuredTask(
                    PageExtractionOutput::class,
                    $snapshot->prompt,
                    TaskPurpose::Repair,
                    new ExtractionSemanticValidator(
                        expected: $range,
                        estimateOrdinal: 1,
                        sourceAnchors: $manifest->anchorsFor($range),
                        blankPages: $manifest->blankPages,
                        checkPositionTotals: false,
                        arithmetic: $recipe->arithmetic ?? ExtractionSemanticValidator::configuredArithmetic(),
                        allowEmptySubslice: ! ($range->start === 0 && $range->end === $manifest->pageCount),
                        validateTotalParents: $range->start === 0 && $range->end === $manifest->pageCount,
                    ),
                    new CanonicalSchema((new JsonSchemaGenerator)->generate(PageExtractionOutput::class, canonical: true)),
                ),
                $decoded->modelJson,
                $decoded->finishReason,
                unexpectedContent: $decoded->unexpectedContent,
            );
        }

        return null;
    }
}
