<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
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
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Screening\ComplexityGuard;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DB-only validation: safe both before finalization and under its existing subject locks.
 *
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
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
    ) {}

    /** @return non-empty-list<StitchedEstimate> */
    public function estimates(PublicationInput $input): array
    {
        $run = $this->run($input);
        $rep = LedgerRow::one('SELECT coverage_manifest,coverage_manifest_schema_version FROM prc_document_representations WHERE id=?', [$run->representationId]);
        if ($rep === null || $rep->int('coverage_manifest_schema_version') !== 1) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $coverage = PayloadReader::json($rep->string('coverage_manifest'));
        // Completeness is proved by the original preparation manifest, independently of model rows.
        $cursor = 0;
        foreach ($coverage->list('covered') as $part) {
            if (! is_array($part) || count($part) !== 2 || ! is_int($part[0]) || ! is_int($part[1]) || $part[0] !== $cursor || $part[1] <= $cursor) {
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
            $result[] = $this->stitcher->stitch($plan, $chunks);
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
        if (! $this->isTrack1Native($run)) {
            return;
        }

        if ($this->readStagedNative($run) === null) {
            $this->stageNative($run);
        }
    }

    /** @return iterable<CanonicalEstimateDocument> */
    public function materialization(PublicationInput $input, ?int $procurement, ?int $platform): iterable
    {
        $run = $this->run($input);
        if ($this->isTrack1Native($run)) {
            $staged = $this->readStagedNative($run);
            if ($staged === null) {
                if (DB::transactionLevel() > 0) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                $staged = $this->stageNative($run);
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
        if ($this->documents->effectiveInputMode($run) !== AnalysisInputMode::AttachedDocumentDialogue) {
            [$reaskAttempts, $reaskReason] = $this->stitchedRepairMetadata($run);
            foreach ($this->estimates($input) as $estimate) {
                $passport = $estimate->passport ?? [];
                $subtype = is_string($passport['estimate_subtype'] ?? null) ? $passport['estimate_subtype'] : null;
                $estType = is_string($passport['estimate_type'] ?? null)
                    ? (EstimateType::tryFrom($passport['estimate_type']) ?? VerifiableEstimate::estimateTypeFromSubtype($passport['estimate_type']))
                    : VerifiableEstimate::estimateTypeFromSubtype($subtype);
                $periodStart = is_string($passport['period_start'] ?? null) ? $passport['period_start'] : null;
                $verificationContext = $contextBuilder->buildForDocumentVersion(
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
        $rawSummary = $document->nullableString('validation_summary');
        $summary = is_string($rawSummary) ? json_decode($rawSummary, true) : null;
        [$persistedAttempts, $persistedReason] = $this->stitchedRepairMetadata($run);
        $reaskAttempts = is_array($summary) && is_int($summary['reask_attempts'] ?? null) ? $summary['reask_attempts'] : $persistedAttempts;
        $reaskReason = is_array($summary) && is_string($summary['reask_reason'] ?? null) ? $summary['reask_reason'] : $persistedReason;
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
            $verificationContext = $contextBuilder->buildForDocumentVersion(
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
            );
        }
    }

    public function result(PublicationInput $input): PublicationCompleted
    {
        $run = $this->run($input);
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
        $estimates = $this->estimates($input);
        $fields = [];
        foreach ($estimates as $estimate) {
            $fields[] = ['ordinal' => $estimate->plan->estimateOrdinal, 'required' => $estimate->plan->required->fields(),
                'estimate_number' => $estimate->estimateNumber, 'passport' => $estimate->passport,
                'rows' => array_map(static fn ($row): array => $row->toArray(), $estimate->rows),
                'totals' => array_map(static fn ($node): array => $node->toArray(), $estimate->totals),
                'row_chunks' => array_map(static fn ($ids): array => array_map(static fn ($id): string => $id->value, $ids), $estimate->rowChunks),
                'total_chunks' => array_map(static fn ($ids): array => array_map(static fn ($id): string => $id->value, $ids), $estimate->totalChunks)];
        }

        return new PublicationCompleted($input->analysisRunId, $input->recipeHash, $input->resultGeneration, new ContentHash(CanonicalJson::hash($fields)));
    }

    /**
     * @return array{
     *     digest: string,
     *     attached: AttachedResult,
     *     source: array{parser_tool: string, schema_family: ?string, schema_version: ?string, output_hash: string}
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

        if (Schema::hasTable('prc_settings')) {
            $now = now();
            DB::table('prc_settings')->updateOrInsert(
                ['group' => self::NATIVE_STAGE_GROUP, 'name' => $run->id->value],
                ['locked' => false, 'payload' => CanonicalJson::encode($staged), 'created_at' => $now, 'updated_at' => $now],
            );
        }

        return [
            'digest' => $digest,
            'attached' => $payload['attached'],
            'source' => $payload['source'],
        ];
    }

    /**
     * @return array{
     *     digest: string,
     *     attached: AttachedResult,
     *     source: array{parser_tool: string, schema_family: ?string, schema_version: ?string, output_hash: string}
     * }|null
     */
    private function readStagedNative(AnalysisRunSnapshot $run): ?array
    {
        if (! Schema::hasTable('prc_settings')) {
            return null;
        }

        $raw = DB::table('prc_settings')
            ->where('group', self::NATIVE_STAGE_GROUP)
            ->where('name', $run->id->value)
            ->value('payload');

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
        /** @var array{parser_tool: string, schema_family: ?string, schema_version: ?string, output_hash: string} $source */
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
        ];
    }

    /**
     * @param  non-empty-list<CanonicalEstimateDocument>  $docs
     */
    private function computeNativeDigest(AnalysisRunSnapshot $run, array $docs): string
    {
        return CanonicalJson::hash([
            'track' => ComplexityGuard::TRACK_1_NATIVE,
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
        $row = LedgerRow::one('SELECT analysis_track FROM prc_analysis_runs WHERE id = ?', [$run->id->value]);

        return $row?->nullableString('analysis_track');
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
        $row = LedgerRow::one('SELECT analysis_track FROM prc_analysis_runs WHERE id = ?', [$run->id->value]);
        $track = $row?->nullableString('analysis_track');

        if (! in_array($track, [
            ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
            ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED,
        ], true)) {
            return false;
        }

        // Select the hybrid reader strictly from committed hybrid completion evidence
        // so legacy Track 2a runs with completed extraction windows publish normally.
        $hasWindows = LedgerRow::one('SELECT 1 AS ok FROM prc_analysis_windows WHERE run_id = ? LIMIT 1', [$run->id->value]) !== null;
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
