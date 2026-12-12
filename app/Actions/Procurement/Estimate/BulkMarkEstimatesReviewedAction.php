<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Actions\Procurement\Ai\ReviewAnalysisAction;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Estimate\Review\EstimateReviewRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class BulkMarkEstimatesReviewedAction
{
    public function __construct(
        private ReviewAnalysisAction $reviewAnalysis,
        private ProcessTransaction $transactions,
        private RunStoreRepository $runs,
        private EstimateReviewRepository $records = new EstimateReviewRepository,
    ) {}

    /**
     * @param  iterable<int|string, Estimate>  $estimates
     * @return array{reviewed: int, skipped: int}
     */
    public function execute(User $actor, iterable $estimates, ProcessUuid $commandId): array
    {
        if (! $actor->hasPermission(AnalysisPermission::Update, panelId: 'admin')) {
            throw new AuthorizationException('Недостаточно прав для подтверждения ручной проверки смет.');
        }

        /** @var list<int> $estimateIds */
        $estimateIds = [];
        foreach ($estimates as $estimate) {
            if ($estimate->exists) {
                $estimateIds[] = $estimate->id;
            }
        }

        $estimateIds = array_values(array_unique($estimateIds));

        /** @var array{reviewed: int, skipped: int} $outcome */
        $outcome = $this->transactions->run(function () use ($estimateIds, $actor, $commandId): array {
            $runId = ProcessUuid::derived('bulk-mark-reviewed:'.$commandId->value);
            $existing = $this->runs->lockCommandSnapshot($runId);
            if ($existing !== null) {
                $decoded = CanonicalJson::decodeAssocObject($existing->string('snapshot'));

                return [
                    'reviewed' => is_numeric($decoded['reviewed'] ?? null) ? (int) $decoded['reviewed'] : 0,
                    'skipped' => is_numeric($decoded['skipped'] ?? null) ? (int) $decoded['skipped'] : 0,
                ];
            }

            $reviewed = 0;
            $skipped = 0;
            /** @var array<int, int> $touchedAnalysisIds */
            $touchedAnalysisIds = [];

            if ($estimateIds !== []) {
                sort($estimateIds);

                // Acquire version and parent analysis locks in the established review order
                // (DocumentVersion -> Analysis -> Estimate) before updating siblings or approving gold.
                $lockedRows = $this->records->lockForReview($estimateIds);

                $lockedMap = $lockedRows->keyBy('id');

                foreach ($estimateIds as $estimateId) {
                    /** @var Estimate|null $locked */
                    $locked = $lockedMap->get($estimateId);
                    if ($locked === null) {
                        $skipped++;

                        continue;
                    }

                    if ($locked->getAttribute('verified_at') === null) {
                        $this->records->verify($locked->id, $actor->id);
                        $reviewed++;
                    } else {
                        $skipped++;
                    }

                    if ($locked->analysis_id !== null) {
                        $touchedAnalysisIds[$locked->analysis_id] = $locked->analysis_id;
                    }
                }

                ksort($touchedAnalysisIds);

                // Only approve parent Analysis when ALL of its estimates are verified (never certifying unselected siblings).
                foreach ($touchedAnalysisIds as $analysisId) {
                    $hasUnverifiedSiblings = $this->records->hasUnverifiedSiblings($analysisId);
                    if ($hasUnverifiedSiblings) {
                        continue;
                    }

                    $analysis = $this->records->lockAnalysis($analysisId);
                    if (
                        $analysis !== null
                        && $analysis->review_status === ReviewStatus::Unreviewed
                    ) {
                        $this->reviewAnalysis->approve($analysis->id, $actor->id);
                    }
                }
            }

            $this->runs->storeRun(
                id: $runId,
                kind: RunKind::Manual,
                triggerKey: 'bulk-mark-reviewed:'.$commandId->value,
                profileId: null,
                configuration: new VersionedPayload(CanonicalJson::encode([
                    'pipeline' => 'bulk_mark_reviewed',
                    'command_id' => $commandId->value,
                    'estimate_ids' => $estimateIds,
                    'reviewed' => $reviewed,
                    'skipped' => $skipped,
                ]), 1),
                requestedBy: $actor->id,
                eventId: ProcessUuid::derived('bulk-mark-reviewed-evt:'.$commandId->value),
                projectionMessageId: ProcessUuid::derived('bulk-mark-reviewed-proj:'.$commandId->value),
            );
            $this->runs->completeCreatedRunLocked(
                runId: $runId,
                eventId: ProcessUuid::derived('bulk-mark-reviewed-close:'.$commandId->value),
                projectionMessageId: ProcessUuid::derived('bulk-mark-reviewed-close-proj:'.$commandId->value),
                actor: ActorKind::Operator,
                actorId: $actor->id,
            );

            return ['reviewed' => $reviewed, 'skipped' => $skipped];
        });

        return $outcome;
    }
}
