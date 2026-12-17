<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisDocumentResultRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Errors\OperationDenied;

/** Pure preview before publication. No provider operation or spend reservation is created here. */
final readonly class AssembledRepairPlanner
{
    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisDocumentResultRepository $documents,
        private AnalysisRequestRepository $requests,
        private AssembledRepairRepository $repairs,
        private AnalysisInputRepository $inputs,
        private AnalysisProviderConnections $connections,
        private ChunkRepository $chunks,
    ) {}

    public function review(PublicationInput $input, PublicationCompleted $result, EstimatePublisher $publisher): PublicationCompleted
    {
        // Неполное извлечение не устраняется арифметическим переспросом.
        $documents = $publisher->materialization($input, null, null);
        if ($input->repairKey !== null) {
            return $result;
        }
        $run = $this->analyses->getRun($input->analysisRunId);
        $track = $this->inputs->analysisTrack($run->id->value);
        if (in_array($track, ReaskPolicy::DETERMINISTIC_TRACKS, true)
            || $this->requests->documentRepairAttempts($run->documentVersionId) !== 0) {
            return $result;
        }
        $primary = $this->requests->settledPrimaryCostUsd($run->documentVersionId);
        if (! is_numeric($primary) || preg_match('/^\d+(?:\.\d{1,8})?$/D', $primary) !== 1 || bccomp($primary, '0', 8) <= 0) {
            return $result;
        }
        foreach ($documents as $document) {
            $verification = $document->verification;
            $notes = $document->header['validation_notes'] ?? null;
            $ordinal = $document->header['ordinal'] ?? null;
            if ($verification === null || $verification->repairTargets === [] || ! is_string($notes) || ! is_int($ordinal)) {
                continue;
            }
            $diagnostics = CanonicalJson::decodeAssocObject($notes);
            if (($diagnostics['reask_reason'] ?? null) !== 'repair_requires_separate_work') {
                continue;
            }
            $fragment = self::singleOwner($diagnostics['repair_target_fragments'] ?? null, count($verification->repairTargets));
            if ($fragment === null) {
                continue;
            }
            $work = $this->repairs->fragment($input, $fragment);
            if ($work === null) {
                continue;
            }
            try {
                if ($work instanceof ExtractionWindowInput) {
                    $run->recipe->tasks->task(TaskPurpose::Repair);
                    $window = $this->analyses->windowFor($work);
                    $range = $window->range;
                    if ($window->estimateOrdinal !== $ordinal || count($this->chunks->forWindow($window)) !== 1) {
                        continue;
                    }
                } else {
                    if ($work->targetStartPage === null || $work->targetEndPage === null
                        || ($work->estimateOrdinal !== null && $work->estimateOrdinal !== $ordinal)) {
                        continue;
                    }
                    // Older completed runs may have already pruned their original slices.
                    $this->documents->originalSlice($work);
                    $range = new PageRange($work->targetStartPage - 1, $work->targetEndPage);
                }
                if ($range instanceof PageRange && ! SectionRepairTarget::allWithin($verification->repairTargets, $range, false)) {
                    continue;
                }
                $context = $this->requests->extractionContext($run->id) ?? $run->recipe->llm;
                $price = $this->connections->for($context)->pricing;
                $settings = new SafeLlmSettings;
                $settings->assertSpendEnabled($price->upperBound);
                if ($price->currency !== 'USD' || $settings->repairLimits()['attempts'] === 0) {
                    return $result;
                }
            } catch (OperationDenied|PublicationBlocked|\InvalidArgumentException) {
                return $result;
            }
            $decision = (new ReaskPolicy)->decide($verification, new ReaskBudgetContext(
                0, $primary, $price->upperBound, $this->requests->cumulativeRepairCostUsd($run->documentVersionId), $track,
            ));
            if (! $decision->shouldReask || $decision->repairPayload === null) {
                continue;
            }

            return new PublicationCompleted($result->runId, $result->recipeHash, $result->generation, $result->digest,
                AssembledRepairRepository::proposal($result, $fragment, $ordinal, $decision->repairPayload));
        }

        return $result;
    }

    public static function singleOwner(mixed $fragments, int $count): ?string
    {
        if (! is_array($fragments) || count($fragments) !== $count || ! array_is_list($fragments)) {
            return null;
        }
        $owner = null;
        foreach ($fragments as $fragment) {
            if (! is_array($fragment) || count($fragment) !== 1 || ! is_string($fragment[0] ?? null)
                || ($owner !== null && $owner !== $fragment[0])) {
                return null;
            }
            $owner = $fragment[0];
        }

        return $owner;
    }
}
