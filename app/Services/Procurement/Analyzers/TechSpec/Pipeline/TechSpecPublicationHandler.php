<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Pipeline;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use League\Flysystem\FilesystemException;
use PDOException;
use RuntimeException;

/**
 * Исполнитель стадии `publication` для ТЗ: проверяет наличие и целостность кандидата
 * в `agelto_intel` вне транзакции основной БД и возвращает `PublicationCompleted`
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
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof PublicationInput) {
            throw new \InvalidArgumentException('Publication input required for tech spec pipeline.');
        }

        $execution->tick();

        try {
            $run = $this->analyses->getRun($input->analysisRunId);
        } catch (\InvalidArgumentException) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        }

        if ($run->recipe->hash != $input->recipeHash || $run->generation !== $input->resultGeneration) {
            return new StageBlocked(BlockedReason::ChunkConflict);
        }

        $preferredEpochMonth = $this->resolvePreferredEpochMonth($run->documentVersionId);

        try {
            $candidate = $this->syntheses->findCandidateForRun(
                documentVersionId: $run->documentVersionId,
                analysisRunId: $run->id,
                preferredEpochMonth: $preferredEpochMonth,
            );
            if ($candidate === null) {
                return new StageBlocked(BlockedReason::ChunkConflict);
            }

            $this->syntheses->verifyExternalPayload($candidate);
        } catch (QueryException|PDOException|FilesystemException|PayloadIntegrityException|RuntimeException) {
            return new StageDeferred(
                DeferralReason::DependencyUnavailable,
                new RetryAt($this->clock->dbNow()->value->modify('+'.self::RETRY_DELAY_SECONDS.' seconds')),
            );
        }

        return new StageSucceeded(new PublicationCompleted(
            runId: $run->id,
            recipeHash: $run->recipe->hash,
            generation: $run->generation,
            digest: $candidate['payload_sha256'],
        ));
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
