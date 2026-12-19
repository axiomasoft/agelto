<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\StorageDomainRef;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\StorageDomainKey;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Work\AdmissionRepository;
use App\Repositories\Procurement\Process\Work\WorkFinalizationRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Str;

final readonly class CliAnalysisStorage
{
    public function __construct(
        private EvaluationRepository $evaluation,
    ) {}

    public function ensureCliProcessAuthority(): void
    {
        $registry = app(StageRegistry::class);
        if ($registry->handlerVersion(StageCode::Screening) !== AnalysisRuntime::versionFor(StageCode::Screening)
            || $registry->handlerVersion(StageCode::Extraction) !== AnalysisRuntime::versionFor(StageCode::Extraction)
            || $registry->handlerVersion(StageCode::Publication) !== AnalysisRuntime::versionFor(StageCode::Publication)) {
            $fresh = new StageRegistry;
            app()->instance(StageRegistry::class, $fresh);
            app(AnalysisRuntime::class)->register($fresh);
            foreach ([
                WorkFeeder::class,
                WorkStoreRepository::class,
                WorkFinalizationRepository::class,
                AuthorityRepository::class,
                AdmissionRepository::class,
                WorkFinalizer::class,
                AnalysisCallCoordinator::class,
            ] as $singleton) {
                app()->forgetInstance($singleton);
            }
        }
        $authority = app(ProcessAuthoritySync::class);
        $authority->ensureBaseline();
        foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stageCode) {
            $authority->registerHandler($stageCode, AnalysisRuntime::versionFor($stageCode));
        }
    }

    /**
     * @return array{durable: ProcessUuid, temporary: ProcessUuid}
     */
    public function ensureCliStorageDomains(): array
    {
        $capacity = app(StorageCapacityRepository::class);
        $policies = config('documents.storage');
        $ids = [];
        foreach (['durable' => StorageDomainKey::Originals, 'temporary' => StorageDomainKey::Temporary] as $role => $domain) {
            $key = $domain->value;
            $existing = $this->evaluation->storageDomain($key);
            if ($existing !== null) {
                $ids[$role] = new ProcessUuid($existing->string('id'));

                continue;
            }
            $limits = is_array($policies) ? ($policies[$key] ?? null) : null;
            $capacityBytes = is_array($limits) && is_int($limits['capacity_bytes'] ?? null) ? $limits['capacity_bytes'] : 64_000_000;
            $watermarkBytes = is_array($limits) && is_int($limits['high_watermark_bytes'] ?? null) ? $limits['high_watermark_bytes'] : 64_000_000;
            $id = StorageDomainRef::configured($domain)->id;
            $capacity->ensureDomain($id, $key, $capacityBytes, $watermarkBytes);
            $ids[$role] = $id;
        }

        return ['durable' => $ids['durable'], 'temporary' => $ids['temporary']];
    }

    /**
     * @param  array{durable: ProcessUuid, temporary: ProcessUuid}  $domains
     * @param  numeric-string  $capUsd
     */
    public function persistCliAnalysisRun(
        string $format,
        string $sourcePath,
        string $rawText,
        PageSourceManifest $manifest,
        RepresentationCoverage $coverageSpec,
        AnalysisRecipe $recipe,
        array $domains,
        string $authorizedStage,
        string $capUsd,
    ): AnalysisRunSnapshot {
        $capacity = app(StorageCapacityRepository::class);
        $blobs = app(BlobStore::class);
        $versions = app(DocumentVersionRepository::class);
        $representations = app(DocumentRepresentationRepository::class);
        $analyses = app(AnalysisRepository::class);

        $rawFileBytes = @file_get_contents($sourcePath);
        if (! is_string($rawFileBytes) || $rawFileBytes === '') {
            $rawFileBytes = $rawText;
        }
        $sourceUpload = $this->storeCliBlob($rawFileBytes, $domains['durable'], $domains['temporary'], $capacity, $blobs);
        $repUpload = $this->storeCliBlob($rawText, $domains['durable'], $domains['temporary'], $capacity, $blobs);

        $mime = match ($format) {
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'gsfx' => 'application/zip',
            default => 'application/octet-stream',
        };
        $filename = basename($sourcePath);

        return app(ProcessTransaction::class)->run(function () use (
            $domains,
            $sourceUpload,
            $repUpload,
            $mime,
            $filename,
            $coverageSpec,
            $recipe,
            $manifest,
            $capacity,
            $versions,
            $representations,
            $analyses,
            $authorizedStage,
            $capUsd,
        ): AnalysisRunSnapshot {
            $document = $this->evaluation->createDocumentLocked($filename);
            $capacity->lockDomains([$domains['durable']]);
            $revision = $versions->observeLocked(
                new DocumentHead($document->id, 1, null),
                $sourceUpload,
                new SourceDocumentMetadata($filename, $mime),
            );
            $repId = $representations->storeLocked(
                $revision->head,
                $repUpload,
                $recipe->preparationHash,
                RepresentationKind::Text,
                'complete',
                'cli-parse-estimate/1',
                'text/plain',
                $coverageSpec,
                pageCount: $manifest->pageCount,
            );
            $this->evaluation->lockVersion($revision->id);
            $run = new AnalysisRunSnapshot(
                id: new ProcessUuid((string) Str::uuid()),
                documentVersionId: $revision->id,
                representationId: $repId,
                representationHash: $repUpload->hash,
                recipe: $recipe,
                generation: 1,
                expectedDocumentHeadGeneration: $revision->head->generation,
                expectedAnalysisGeneration: 2,
                requestedReason: "cli:estimate:parse --live stage={$authorizedStage} cap={$capUsd}",
                source: $manifest,
            );
            $analyses->storeRunLocked($run);
            app(PipelineRunStateRepository::class)->putRunState(
                runId: $run->id->value,
                namespace: 'cli_live_authorization',
                payloadJson: CanonicalJson::encode([
                    'stage' => $authorizedStage,
                    'cap_usd' => $capUsd,
                ]),
                locked: true,
            );

            return $run;
        });
    }

    public function storeCliBlob(
        string $bytes,
        ProcessUuid $durableDomainId,
        ProcessUuid $temporaryDomainId,
        StorageCapacityRepository $capacity,
        BlobStore $blobs,
    ): VerifiedArtifact {
        $byteLen = max(1, strlen($bytes));
        $reservation = new StorageReservationRequest(
            new ProcessUuid((string) Str::uuid()),
            $durableDomainId,
            new ProcessUuid((string) Str::uuid()),
            1,
            $byteLen,
            StoragePhase::Download,
            'local',
        );
        $temporary = new StorageReservationRequest(
            new ProcessUuid((string) Str::uuid()),
            $temporaryDomainId,
            new ProcessUuid((string) Str::uuid()),
            1,
            $byteLen,
            StoragePhase::Download,
            'local',
        );
        app(ProcessTransaction::class)->run(function () use ($capacity, $reservation, $temporary): void {
            $capacity->lockDomains([$reservation->domainId, $temporary->domainId]);
            if (! $capacity->reserveLocked($reservation) || ! $capacity->reserveLocked($temporary)) {
                throw new \RuntimeException('Storage capacity exhausted for CLI live run.');
            }
        });
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open memory stream for CLI live run.');
        }
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                throw new \RuntimeException('Unable to write memory stream for CLI live run.');
            }

            return $blobs->put($reservation, $stream, $temporary);
        } finally {
            fclose($stream);
        }
    }
}
