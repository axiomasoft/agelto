<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Prepare\Archive\MultiVolumeArchiveGroup;
use App\Services\Procurement\Process\Contracts\PublicationLocks;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StagePublicationRepository;
use Illuminate\Support\Facades\DB;

/** DB-only writer, invoked only after WorkFinalizer has fenced ownership and current input/head. */
final readonly class DownloadFinalizer implements StagePublicationPreparation, StagePublicationRepository
{
    public function __construct(
        private DocumentVersionRepository $versions,
        private DownloadPolicy $policy,
        private DocumentWorkRepository $documentWorks,
        private ?PackageMembershipEventRepository $membershipEvents = null,
    ) {}

    public function preparePublication(ValidatedStageResult $result): void
    {
        $this->documentWorks->resolvePreparationRecipe();
    }

    public function publicationLocks(WorkInput $input, ValidatedStageResult $result): PublicationLocks
    {
        if (! $input instanceof DownloadInput || ! $result instanceof DownloadResult || $input->documentId !== $result->head->documentId) {
            throw new \InvalidArgumentException('Download result binding mismatch.');
        }

        return new DownloadCapacityLocks([$result->artifact->reservation->domainId]);
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        if (! $input instanceof DownloadInput || ! $progress instanceof DownloadProgress) {
            throw new \InvalidArgumentException('Download progress required.');
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Fenced download publication');
        if (! $input instanceof DownloadInput || ! $result instanceof DownloadResult
            || $result->head->documentId !== $input->documentId || $result->head->generation !== $input->expectedDocumentHeadGeneration) {
            throw new \InvalidArgumentException('Download input/result mismatch.');
        }
        $owner = $result->artifact->reservation;
        $work = $owner->workId === null || $owner->attemptId === null ? null : LedgerRow::one("SELECT id, intent_id FROM prc_process_work
            WHERE id=? AND document_id=? AND state='".WorkState::Running->value."' AND generation=? AND owner_token=?
              AND (intent_id=? OR (work_identity->'manual_retry'->>'intent_id' = intent_id::text AND work_identity->'input'->>'acquisition_intent_id' = ?))",
            [$owner->workId->value, $input->documentId, $owner->generation, $owner->ownerToken->value, $input->acquisitionIntentId->value, $input->acquisitionIntentId->value]);
        if ($work === null || ($activeIntentId = $work->nullableString('intent_id')) === null) {
            throw new \LogicException('Download artifact belongs to another execution owner.');
        }
        if ($result->preCataloguedBlob !== null) {
            $blob = $result->preCataloguedBlob;
            if (
                $blob->domainId->value !== $owner->domainId->value
                || $blob->hash->hex !== $result->artifact->hash->hex
                || $blob->sizeBytes !== $result->artifact->sizeBytes
            ) {
                throw new \InvalidArgumentException('Pre-catalogued download blob mismatch.');
            }
            $revisionOutcome = $this->versions->observeBlobLockedWithDelta($result->head, $blob, $result->metadata);
            $revision = $revisionOutcome->revision;
            app(AgeltoBrowseHubTasks::class)->markConsumedLocked($owner->workId->value, $blob->id->value);
        } else {
            $revisionOutcome = $this->versions->observeLockedWithDelta($result->head, $result->artifact, $result->metadata);
            $revision = $revisionOutcome->revision;
        }
        $intentActive = IntentState::Active->value;
        $subjectDocuments = SubjectKind::Document->value;
        $stageDownload = StageCode::Download->value;
        $intentTerminal = IntentState::Terminal->value;
        if (DB::update("UPDATE prc_operation_intents SET state='{$intentTerminal}',next_due_at=clock_timestamp()+(? * interval '1 second')
            WHERE id=? AND stage='{$stageDownload}' AND subject_kind='{$subjectDocuments}' AND subject_id=? AND state='{$intentActive}'
            AND expected_head_generation=? AND access_policy_hash=decode(?,'hex')", [$this->policy->revalidationSeconds,
            $activeIntentId, (string) $input->documentId, $input->expectedDocumentHeadGeneration, $input->accessPolicyHash->hex]) !== 1) {
            throw new \LogicException('Download acquisition intent fence failed.');
        }
        DB::update("UPDATE prc_documents SET next_revalidation_due_at=clock_timestamp()+(? * interval '1 second') WHERE id=?",
            [$this->policy->revalidationSeconds, $input->documentId]);

        $platform = LedgerRow::one('SELECT platform_id, procurement_id, parent_document_id FROM prc_documents WHERE id=?', [$input->documentId])
            ?? throw new \LogicException('Missing document platform.');
        $this->documentWorks->prepareLocked($revision->id, $revision->head->generation, $platform->int('platform_id'));

        $this->wakeMultiVolumePrimaryIfCompleteLocked(
            procurementId: $platform->nullableInt('procurement_id'),
            parentDocumentId: $platform->nullableInt('parent_document_id'),
            filename: $result->metadata->filename,
        );

        if ($revisionOutcome->membershipEvents !== []) {
            ($this->membershipEvents ?? app(PackageMembershipEventRepository::class))
                ->scheduleAfterCommit($revisionOutcome->membershipEvents);
        }

        return [];
    }

    /**
     * Atomically wakes the primary volume's deferred prepare work at most once
     * when all discovered sibling volumes of a multi-volume group are downloaded.
     */
    private function wakeMultiVolumePrimaryIfCompleteLocked(?int $procurementId, ?int $parentDocumentId, string $filename): void
    {
        if ($procurementId === null) {
            return;
        }
        $parsed = MultiVolumeArchiveGroup::parse($filename);
        if ($parsed === null) {
            return;
        }
        $siblings = app(PrepareSourceRepository::class)->findMultiVolumeSiblings($procurementId, $parentDocumentId, $parsed->groupKey);
        if (count($siblings) < 2) {
            return;
        }
        $evaluation = MultiVolumeArchiveGroup::evaluateCompleteness($parsed->scheme, $siblings);
        if ($evaluation['status'] !== 'complete' || $evaluation['primary'] === null) {
            return;
        }
        $primaryVersionId = $evaluation['primary']['version_id'];
        if (! is_int($primaryVersionId)) {
            return;
        }

        // Row-locked conditional update ensures concurrent completions wake the deferred work at most once.
        DB::update(
            "UPDATE prc_process_work
             SET due_at = clock_timestamp(), updated_at = clock_timestamp()
             WHERE stage = 'prepare'
               AND document_version_id = ?
               AND state = 'deferred'
               AND reason_code = 'waiting_reference'
               AND due_at > clock_timestamp()",
            [$primaryVersionId],
        );

        foreach ($evaluation['ordered'] as $vol) {
            if (! $vol['is_primary'] && is_int($vol['version_id'])) {
                DB::update(
                    "UPDATE prc_process_work
                     SET due_at = clock_timestamp(), updated_at = clock_timestamp()
                     WHERE stage = 'prepare'
                       AND document_version_id = ?
                       AND state = 'deferred'
                       AND reason_code = 'waiting_reference'
                       AND due_at > clock_timestamp()",
                    [$vol['version_id']],
                );
            }
        }
    }

    public function afterSuccessors(WorkInput $input, WorkId $workId, ProcessUuid $eventId, ProcessUuid $projectionId): void {}
}
