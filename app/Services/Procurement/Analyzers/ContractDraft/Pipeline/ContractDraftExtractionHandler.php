<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Pipeline;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Intelligence\Package\SubjectKind;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftPromptStep;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\ContractDraft\Validation\ContractDraftProposalValidator;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationContext;
use App\Services\Procurement\Analyzers\TechSpec\Input\AnalysisInputFragmentMetadataReader;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\ManifestHashDriftException;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Intelligence\Regions\RegionInput;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use Carbon\CarbonImmutable;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Errors\OperationDenied;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use PDOException;
use RuntimeException;

/**
 * Исполнитель не-оконного извлечения проекта договора (`contract_draft`, `section_role_id = 4`)
 * и секции графика (`schedule`, `section_role_id = 5`) в `agelto_intel` (`document-extraction/1`, 05.2b).
 *
 * Все операции с `agelto_intel` выполняются строго вне транзакции основной БД `agelto`.
 * При недоступности `agelto_intel` возвращает `StageDeferred(DeferralReason::DependencyUnavailable)`.
 */
final readonly class ContractDraftExtractionHandler implements StageHandler
{
    private const int RETRY_DELAY_SECONDS = 30;

    private const int MAX_TEXT_BYTES = 262_144;

    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisRepresentation $representation,
        private ProcessClock $clock,
        private IntelSynthesisRepository $syntheses,
        private DocumentActionRepository $documentActions = new DocumentActionRepository,
        private AnalysisInputFragmentMetadataReader $metadataReader = new AnalysisInputFragmentMetadataReader,
        private ContractDraftDeterministicExtractor $extractor = new ContractDraftDeterministicExtractor,
        private ContractDraftProposalValidator $validator = new ContractDraftProposalValidator,
        private ContractDraftEnvelopeBuilder $envelopeBuilder = new ContractDraftEnvelopeBuilder,
        private DocumentExtractionSchemaValidator $extractionSchemaValidator = new DocumentExtractionSchemaValidator,
    ) {}

    public static function inputHash(AnalysisRunSnapshot $run): ContentHash
    {
        return new ContentHash(CanonicalJson::hash([
            'version' => 1,
            'task_purpose' => TaskPurpose::ExtractContractDraft->value,
            'run_id' => $run->id->value,
            'document_version_id' => $run->documentVersionId,
            'representation_hash' => $run->representationHash->hex,
            'recipe_hash' => $run->recipe->hash->hex,
        ]));
    }

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DocumentExtractionInput) {
            throw new InvalidArgumentException('Document extraction input required for contract draft pipeline.');
        }

        $execution->tick();

        try {
            $run = $this->analyses->getRun($input->analysisRunId);
        } catch (InvalidArgumentException) {
            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        if ($run->recipe->hash != $input->recipeHash) {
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
            || $metadata->sizeBytes > self::MAX_TEXT_BYTES))) {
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
        } catch (InvalidArgumentException|OperationDenied) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        if (strlen($text) > self::MAX_TEXT_BYTES) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        try {
            $manifest = $regional
                ? FragmentManifest::fromRegion($ownership['subject_ref'], $run->documentVersionId, $run->representationId,
                    $text, substr($run->requestedReason, strlen('ir-region:')))
                : FragmentManifest::fromMetadata($ownership['subject_ref'], $metadata, $text);
        } catch (ManifestHashDriftException|InvalidArgumentException) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        try {
            $rawProposal = $this->extractor->extract($manifest);
        } catch (\OverflowException) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }
        $validated = $this->validator->validate(
            rawProposal: $rawProposal,
            manifest: $manifest,
            context: new ProposalValidationContext(
                expectedRepresentationId: $run->representationId,
                expectedDocumentVersionId: $run->documentVersionId,
                expectedSubject: $ownership['subject_ref'],
                currentContentHash: $manifest->contentHash,
            ),
        );

        if (! $validated->valid) {
            return new StageBlocked(BlockedReason::AiResponseInvalid);
        }

        $promptVersion = $this->resolvePromptVersion($run);
        $envelope = $this->envelopeBuilder->build(
            validated: $validated,
            manifest: $manifest,
            promptVersion: $promptVersion,
            sourceObservedAt: $regional ? $ownership['observed_at'] : null,
        );

        $envelopeValidation = $this->extractionSchemaValidator->validateEnvelopeArray($envelope->toArray());
        if (! $envelopeValidation->valid) {
            return new StageBlocked(BlockedReason::AiResponseInvalid);
        }

        try {
            $this->syntheses->upsertCandidate(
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
                piiState: PiiStateCode::fromKey($validated->piiState->value),
                redactorVersion: $validated->redactorVersion,
                step: AnalysisStep::Extraction,
            );
        } catch (QueryException|PDOException|FilesystemException|PayloadIntegrityException|RuntimeException) {
            return $this->deferred(DeferralReason::DependencyUnavailable);
        }

        return new StageSucceeded($envelope);
    }

    private function resolvePromptVersion(AnalysisRunSnapshot $run): string
    {
        try {
            $taskSnapshot = $run->recipe->tasks->task(TaskPurpose::ExtractContractDraft);

            return ContractDraftPromptStep::ExtractionContractDraft->value.'@'.$taskSnapshot->prompt->version;
        } catch (InvalidArgumentException) {
            return ContractDraftPromptStep::ExtractionContractDraft->value.'@1';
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
