<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Pipeline;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\TechSpec\Input\AnalysisInputFragmentMetadataReader;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use Carbon\CarbonImmutable;
use ControLlm\Errors\OperationDenied;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use PDOException;
use RuntimeException;

/**
 * Исполнитель стадии `publication` для ТЗ: проверяет наличие живого представления и целостность
 * кандидата в `agelto_intel` вне транзакции основной БД и возвращает `PublicationCompleted`
 * для активации и записи лёгкой квитанции `intel-pointer/1` через `IntelPublicationRepository`.
 */
final readonly class TechSpecPublicationHandler implements StageHandler
{
    private const int RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private AnalysisRepository $analyses,
        private IntelSynthesisRepository $syntheses,
        private ProcessClock $clock,
        private DocumentActionRepository $documentActions = new DocumentActionRepository,
        private AnalysisInputFragmentMetadataReader $metadataReader = new AnalysisInputFragmentMetadataReader,
        private ?AnalysisRepresentation $representation = null,
        private AnalysisPayloadStore $payloadStore = new AnalysisPayloadStore,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof PublicationInput) {
            throw new InvalidArgumentException('Publication input required for tech spec pipeline.');
        }

        $execution->tick();

        try {
            $run = $this->analyses->getRun($input->analysisRunId);
        } catch (InvalidArgumentException) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        }

        if ($run->recipe->hash != $input->recipeHash || $run->generation !== $input->resultGeneration) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        }

        // Проверяем, что исходное представление не было помечено/удалено в БД и доступно в хранилище.
        if ($this->metadataReader->read($run->documentVersionId, $run->representationId) === null) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        try {
            // Для дочернего прогона IntelPublicationRepository заново сверяет адреса с IR.
            if ($run->runRole !== AnalysisRunRole::Candidate || ! str_starts_with($run->requestedReason, 'ir-region:')) {
                ($this->representation ?? app(AnalysisRepresentation::class))->text($run, $execution);
            }
        } catch (DependencyUnavailable) {
            return $this->deferred(DeferralReason::StorageUnavailable);
        } catch (InvalidArgumentException|OperationDenied) {
            return new StageBlocked(BlockedReason::ExtractionIncomplete);
        }

        $preferredEpochMonth = $this->resolvePreferredEpochMonth($run->documentVersionId);
        $candidate = null;

        try {
            $candidate = $this->syntheses->findCandidateForRun(
                documentVersionId: $run->documentVersionId,
                analysisRunId: $run->id,
                preferredEpochMonth: $preferredEpochMonth,
            );
            if ($candidate === null || $candidate['sections_summary'] === []) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            if ($candidate['payload_storage'] === PayloadStorageCode::Inline) {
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
                if ($envelope->sections === []) {
                    return new StageBlocked(BlockedReason::ChunkConflict);
                }
            } else {
                $this->syntheses->verifyExternalPayload($candidate);
            }
        } catch (PayloadIntegrityException) {
            if ($candidate !== null && $candidate['payload_storage'] === PayloadStorageCode::Inline) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            return $this->deferred(DeferralReason::DependencyUnavailable);
        } catch (InvalidArgumentException) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        } catch (QueryException|PDOException|FilesystemException|RuntimeException) {
            return $this->deferred(DeferralReason::DependencyUnavailable);
        }

        return new StageSucceeded(new PublicationCompleted(
            runId: $run->id,
            recipeHash: $run->recipe->hash,
            generation: $run->generation,
            digest: $candidate['payload_sha256'],
        ));
    }

    private function deferred(DeferralReason $reason): StageDeferred
    {
        return new StageDeferred(
            $reason,
            new RetryAt($this->clock->dbNow()->value->modify('+'.self::RETRY_DELAY_SECONDS.' seconds')),
        );
    }

    private function resolvePreferredEpochMonth(int $documentVersionId): ?string
    {
        $version = $this->documentActions->versionWithDocument($documentVersionId);
        $document = $version?->document;
        if ($document === null) {
            return null;
        }

        $version->loadMissing('document.procurement');
        $procurement = $document->procurement;
        $sourceDate = $procurement?->getAttribute('published_at')
            ?? $procurement?->getAttribute('created_at')
            ?? $document->getAttribute('created_at');

        if (! $sourceDate instanceof DateTimeInterface && ! is_string($sourceDate)) {
            return null;
        }

        return CarbonImmutable::parse($sourceDate, 'UTC')->utc()->startOfMonth()->format('Y-m-d');
    }
}
