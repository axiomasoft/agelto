<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Pipeline;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Intelligence\Package\SubjectKind;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationContext;
use App\Services\Procurement\Analyzers\TechSpec\Input\AnalysisInputFragmentMetadataReader;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\ManifestHashDriftException;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReviewBuilder;
use App\Services\Procurement\Analyzers\TechSpec\Specification\SpecificationSectionExtractor;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Analyzers\TechSpec\Validation\TechSpecProposalValidator;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Intelligence\Regions\RegionInput;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Screening\TechSpecEligibilityPolicy;
use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Errors\OperationDenied;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use JsonException;
use League\Flysystem\FilesystemException;
use PDOException;
use RuntimeException;
use Spatie\LaravelData\Data;

/**
 * Исполнитель не-оконного извлечения ТЗ (`DocumentExtractionInput`, `document-extraction/1`).
 *
 * Все сетевые и БД-операции `agelto_intel` выполняются строго вне транзакции основной БД `agelto`.
 * При ошибке `agelto_intel` работа переходит в `deferred(dependency_unavailable)` без потери квитанции
 * и без повторного вызова LLM.
 */
final readonly class TechSpecExtractionHandler implements StageHandler
{
    private const int RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisGeneration $generation,
        private AnalysisRepresentation $representation,
        private StructuredCallExecutor $executor,
        private AnalysisSendPolicy $sendPolicy,
        private ProcessClock $clock,
        private IntelSynthesisRepository $syntheses,
        private DocumentActionRepository $documentActions = new DocumentActionRepository,
        private AnalysisInputFragmentMetadataReader $metadataReader = new AnalysisInputFragmentMetadataReader,
        private TechSpecProposalValidator $validator = new TechSpecProposalValidator,
        private TechSpecReviewBuilder $reviewBuilder = new TechSpecReviewBuilder,
        private TechSpecEligibilityPolicy $eligibility = new TechSpecEligibilityPolicy,
        private AnalysisPayloadStore $payloadStore = new AnalysisPayloadStore,
        private SpecificationSectionExtractor $specificationExtractor = new SpecificationSectionExtractor,
        private MixedOfferSectionExtractor $mixedOfferExtractor = new MixedOfferSectionExtractor,
        private DocumentExtractionSchemaValidator $extractionSchemaValidator = new DocumentExtractionSchemaValidator,
    ) {}

    public static function inputHash(AnalysisRunSnapshot $run): ContentHash
    {
        return $run->techSpecProposalInputHash();
    }

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DocumentExtractionInput) {
            throw new \InvalidArgumentException('Document extraction input required for tech spec pipeline.');
        }

        $execution->tick();

        try {
            $run = $this->analyses->getRun($input->analysisRunId);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        if ($run->recipe->hash != $input->recipeHash) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        $rawProgress = $execution->lease()->checkpoint?->stageProgress;
        if ($rawProgress === null || ($rawProgress instanceof ExtractionProgress && $rawProgress == new ExtractionProgress)) {
            $progress = new DocumentExtractionProgress;
        } elseif ($rawProgress instanceof DocumentExtractionProgress) {
            $progress = $rawProgress;
        } else {
            throw new \InvalidArgumentException('Unsupported tech spec extraction progress codec.');
        }

        if ($progress->blockedReason !== null) {
            return new StageBlocked($progress->blockedReason);
        }

        if ($progress->intelSynthesisId !== null && $progress->epochMonth !== null && $progress->payloadSha256 !== null) {
            return $this->completeFromCommittedCandidate($run, $progress);
        }

        try {
            $taskSnapshot = $run->recipe->tasks->task(TaskPurpose::ExtractTechSpecProposal);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        $ownership = $this->resolveOwnership($run);
        if ($ownership === null) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        $metadata = $this->metadataReader->read($run->documentVersionId, $run->representationId);
        if ($metadata === null) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }
        $regional = str_starts_with($run->requestedReason, 'ir-region:');
        if ($metadata->contentHash !== $run->representationHash->hex || (! $regional && ($metadata->kind !== RepresentationKind::Text->value
            || $metadata->sizeBytes === null
            || $metadata->sizeBytes <= 0
            || $metadata->sizeBytes > $this->eligibility->maxTextBytes()))) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        try {
            $text = $regional
                ? app(RegionInput::class)->text($run->id->value)
                : $this->representation->text($run, $execution);
            if ($text === null) {
                return new StageBlocked(BlockedReason::ExtractionIncomplete);
            }
        } catch (DependencyUnavailable) {
            return $this->deferred(DeferralReason::StorageUnavailable);
        } catch (\InvalidArgumentException|OperationDenied) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        if (strlen($text) > $this->eligibility->maxTextBytes()) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        try {
            $manifest = $regional
                ? FragmentManifest::fromRegion($ownership['subject_ref'], $run->documentVersionId, $run->representationId,
                    $text, substr($run->requestedReason, strlen('ir-region:')))
                : FragmentManifest::fromMetadata($ownership['subject_ref'], $metadata, $text);
        } catch (ManifestHashDriftException|\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        $noopValidator = new class implements SemanticValidator
        {
            public function errors(object $data): array
            {
                return [];
            }
        };

        /** @var StructuredTask<Data> $task */
        $task = new StructuredTask(
            responseType: Data::class,
            prompt: $taskSnapshot->prompt,
            purpose: TaskPurpose::ExtractTechSpecProposal,
            validator: $noopValidator,
            schema: $taskSnapshot->schema,
        );

        try {
            $receipt = $this->generation->techSpecProposalReceipt(
                run: $run,
                manifest: $manifest->generationFields(),
                ordinal: $progress->reaskOrdinal,
                task: $task,
                context: $execution,
            );
        } catch (AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (DependencyUnavailable) {
            return $this->deferred(DeferralReason::StorageUnavailable);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        $physicalCallId = new ProcessUuid($receipt->call->authorization->physicalCallId);
        $inputHash = self::inputHash($run);

        try {
            $decoded = $this->executor->decodeGeneration($receipt);
        } catch (JsonException) {
            return $this->rejectResponse($inputHash, $physicalCallId, $receipt, $progress->reaskOrdinal, BlockedReason::AiResponseInvalid);
        }

        $responseTruncated = in_array(strtoupper($decoded->finishReason), ['MAX_TOKENS', 'LENGTH'], true);
        $validated = $this->validator->validate(
            rawProposal: $decoded->modelJson,
            manifest: $manifest,
            context: new ProposalValidationContext(
                expectedRepresentationId: $run->representationId,
                expectedDocumentVersionId: $run->documentVersionId,
                expectedSubject: $ownership['subject_ref'],
                currentContentHash: $manifest->contentHash,
                responseTruncated: $responseTruncated,
            ),
        );

        if (! $validated->valid) {
            foreach ($validated->errors as $error) {
                if ($error->code === ProposalErrorCode::InputChanged) {
                    return new StagePartial(
                        new DocumentExtractionProgress(
                            inputHash: $inputHash,
                            receiptId: $physicalCallId,
                            reaskOrdinal: $progress->reaskOrdinal,
                            blockedReason: BlockedReason::ExtractionIncomplete,
                            physicalCallId: $physicalCallId,
                            receipt: $receipt,
                        ),
                        new MissingParts(['tech_spec_input_changed']),
                    );
                }
            }

            return $this->rejectResponse($inputHash, $physicalCallId, $receipt, $progress->reaskOrdinal, BlockedReason::AiResponseInvalid);
        }

        $review = $this->reviewBuilder->build($validated, $manifest);
        $fragmentIds = array_map(static fn ($part): string => $part->id, $manifest->parts);
        $fragmentSpan = [
            'representation_id' => $run->representationId,
            'fragment_count' => count($fragmentIds),
            'first_fragment_id' => $fragmentIds[0] ?? null,
            'last_fragment_id' => $fragmentIds !== [] ? $fragmentIds[count($fragmentIds) - 1] : null,
        ];

        $promptVersion = TechSpecPromptStep::ExtractionProposalV2->value.'@'.$taskSnapshot->prompt->version;
        $sections = [
            [
                'role' => SectionRoleCode::TechSpec->key(),
                'fragment_span' => $fragmentSpan,
                'schema' => TechSpecReview::SCHEMA_VERSION,
                'status' => SectionStatusCode::Accepted->key(),
                'null_reason' => null,
                'payload' => $review->toArray(),
                'prompt_version' => $promptVersion,
                'span_hash' => ContentHash::of(CanonicalJson::encode($fragmentSpan))->hex,
                'claims_count' => count($review->activeClaims),
                'issues_count' => count($validated->issues),
            ],
        ];

        $specificationSection = $this->specificationExtractor->extract(
            validated: $validated,
            review: $review,
            manifest: $manifest,
            promptVersion: $promptVersion,
        );
        if ($specificationSection !== null) {
            $sections[] = $specificationSection;
        }

        $offerExtraction = $this->mixedOfferExtractor->extractWithDiagnostics(
            manifest: $manifest,
            promptVersion: $promptVersion,
            validated: $validated,
            review: $review,
        );
        foreach ($offerExtraction['sections'] as $offerSection) {
            $sections[] = $offerSection;
        }

        $effectivePiiState = PiiStateCode::fromKey($validated->piiState->value);
        if ($offerExtraction['pii_state'] === PiiStateCode::Redacted) {
            $effectivePiiState = PiiStateCode::Redacted;
        }

        $envelope = new DocumentExtractionEnvelope(
            sections: $sections,
            coverage: $manifest->coverage->toArray(),
            sourceObservedAt: $regional ? $ownership['observed_at'] : gmdate('Y-m-d\TH:i:s\Z'),
        );

        $envelopeValidation = $this->extractionSchemaValidator->validateEnvelopeArray($envelope->toArray());
        if (! $envelopeValidation->valid) {
            return $this->rejectResponse($inputHash, $physicalCallId, $receipt, $progress->reaskOrdinal, BlockedReason::AiResponseInvalid);
        }

        try {
            $candidate = $this->syntheses->upsertCandidate(
                epochMonth: $ownership['epoch_month'],
                subjectKind: $ownership['subject_kind_code'],
                subjectId: $ownership['subject_id'],
                procurementId: $ownership['procurement_id'],
                lotId: null,
                documentId: $ownership['document_id'],
                documentVersionId: $run->documentVersionId,
                contentSha256: $run->representationHash,
                analysisRunId: $run->id,
                recipeHash: $run->recipe->hash,
                envelope: $envelope,
                piiState: $effectivePiiState,
                redactorVersion: $validated->redactorVersion,
                step: AnalysisStep::Extraction,
            );
        } catch (QueryException|PDOException|FilesystemException|PayloadIntegrityException|RuntimeException) {
            // Квитанция LLM остаётся непотреблённой в ReceiptStore: после восстановления agelto_intel
            // GenerationReceiptRecovery восстановит её без повторного вызова LLM.
            return $this->deferred(DeferralReason::DependencyUnavailable);
        }

        return new StagePartial(
            new DocumentExtractionProgress(
                inputHash: $inputHash,
                receiptId: $physicalCallId,
                reaskOrdinal: $progress->reaskOrdinal,
                blockedReason: null,
                intelSynthesisId: $candidate['synthesis_id'],
                epochMonth: $candidate['epoch_month'],
                payloadSha256: new ContentHash($candidate['payload']->sha256),
                physicalCallId: $physicalCallId,
                receipt: $receipt,
            ),
            new MissingParts(['tech_spec_finalization']),
        );
    }

    private function rejectResponse(
        ContentHash $inputHash,
        ProcessUuid $physicalCallId,
        VerifiedReceipt $receipt,
        int $currentOrdinal,
        BlockedReason $blockedReason,
    ): StagePartial {
        if ($currentOrdinal < DocumentExtractionProgress::MAX_REASK_ORDINAL) {
            return new StagePartial(
                new DocumentExtractionProgress(
                    inputHash: $inputHash,
                    receiptId: $physicalCallId,
                    reaskOrdinal: $currentOrdinal + 1,
                    blockedReason: null,
                    physicalCallId: $physicalCallId,
                    receipt: $receipt,
                ),
                new MissingParts(['tech_spec_reask']),
            );
        }

        return new StagePartial(
            new DocumentExtractionProgress(
                inputHash: $inputHash,
                receiptId: $physicalCallId,
                reaskOrdinal: $currentOrdinal,
                blockedReason: $blockedReason,
                physicalCallId: $physicalCallId,
                receipt: $receipt,
            ),
            new MissingParts(['tech_spec_blocked']),
        );
    }

    private function completeFromCommittedCandidate(
        AnalysisRunSnapshot $run,
        DocumentExtractionProgress $progress,
    ): StageOutcome {
        if ($this->metadataReader->read($run->documentVersionId, $run->representationId) === null) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        $candidate = null;
        try {
            $candidate = $this->syntheses->findCandidateForRun(
                documentVersionId: $run->documentVersionId,
                analysisRunId: $run->id,
                preferredEpochMonth: $progress->epochMonth,
            );
            if ($candidate === null
                || $progress->payloadSha256 === null
                || $candidate['payload_sha256']->hex !== $progress->payloadSha256->hex
                || $candidate['sections_summary'] === []) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            $payload = $this->payloadStore->get(new StoredPayloadRef(
                storage: $candidate['payload_storage'],
                inlinePayload: $candidate['payload_inline'],
                disk: $candidate['payload_disk'],
                ref: $candidate['payload_ref'],
                byteOffset: $candidate['payload_byte_offset'],
                byteLength: $candidate['payload_byte_length'],
                sha256: $candidate['payload_sha256']->hex,
                bytes: $candidate['payload_bytes'],
            ));

            $envelope = DocumentExtractionEnvelope::fromArray($payload);
            if ($envelope->sections === [] || ! $this->extractionSchemaValidator->validateEnvelopeArray($envelope->toArray())->valid) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            return new StageSucceeded($envelope);
        } catch (PayloadIntegrityException) {
            if ($candidate !== null && $candidate['payload_storage'] === PayloadStorageCode::Inline) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            return $this->deferred(DeferralReason::DependencyUnavailable);
        } catch (QueryException|PDOException|FilesystemException|RuntimeException) {
            return $this->deferred(DeferralReason::DependencyUnavailable);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        }
    }

    /**
     * @return array{
     *     document_id: int,
     *     procurement_id: ?int,
     *     subject_ref: SubjectRef,
     *     subject_kind_code: SubjectKindCode,
     *     subject_id: int,
     *     observed_at: string,
     *     epoch_month: string
     * }|null
     */
    private function resolveOwnership(AnalysisRunSnapshot $run): ?array
    {
        $version = $this->documentActions->versionWithDocument($run->documentVersionId);
        $document = $version?->document;
        if ($document === null) {
            return null;
        }

        $version->loadMissing('document.procurement');
        $procurement = $document->procurement;
        $procurementId = $document->procurement_id !== null ? (int) $document->procurement_id : null;
        $documentId = (int) $document->id;

        if ($procurementId !== null && $procurementId > 0) {
            $subjectRef = SubjectRef::procurement($procurementId);
            $subjectKindCode = SubjectKindCode::Procurement;
            $subjectId = $procurementId;
        } else {
            $subjectRef = new SubjectRef(SubjectKind::WorkspaceProject, $documentId);
            $subjectKindCode = SubjectKindCode::WorkspaceProject;
            $subjectId = $documentId;
        }

        $sourceDate = $procurement?->getAttribute('published_at')
            ?? $procurement?->getAttribute('created_at')
            ?? $document->getAttribute('created_at');

        $epochMonth = ($sourceDate instanceof DateTimeInterface || is_string($sourceDate))
            ? CarbonImmutable::parse($sourceDate, 'UTC')->utc()->startOfMonth()->format('Y-m-d')
            : CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');

        return [
            'document_id' => $documentId,
            'procurement_id' => $procurementId,
            'subject_ref' => $subjectRef,
            'subject_kind_code' => $subjectKindCode,
            'subject_id' => $subjectId,
            'observed_at' => $version->downloaded_at->toImmutable()->utc()->format('Y-m-d\TH:i:s\Z'),
            'epoch_month' => $epochMonth,
        ];
    }

    private function deferred(DeferralReason $reason): StageDeferred
    {
        return new StageDeferred(
            $reason,
            new RetryAt($this->clock->dbNow()->value->modify('+'.self::RETRY_DELAY_SECONDS.' seconds')),
        );
    }
}
