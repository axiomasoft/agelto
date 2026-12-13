<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Repair;

use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\ReaskDecision;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AssembledRepairGuard;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;

/** Проверка предложения до записи. Сборка и арифметика одинаковы для первичного окна и отдельной ревизии. */
final readonly class WindowRepairPlanner
{
    public function __construct(
        private AnalysisPlanRepository $plans,
        private ChunkRepository $chunks,
        private ChunkStitcher $stitcher,
        private VerificationContextBuilder $contexts,
        private EstimateArithmeticVerifier $verifier,
        private AnalysisInputRepository $inputs,
        private AnalysisGeneration $generation,
        private ReaskPolicy $policy,
    ) {}

    public function evaluate(
        AnalysisWindowSnapshot $window,
        PageRange|RowRange $range,
        PageExtractionOutput|PageExtractionOutputV2|ExtractionOutput|ExtractionOutputV2 $data,
        RepairBudget $budget,
        ExecutionContext $execution,
    ): ?ReaskDecision {
        try {
            $window->run->recipe->tasks->task(TaskPurpose::Repair);
            // У многооконной сметы все фрагменты проверяет единый обработчик публикации.
            $plan = $this->plans->planForWindow($window, singleOnly: true);
        } catch (PublicationBlocked|\InvalidArgumentException) {
            return null;
        }
        if ($plan === null) {
            return null;
        }

        $chunks = $this->chunks->forWindow($window);
        if ($data->rows === [] && ! $this->hasAnyRows($chunks)) {
            return null;
        }
        $bytes = CanonicalJson::encode($data->toArray());
        $chunks[] = new ValidatedChunk(
            ProcessUuid::derived('analysis-chunk-verify:'.$window->run->id->value.':'.$window->windowKey.':'.$window->subrangeKey($range)->hex.':'.$budget->attempts),
            $window, $range, 0,
            new ArtifactRef('local', 'pending', ContentHash::of($bytes)),
            new StructuredResult(StructuredDisposition::Accepted, $data),
        );
        $verification = $this->verify($plan, $chunks);
        if ($verification->diagnostics === [] && $verification->repairTargets === [] && ! $verification->hasMonetaryDiscrepancy()) {
            return null;
        }
        $track = $this->inputs->analysisTrack($window->run->id->value);
        $upperBound = null;
        if ($verification->repairTargets !== [] && $budget->attempts === 0 && ! in_array($track, ReaskPolicy::DETERMINISTIC_TRACKS, true)) {
            $upperBound = $this->generation->prepareRepairUpperBound(
                window: $window,
                range: $range,
                repairOrdinal: 1,
                task: WindowExtractionTask::forRepair($window, $range),
                context: $execution,
                repairPayload: [
                    'mode' => 'extraction:repair',
                    'targets' => array_map(static fn (SectionRepairTarget $t): array => $t->toArray(), $verification->repairTargets),
                ],
            );
        }

        $decision = $this->policy->decide($verification, $budget->context($upperBound, $track));
        if ($decision->shouldReask && $range instanceof PageRange && ! SectionRepairTarget::allWithin($decision->targets, $range, count($chunks) === 1)) {
            return new ReaskDecision(false, 'reask_target_outside_range', $decision->targets);
        }

        return $decision;
    }

    /**
     * @param  StructuredResult<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>  $result
     * @param  array<string,mixed>  $payload
     */
    public function validRevision(AnalysisWindowSnapshot $window, string $base, StructuredResult $result, array $payload, ExecutionContext $execution): bool
    {
        if ($result->data === null) {
            return false;
        }
        try {
            $bytes = CanonicalJson::encode($result->data->toArray());
            if (! AssembledRepairGuard::preservesOutsidePages($base, $bytes, $payload, $window->sourceAnchors, $window->range instanceof RowRange)) {
                return false;
            }
            $plan = $this->plans->planForWindow($window);
            if ($plan === null) {
                return false;
            }
            $chunks = [];
            foreach ($plan->windows as $sibling) {
                $execution->tick();
                if ($sibling->id == $window->id) {
                    $chunks[] = new ValidatedChunk(ProcessUuid::derived('revision:'.$window->id->value), $window,
                        $window->range, 0, new ArtifactRef('local', 'pending', ContentHash::of($bytes)), $result);
                } else {
                    array_push($chunks, ...$this->chunks->forWindow($sibling));
                }
            }

            return ! $this->verify($plan, $chunks)->hasMonetaryDiscrepancy();
        } catch (PublicationBlocked|\InvalidArgumentException|\JsonException) {
            return false;
        }
    }

    /** @param list<ValidatedChunk> $chunks */
    private function verify(AnalysisWindowPlan $plan, array $chunks): VerificationResult
    {
        $estimate = VerifiableEstimate::fromStitched($this->stitcher->stitch($plan, $chunks));
        $context = $this->contexts->buildForDocumentVersion(
            documentVersionId: $plan->run->documentVersionId,
            arithmetic: $plan->run->recipe->arithmetic,
            currentEstimateType: $estimate->passport->estimateType,
            currentPeriodStart: $estimate->passport->periodStart,
        );

        return $this->verifier->verify($estimate, $context);
    }

    /** @param list<ValidatedChunk> $chunks */
    private function hasAnyRows(array $chunks): bool
    {
        foreach ($chunks as $chunk) {
            $decoded = json_decode($chunk->canonicalRows, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded) && is_array($decoded['rows'] ?? null) && $decoded['rows'] !== []) {
                return true;
            }
        }

        return false;
    }
}
