<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisDocumentResultRepository;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Repositories\Procurement\Intelligence\Regions\RegionEstimateBatch;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Screening\ComplexityGuard;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * DB-only validation: safe both before finalization and under its existing subject locks.
 *
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 * @phpstan-import-type NativeSource from NativeEstimateTrack
 */
final readonly class EstimatePublisher
{
    private const string NATIVE_STAGE_GROUP = 'native_estimate_publication';

    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisPlanRepository $plans,
        private ChunkRepository $chunks,
        private ChunkStitcher $stitcher,
        private AnalysisDocumentResultRepository $documents,
        private ?NativeEstimateTrack $nativeTrack = null,
        private ?HybridExcelTrack $hybridTrack = null,
        private ?AnalysisRequestRepository $requests = null,
        private ?VerificationContextBuilder $contextBuilder = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    /**
     * @param  list<int>|null  $pageOrder  Явный порядок физических страниц для пересборки из сохранённых чанков без вызовов ИИ.
     * @return non-empty-list<StitchedEstimate>
     */
    public function estimates(PublicationInput $input, ?array $pageOrder = null): array
    {
        $run = $this->run($input);
        $rep = $this->inputs->publicationCoverage($run->representationId);
        if ($rep === null || $rep->int('coverage_manifest_schema_version') !== 1) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $coverage = PayloadReader::json($rep->string('coverage_manifest'));
        // Completeness is proved by the original preparation manifest, independently of model rows.
        $cursor = 0;
        foreach ($coverage->list('covered') as $part) {
            if (! is_array($part) || count($part) !== 2 || ! isset($part[0], $part[1]) || ! is_int($part[0]) || ! is_int($part[1]) || $part[0] !== $cursor || $part[1] <= $cursor) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
            $cursor = $part[1];
        }
        if ($coverage->list('missing') !== [] || $cursor !== $coverage->integer('source_units')) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $result = [];
        foreach ($this->plans->plans($run) as $plan) {
            $chunkLists = [];
            foreach ($plan->windows as $window) {
                $chunkLists[] = $this->chunks->forWindow($window);
            }
            $chunks = $chunkLists === [] ? [] : array_merge(...$chunkLists);
            $result[] = $this->stitcher->stitch($plan, $chunks, pageOrder: $pageOrder);
        }

        return $result;
    }

    /**
     * Stages the validated canonical native output ONCE outside the DB transaction so
     * PublicationRepository consumes the immutable staged payload inside the transaction
     * with zero extra S3 reads.
     */
    public function preparePublication(PublicationCompleted $result): void
    {
        $input = new PublicationInput($result->runId, $result->recipeHash, $result->generation);
        $run = $this->run($input);
        if ($this->analysisTrack($run) === RegionEstimates::VERSION) {
            app(RegionEstimateBatch::class)->verifySource($run);

            return;
        }
        if (! $this->isTrack1Native($run)) {
            return;
        }

        if ($this->readStagedNative($run) === null) {
            $this->stageNative($run);
        }
    }

    /** @return list<CanonicalEstimateDocument> */
    public function materialization(PublicationInput $input, ?int $procurement, ?int $platform): array
    {
        return $this->checkedDocuments($this->run($input), $input, $procurement, $platform, null);
    }

    /**
     * @param  non-empty-list<StitchedEstimate>|null  $estimates
     * @return list<CanonicalEstimateDocument>
     */
    private function checkedDocuments(AnalysisRunSnapshot $run, PublicationInput $input, ?int $procurement, ?int $platform, ?array $estimates): array
    {
        $meta = $this->inputs->extractionMetadata($run->representationId);
        $manifest = PositionManifest::fromMeta($meta, $run->representationHash->hex);
        if (isset($meta['position_manifest']) && $manifest === null) {
            self::incomplete('position_manifest_mismatch');
        }
        // У старых TextGrid в метаданных нет координат технических страниц.
        // Они вычислены и запечатаны до первого вызова вместе с источником.
        $manifest = $run->source->positions ?? $manifest;
        $documents = iterator_to_array($this->canonicalDocuments($run, $input, $procurement, $platform, $meta, $estimates), false);
        // Проверяем всю партию до записи первой сметы. Иначе пропуск
        // на последнем листе обнаружится уже после записи предыдущих смет.
        self::assertComplete($documents, $manifest);
        foreach ($documents as $index => $document) {
            $documents[$index] = $document->withCheckedCoverage($manifest?->confidence);
        }

        return $documents;
    }

    /** @param list<CanonicalEstimateDocument> $documents */
    public static function assertComplete(array $documents, ?PositionManifest $manifest): void
    {
        $anchors = [];
        $windowed = null;
        if ($documents === []) {
            self::incomplete('no_item_rows');
        }
        foreach ($documents as $document) {
            $verification = $document->verification;
            if ($document->items === [] || $verification?->hasCode('no_item_rows')) {
                self::incomplete('no_item_rows');
            }
            if ($verification?->hasCode('cost_coverage_shortfall')) {
                self::incomplete('cost_coverage_shortfall');
            }
            // Арифметика первоисточника остаётся в ReaskPolicy. При неточном
            // манифесте потерю целого раздела дополнительно выявляет его подитог.
            if ($manifest?->confidence !== 'exact') {
                foreach ($verification->diagnostics ?? [] as $diag) {
                    if (self::sectionCostShortfall($diag)) {
                        self::incomplete('section_cost_coverage_shortfall');
                    }
                }

                continue;
            }
            $windowed ??= $document->windowed;
            if ($windowed !== $document->windowed) {
                self::incomplete('mixed_source_coordinates');
            }
            foreach ($document->positionAnchors as $anchor) {
                $anchors[] = $anchor;
            }
        }
        // Сумма может совпасть при пропуске позиции или вообще отсутствовать в ВОР.
        // Сверяем все контейнеры сразу: модель не может скрыть раздел, сузив свой диапазон.
        if ($manifest?->confidence === 'exact') {
            $missing = $manifest->missing($anchors, $windowed ?? false);
            if ($missing !== []) {
                self::incomplete('missing_exact_positions='.count($missing).' ids='.implode(',', array_slice($missing, 0, 30)));
            }
            // The interval walk consumes at most one anchor per logical position.
            // Full coverage alone would still allow a duplicate or an invented extra item.
            if (count($anchors) !== count($manifest->entries) || count(array_unique($anchors)) !== count($anchors)) {
                self::incomplete('unexpected_exact_positions');
            }
        }
    }

    /**
     * Подитог раздела превышает сумму извлечённых позиций более чем на 15%.
     * expected — сумма позиций, actual — заявленный подитог (см. EstimateArithmeticVerifier, уровень 2).
     */
    private static function sectionCostShortfall(VerificationDiagnostic $diag): bool
    {
        if (! in_array($diag->code, ['section_subtotal_mismatch', 'subsection_subtotal_mismatch'], true)
            || ! is_numeric($diag->expected) || ! is_numeric($diag->actual)) {
            return false;
        }
        // Позиции раздела есть, но ни у одной нет текущей суммы (БИМ с индексацией в концовке).
        // Это расхождение уровней цен, а не потеря строк: оставляем его ReaskPolicy и проверке.
        $itemRows = $diag->context['item_rows'] ?? null;
        if (is_int($itemRows) && $itemRows > 0 && ($diag->context['priced_items'] ?? null) === 0
            && ($diag->context['base_items'] ?? null) === $itemRows) {
            return false;
        }

        return bccomp($diag->actual, '0', 2) > 0 && bccomp($diag->expected, bcmul($diag->actual, '0.85', 4), 4) < 0;
    }

    private static function incomplete(string $diagnostic): never
    {
        throw new PublicationBlocked(BlockedReason::ExtractionIncomplete, new \UnexpectedValueException($diagnostic));
    }

    /**
     * @param  array<array-key,mixed>  $meta
     * @param  non-empty-list<StitchedEstimate>|null  $estimates
     * @return iterable<CanonicalEstimateDocument>
     */
    private function canonicalDocuments(AnalysisRunSnapshot $run, PublicationInput $input, ?int $procurement, ?int $platform, array $meta, ?array $estimates): iterable
    {
        if ($this->analysisTrack($run) === RegionEstimates::VERSION) {
            yield from app(RegionEstimateBatch::class)->documents($run, $procurement, $platform);

            return;
        }
        if ($this->isTrack1Native($run)) {
            $staged = $this->readStagedNative($run);
            if ($staged === null) {
                if (DB::transactionLevel() > 0) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                $staged = $this->stageNative($run);
            }
            if ($procurement === null && $platform === null) {
                foreach ($staged['docs'] as $estimate) {
                    yield $estimate;
                }

                return;
            }
            $track = $this->nativeTrack ?? new NativeEstimateTrack(new AnalysisRepresentation);
            foreach ($track->canonicalDocumentsFromPayload($run, $staged['attached'], $staged['source'], $procurement, $platform) as $estimate) {
                yield $estimate;
            }

            return;
        }
        if ($this->isTrack2aHybrid($run)) {
            $track = $this->hybridTrack ?? new HybridExcelTrack(new AnalysisRepresentation);
            foreach ($track->buildCanonicalDocumentsForRun($run, $procurement, $platform) as $estimate) {
                yield $estimate;
            }

            return;
        }
        $analysisTrack = $this->analysisTrack($run);
        $contextBuilder = $this->resolveContextBuilder();
        $verificationContextCache = [];
        if ($this->documents->effectiveInputMode($run) !== AnalysisInputMode::AttachedDocumentDialogue) {
            [$reaskAttempts, $reaskReason] = $this->stitchedRepairMetadata($run);
            foreach ($estimates ?? $this->estimates($input) as $estimate) {
                $passport = $estimate->passport ?? [];
                $subtype = is_string($passport['estimate_subtype'] ?? null) ? $passport['estimate_subtype'] : null;
                $estType = is_string($passport['estimate_type'] ?? null)
                    ? (EstimateType::tryFrom($passport['estimate_type']) ?? VerifiableEstimate::estimateTypeFromSubtype($passport['estimate_type']))
                    : VerifiableEstimate::estimateTypeFromSubtype($subtype);
                $periodStart = is_string($passport['period_start'] ?? null) ? $passport['period_start'] : null;
                $ctxKey = ($estType !== null ? $estType->value : '').'|'.($periodStart ?? '');
                $verificationContext = $verificationContextCache[$ctxKey] ??= $contextBuilder->buildForDocumentVersion(
                    documentVersionId: $run->documentVersionId,
                    arithmetic: $run->recipe->arithmetic,
                    currentEstimateType: $estType,
                    currentPeriodStart: $periodStart,
                );
                yield CanonicalEstimateDocument::fromStitched(
                    estimate: $estimate,
                    procurementId: $procurement,
                    platformId: $platform,
                    analysisTrack: $analysisTrack,
                    reaskAttempts: $reaskAttempts,
                    reaskReason: $reaskReason,
                    verificationContext: $verificationContext,
                );
            }

            return;
        }
        $document = $this->documents->get($run);
        /** @var AttachedResult $payload The immutable v1 result was validated before finalization. */
        $payload = CanonicalJson::decodeAssocObject($document->string('canonical_payload'));
        $payload = AttachedEstimateContract::withSourceRowCounts($payload, $meta);
        $rawSummary = $document->nullableString('validation_summary');
        $summary = is_string($rawSummary) ? json_decode($rawSummary, true) : null;
        [$persistedAttempts, $persistedReason] = $this->stitchedRepairMetadata($run);
        $reaskAttempts = is_array($summary) && is_int($summary['reask_attempts'] ?? null) ? $summary['reask_attempts'] : $persistedAttempts;
        $reaskReason = is_array($summary) && is_string($summary['reask_reason'] ?? null) ? $summary['reask_reason'] : $persistedReason;
        $reviewMetadata = [];
        if (is_array($summary)) {
            if (($summary['needs_review'] ?? null) === true) {
                $reviewMetadata['needs_review'] = true;
            }
            if (is_string($summary['branch_reason'] ?? null) && trim($summary['branch_reason']) !== '') {
                $reviewMetadata['branch_reason'] = trim($summary['branch_reason']);
            }
            if (is_array($summary['second_opinion'] ?? null)) {
                $reviewMetadata['second_opinion'] = $summary['second_opinion'];
            }
        }
        $source = ['source_blob_sha256' => $document->string('source_hash'),
            'remote_job_id' => $document->string('remote_job_id'), 'output_hash' => $document->string('output_hash')];
        $sliceProvenance = $this->sliceProvenanceFromSummary($document->nullableString('validation_summary'));

        foreach ($payload['estimates'] as $estimate) {
            $passport = $estimate['passport'] ?? null;
            $rawType = is_array($passport) ? ($passport['estimate_type'] ?? null) : null;
            $estType = is_string($rawType)
                ? (EstimateType::tryFrom($rawType) ?? VerifiableEstimate::estimateTypeFromSubtype($rawType))
                : null;
            $periodStart = is_array($passport) && is_string($passport['period_start'] ?? null) ? $passport['period_start'] : null;
            $ctxKey = ($estType !== null ? $estType->value : '').'|'.($periodStart ?? '');
            $verificationContext = $verificationContextCache[$ctxKey] ??= $contextBuilder->buildForDocumentVersion(
                documentVersionId: $run->documentVersionId,
                arithmetic: $run->recipe->arithmetic,
                currentEstimateType: $estType,
                currentPeriodStart: $periodStart,
            );
            yield CanonicalEstimateDocument::fromAttached(
                run: $run,
                estimate: $estimate,
                source: $source,
                procurement: $procurement,
                platform: $platform,
                sliceProvenance: $sliceProvenance,
                analysisTrack: $analysisTrack,
                reaskAttempts: $reaskAttempts,
                reaskReason: $reaskReason,
                verificationContext: $verificationContext,
                reviewMetadata: $reviewMetadata,
            );
        }
    }

    /** @return array{PublicationCompleted, list<CanonicalEstimateDocument>} */
    public function preview(PublicationInput $input): array
    {
        $run = $this->run($input);
        if ($this->analysisTrack($run) === RegionEstimates::VERSION) {
            app(RegionEstimateBatch::class)->verifySource($run);
        }
        $result = $this->nonWindowResult($run, $input);
        $estimates = null;
        if ($result === null) {
            $estimates = $this->estimates($input);
            $result = self::windowResult($input, $estimates);
        }

        return [$result, $this->checkedDocuments($run, $input, null, null, $estimates)];
    }

    public function result(PublicationInput $input): PublicationCompleted
    {
        return $this->nonWindowResult($this->run($input), $input) ?? self::windowResult($input, $this->estimates($input));
    }

    private function nonWindowResult(AnalysisRunSnapshot $run, PublicationInput $input): ?PublicationCompleted
    {
        if ($this->analysisTrack($run) === RegionEstimates::VERSION) {
            $docs = app(RegionEstimateBatch::class)->documents($run, null, null);
            $digest = $this->computeNativeDigest($run, $docs, RegionEstimates::VERSION);

            return new PublicationCompleted($input->analysisRunId, $input->recipeHash, $input->resultGeneration, new ContentHash($digest));
        }
        if ($this->isTrack1Native($run)) {
            $staged = $this->readStagedNative($run);
            if ($staged === null) {
                if (DB::transactionLevel() > 0) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                $staged = $this->stageNative($run);
            }

            return new PublicationCompleted($input->analysisRunId, $input->recipeHash, $input->resultGeneration, new ContentHash($staged['digest']));
        }
        if ($this->isTrack2aHybrid($run)) {
            $track = $this->hybridTrack ?? new HybridExcelTrack(new AnalysisRepresentation);
            $docs = $track->buildCanonicalDocumentsForRun($run, null, null);
            $digest = new ContentHash(CanonicalJson::hash([
                'track' => ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
                'representation_hash' => $run->representationHash->hex,
                'estimates' => array_map(static fn (CanonicalEstimateDocument $d): array => [
                    'header' => $d->header,
                    'sections' => $d->sections,
                    'subsections' => $d->subsections,
                    'work_types' => $d->workTypes,
                    'items' => $d->items,
                    'resources' => $d->resources,
                    'totals' => $d->totals,
                ], $docs),
            ]));

            return new PublicationCompleted($input->analysisRunId, $input->recipeHash, $input->resultGeneration, $digest);
        }
        if ($this->documents->effectiveInputMode($run) === AnalysisInputMode::AttachedDocumentDialogue) {
            $document = $this->documents->get($run);
            $sliceProvenance = $this->sliceProvenanceFromSummary($document->nullableString('validation_summary'));
            $digestInput = [
                'source_blob_sha256' => $document->string('source_hash'),
                'remote_job_id' => $document->string('remote_job_id'),
                'output_hash' => $document->string('output_hash'),
                'estimates' => json_decode($document->string('canonical_payload'), flags: JSON_THROW_ON_ERROR),
            ];
            if (($sliceProvenance['slice_receipts'] ?? []) !== []) {
                $digestInput['slice_receipts'] = $sliceProvenance['slice_receipts'];
            }
            $digest = new ContentHash(CanonicalJson::hash($digestInput));

            return new PublicationCompleted($input->analysisRunId, $input->recipeHash, $input->resultGeneration, $digest);
        }

        return null;
    }

    /** @param non-empty-list<StitchedEstimate> $estimates */
    private static function windowResult(PublicationInput $input, array $estimates): PublicationCompleted
    {
        $fields = [];
        foreach ($estimates as $estimate) {
            $fields[] = $estimate->payload();
        }

        return new PublicationCompleted($input->analysisRunId, $input->recipeHash, $input->resultGeneration, new ContentHash(CanonicalJson::hash($fields)));
    }

    /**
     * @return array{
     *     digest: string,
     *     attached: AttachedResult,
     *     source: NativeSource,
     *     docs: non-empty-list<CanonicalEstimateDocument>
     * }
     */
    private function stageNative(AnalysisRunSnapshot $run): array
    {
        $track = $this->nativeTrack ?? new NativeEstimateTrack(new AnalysisRepresentation);
        $payload = $track->buildValidatedPayload($run);
        $docs = $track->canonicalDocumentsFromPayload($run, $payload['attached'], $payload['source'], null, null);
        $digest = $this->computeNativeDigest($run, $docs);

        $staged = [
            'run_id' => $run->id->value,
            'recipe_hash' => $run->recipe->hash->hex,
            'representation_hash' => $run->representationHash->hex,
            'generation' => $run->generation,
            'digest' => $digest,
            'source' => $payload['source'],
            'attached' => $payload['attached'],
        ];

        app(PipelineRunStateRepository::class)->putRunState(
            runId: $run->id->value,
            namespace: self::NATIVE_STAGE_GROUP,
            payloadJson: CanonicalJson::encode($staged),
        );

        return [
            'digest' => $digest,
            'attached' => $payload['attached'],
            'source' => $payload['source'],
            'docs' => $docs,
        ];
    }

    /**
     * @return array{
     *     digest: string,
     *     attached: AttachedResult,
     *     source: NativeSource,
     *     docs: non-empty-list<CanonicalEstimateDocument>
     * }|null
     */
    private function readStagedNative(AnalysisRunSnapshot $run): ?array
    {
        $raw = app(PipelineRunStateRepository::class)
            ->getRunState($run->id->value, self::NATIVE_STAGE_GROUP);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = CanonicalJson::decodeAssocObject($raw);
        } catch (\Throwable) {
            return null;
        }

        if (($decoded['run_id'] ?? null) !== $run->id->value
            || ($decoded['recipe_hash'] ?? null) !== $run->recipe->hash->hex
            || ($decoded['representation_hash'] ?? null) !== $run->representationHash->hex
            || ($decoded['generation'] ?? null) !== $run->generation
            || ! is_string($decoded['digest'] ?? null)
            || ! is_array($decoded['source'] ?? null)
            || ! is_array($decoded['attached'] ?? null)) {
            return null;
        }

        /** @var AttachedResult $attached */
        $attached = $decoded['attached'];
        /** @var NativeSource $source */
        $source = $decoded['source'];
        $digest = $decoded['digest'];

        $track = $this->nativeTrack ?? new NativeEstimateTrack(new AnalysisRepresentation);
        $docs = $track->canonicalDocumentsFromPayload($run, $attached, $source, null, null);
        if ($this->computeNativeDigest($run, $docs) !== $digest) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return [
            'digest' => $digest,
            'attached' => $attached,
            'source' => $source,
            'docs' => $docs,
        ];
    }

    /**
     * @param  non-empty-list<CanonicalEstimateDocument>  $docs
     */
    private function computeNativeDigest(AnalysisRunSnapshot $run, array $docs, string $track = ComplexityGuard::TRACK_1_NATIVE): string
    {
        return CanonicalJson::hash([
            'track' => $track,
            'representation_hash' => $run->representationHash->hex,
            'estimates' => array_map(static fn (CanonicalEstimateDocument $d): array => [
                'header' => $d->header,
                'sections' => $d->sections,
                'subsections' => $d->subsections,
                'work_types' => $d->workTypes,
                'items' => $d->items,
                'resources' => $d->resources,
                'totals' => $d->totals,
            ], $docs),
        ]);
    }

    private function run(PublicationInput $input): AnalysisRunSnapshot
    {
        $run = $this->analyses->getRun($input->analysisRunId);
        if ($run->recipe->hash != $input->recipeHash || $run->generation !== $input->resultGeneration) {
            throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        return $run;
    }

    private function isTrack1Native(AnalysisRunSnapshot $run): bool
    {
        return $this->analysisTrack($run) === ComplexityGuard::TRACK_1_NATIVE;
    }

    private function analysisTrack(AnalysisRunSnapshot $run): ?string
    {
        return $this->inputs->analysisTrack($run->id->value);
    }

    /** @return array{0: int, 1: ?string} */
    private function stitchedRepairMetadata(AnalysisRunSnapshot $run): array
    {
        $requestsRepo = $this->resolveRequests();
        $state = $requestsRepo?->runRepairState($run->id);
        if ($state !== null) {
            return [$state['attempts'], $state['reason']];
        }

        $docAttempts = $requestsRepo?->documentRepairAttempts($run->documentVersionId) ?? 0;

        return [$docAttempts, null];
    }

    private function resolveRequests(): ?AnalysisRequestRepository
    {
        if ($this->requests !== null) {
            return $this->requests;
        }
        try {
            return Container::getInstance()->make(AnalysisRequestRepository::class);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveContextBuilder(): VerificationContextBuilder
    {
        if ($this->contextBuilder !== null) {
            return $this->contextBuilder;
        }
        try {
            return Container::getInstance()->make(VerificationContextBuilder::class);
        } catch (\Throwable) {
            return new VerificationContextBuilder;
        }
    }

    private function isTrack2aHybrid(AnalysisRunSnapshot $run): bool
    {
        $track = $this->analysisTrack($run);

        if (! in_array($track, [
            ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
            ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED,
        ], true)) {
            return false;
        }

        // Select the hybrid reader strictly from committed hybrid completion evidence
        // so legacy Track 2a runs with completed extraction windows publish normally.
        $hasWindows = $this->inputs->hasWindows($run->id->value);
        if ($hasWindows) {
            return false;
        }

        $requests = $this->requests ?? new AnalysisRequestRepository(new ProcessPayloadCodec);
        $stored = $requests->hybridExcelResult($run->id);

        return $stored !== null
            && is_string($stored['canonical_json'] ?? null)
            && is_string($stored['output_hash'] ?? null)
            && hash('sha256', $stored['canonical_json']) === $stored['output_hash'];
    }

    /**
     * @return array{
     *     slice_receipts?: list<array<string, mixed>>,
     *     row_provenance?: array<string, array<string, int>>,
     *     total_provenance?: array<string, array<string, int>>
     * }
     */
    private function sliceProvenanceFromSummary(?string $rawSummary): array
    {
        if (! is_string($rawSummary) || $rawSummary === '') {
            return [];
        }
        try {
            $summary = CanonicalJson::decodeAssocObject($rawSummary);
        } catch (\Throwable) {
            return [];
        }
        $provenance = [];
        if (is_array($summary['slice_receipts'] ?? null)) {
            /** @var list<array<string, mixed>> $receipts */
            $receipts = array_values(array_filter($summary['slice_receipts'], 'is_array'));
            $provenance['slice_receipts'] = $receipts;
        }
        if (is_array($summary['row_provenance'] ?? null)) {
            /** @var array<string, array<string, int>> $rowProv */
            $rowProv = $summary['row_provenance'];
            $provenance['row_provenance'] = $rowProv;
        }
        if (is_array($summary['total_provenance'] ?? null)) {
            /** @var array<string, array<string, int>> $totalProv */
            $totalProv = $summary['total_provenance'];
            $provenance['total_provenance'] = $totalProv;
        }

        return $provenance;
    }
}
