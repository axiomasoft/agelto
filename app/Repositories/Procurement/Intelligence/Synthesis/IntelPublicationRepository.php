<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Synthesis;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Execution\PublicationProgress;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Exceptions\Procurement\Process\PublicationDeferred;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionCheckpoint;
use App\Repositories\Procurement\Intelligence\Regions\RegionFacts;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use LogicException;
use PDOException;
use RuntimeException;

/**
 * Публикация несметных синтезов в `agelto_intel` по решению D03 (S11 §4):
 * - `preparePublication()` выполняется ВНЕ TX основной БД `agelto`, активирует синтез в `DB::connection('intel')`
 *   и при любом сбое `intel` / S3 бросает `PublicationDeferred(DeferralReason::DependencyUnavailable, +30s)`
 *   (НЕ `DependencyUnavailable(Database)`, чтобы `WorkFinalizer` перевёл работу в `deferred` без траты `handler_fault`);
 * - `storeResult()` выполняется строго ВНУТРИ fenced TX `agelto` без обращений к `intel`/S3:
 *   пишет `publication_status='published'`, `publication_digest`, `published_analysis_run_id`
 *   и лёгкую квитанцию `intel-pointer/1` (< 1 КБ) без записей в `prc_estimates` и `prc_analysis_promotions`.
 */
final class IntelPublicationRepository implements StagePublicationPreparation, StageResultRepository
{
    private const int RETRY_DELAY_SECONDS = 30;

    private const int MAX_CACHED_POINTERS = 64;

    /** @var array<string, array{IntelPointerProjection, ?RegionFacts}> */
    private static array $preparedPointers = [];

    public function __construct(
        private readonly IntelSynthesisRepository $syntheses,
        private readonly AnalysisRepository $analyses,
        private readonly AnalysisResultProjectionRepository $projection,
        private readonly ProcessClock $clock,
    ) {}

    public static function clearPreparedCache(): void
    {
        self::$preparedPointers = [];
    }

    public function preparePublication(ValidatedStageResult $result): void
    {
        if (! $result instanceof PublicationCompleted) {
            return;
        }

        $runMeta = LedgerRow::one(<<<'SQL'
            SELECT r.id, r.document_version_id, r.generation, r.run_role, r.requested_reason, r.representation_id,
                   r.expected_document_head_generation, r.expected_analysis_generation,
                   d.id AS document_id, d.procurement_id, encode(r.representation_hash, 'hex') AS representation_hash,
                   d.current_version_id, d.head_generation,
                   v.current_analysis_run_id, v.analysis_generation,
                   p.published_at::text AS procurement_published_at,
                   p.created_at::text AS procurement_created_at,
                   rep.id AS live_representation_id,
                   rb.deletion_marked_at AS representation_deletion_marked_at,
                   rb.evicted_at AS representation_evicted_at
            FROM prc_analysis_runs r
            JOIN prc_document_versions v ON v.id = r.document_version_id
            JOIN prc_documents d ON d.id = v.document_id
            LEFT JOIN prc_procurements p ON p.id = d.procurement_id
            LEFT JOIN prc_document_representations rep ON rep.id = r.representation_id
                AND rep.document_version_id = v.id
                AND rep.content_hash = r.representation_hash
            LEFT JOIN prc_document_blobs rb ON rb.id = rep.blob_id
                AND rb.content_hash = rep.content_hash
                AND rb.size_bytes = rep.size_bytes
            WHERE r.id = ? AND r.recipe_hash = decode(?, 'hex') AND r.generation = ?
            SQL, [$result->runId->value, $result->recipeHash->hex, $result->generation]);

        if ($runMeta === null) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        // Устаревший или вытесненный прогон не должен трогать активный синтез в agelto_intel;
        // WorkFinalizer под блокировками сам переведёт работу в superseded.
        if (! self::isRunCurrentInCore($runMeta)) {
            return;
        }

        // Гонка с удалением/пометкой представления: запрещаем активацию в agelto_intel,
        // если исходное представление помечено к удалению или удалено в БД.
        if ($runMeta->nullableInt('live_representation_id') === null
            || $runMeta->nullableString('representation_deletion_marked_at') !== null
            || $runMeta->nullableString('representation_evicted_at') !== null) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        $documentType = $this->analyses->screenedType($result->runId, $result->recipeHash, $result->generation);
        if ($documentType === AiDocumentType::Estimate || $documentType === AiDocumentType::Unknown) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        $documentVersionId = $runMeta->int('document_version_id');
        $preferredEpochMonth = self::derivePreferredEpochMonth(
            $runMeta->nullableString('procurement_published_at'),
            $runMeta->nullableString('procurement_created_at'),
        );

        $regional = $runMeta->string('run_role') === 'candidate' && str_starts_with($runMeta->string('requested_reason'), 'ir-region:');
        $facts = null;
        $candidate = null;
        try {
            $candidate = $this->syntheses->findCandidateForRun(
                documentVersionId: $documentVersionId,
                analysisRunId: $result->runId,
                preferredEpochMonth: $preferredEpochMonth,
            );
            if ($candidate === null || $candidate['sections_summary'] === []) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            if ($candidate['payload_sha256']->hex !== $result->digest->hex) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            if ($regional || $candidate['payload_storage'] === PayloadStorageCode::Inline) {
                $payload = (new AnalysisPayloadStore)->get(new StoredPayloadRef(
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
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                if ($regional) {
                    $procurement = $runMeta->nullableInt('procurement_id');
                    $document = $runMeta->int('document_id');
                    if ($candidate['document_id'] !== $document || $candidate['procurement_id'] !== $procurement
                        || $candidate['subject_id'] !== ($procurement ?? $document)
                        || $candidate['subject_kind'] !== ($procurement === null ? SubjectKindCode::WorkspaceProject : SubjectKindCode::Procurement)
                        || $candidate['recipe_hash'] != $result->recipeHash
                        || $candidate['content_sha256']->hex !== $runMeta->string('representation_hash')) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $facts = RegionFacts::prepare($documentType, $result->runId->value, $documentVersionId,
                        $runMeta->int('representation_id'), $envelope, $document, $procurement);
                }
            } else {
                $this->syntheses->verifyExternalPayload($candidate);
            }

            if ($runMeta->string('run_role') === 'default') {
                $activated = $this->syntheses->activateSynthesis(
                    epochMonth: $candidate['epoch_month'],
                    documentVersionId: $documentVersionId,
                    analysisRunId: $result->runId,
                    expectedPayloadSha256: $result->digest,
                );

                $pointer = IntelPointerProjection::fromSynthesis(
                    synthesisId: $activated['synthesis_id'],
                    epochMonth: $activated['epoch_month'],
                    documentType: $documentType,
                    schemaVersion: $activated['schema_version'],
                    sectionsSummary: $activated['sections_summary'],
                    payloadSha256: $activated['payload_sha256'],
                    payloadStorage: $activated['payload_storage'],
                    payloadRef: $activated['payload_ref'],
                    piiState: $activated['pii_state'],
                );
            } else {
                $pointer = IntelPointerProjection::fromSynthesis(
                    synthesisId: $candidate['synthesis_id'],
                    epochMonth: $candidate['epoch_month'],
                    documentType: $documentType,
                    schemaVersion: $candidate['schema_version'],
                    sectionsSummary: $candidate['sections_summary'],
                    payloadSha256: $candidate['payload_sha256'],
                    payloadStorage: $candidate['payload_storage'],
                    payloadRef: $candidate['payload_ref'],
                    piiState: $candidate['pii_state'],
                );
            }
        } catch (PublicationBlocked|PublicationDeferred $known) {
            throw $known;
        } catch (PayloadIntegrityException $integrityFailure) {
            if ($candidate !== null && $candidate['payload_storage'] === PayloadStorageCode::Inline) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict, previous: $integrityFailure);
            }

            throw new PublicationDeferred(
                DeferralReason::DependencyUnavailable,
                new RetryAt($this->clock->dbNow()->value->modify('+'.self::RETRY_DELAY_SECONDS.' seconds')),
                $integrityFailure->getMessage(),
            );
        } catch (InvalidArgumentException|LogicException $domainConflict) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict, previous: $domainConflict);
        } catch (QueryException|PDOException|FilesystemException|RuntimeException $dependencyFailure) {
            throw new PublicationDeferred(
                DeferralReason::DependencyUnavailable,
                new RetryAt($this->clock->dbNow()->value->modify('+'.self::RETRY_DELAY_SECONDS.' seconds')),
                $dependencyFailure->getMessage(),
            );
        }

        self::rememberPreparedPointer($result, $pointer, $facts);
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        CallerTransaction::require('Intel publication progress');
        if (! $input instanceof PublicationInput || ! $progress instanceof PublicationProgress) {
            throw new InvalidArgumentException('Intel publication progress binding mismatch.');
        }
    }

    /**
     * @return list<WorkInput>
     */
    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Validated intel publication');
        if (! $input instanceof PublicationInput
            || ! $result instanceof PublicationCompleted
            || $input->analysisRunId != $result->runId
            || $input->recipeHash != $result->recipeHash
            || $input->resultGeneration !== $result->generation) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        $cacheKey = self::cacheKey($result);
        [$pointer, $facts] = self::$preparedPointers[$cacheKey] ?? [null, null];
        if ($pointer === null) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        $run = LedgerRow::one(<<<'SQL'
            SELECT r.*, v.published_analysis_run_id, d.procurement_id, d.platform_id,
                   encode(r.publication_digest, 'hex') AS digest,
                   rep.id AS live_representation_id,
                   rb.deletion_marked_at AS representation_deletion_marked_at,
                   rb.evicted_at AS representation_evicted_at
            FROM prc_analysis_runs r
            JOIN prc_document_versions v ON v.id = r.document_version_id
            JOIN prc_documents d ON d.id = v.document_id
            LEFT JOIN prc_document_representations rep ON rep.id = r.representation_id
                AND rep.document_version_id = v.id
                AND rep.content_hash = r.representation_hash
            LEFT JOIN prc_document_blobs rb ON rb.id = rep.blob_id
                AND rb.content_hash = rep.content_hash
                AND rb.size_bytes = rep.size_bytes
            WHERE r.id = ?
              AND d.current_version_id = v.id
              AND d.head_generation = r.expected_document_head_generation
              AND (r.run_role = 'candidate' AND (r.requested_reason NOT LIKE 'ir-region:%'
                        OR (d.removed_at IS NULL AND v.current_analysis_run_id = r.basis_run_id
                            AND v.analysis_generation = r.expected_analysis_generation))
                   OR (v.current_analysis_run_id = r.id AND v.analysis_generation = r.expected_analysis_generation))
            SQL, [$input->analysisRunId->value]);

        if ($run === null) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        $documentType = $this->analyses->screenedType($input->analysisRunId, $input->recipeHash, $input->resultGeneration);
        if ($documentType === AiDocumentType::Estimate
            || $documentType === AiDocumentType::Unknown
            || $documentType !== $pointer->documentType
            || $pointer->payloadSha256 != $result->digest) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        $regional = $run->string('run_role') === 'candidate' && str_starts_with($run->string('requested_reason'), 'ir-region:');
        if ($run->string('publication_status') === 'published') {
            if ($run->nullableString('digest') !== $result->digest->hex) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            if ($regional) {
                RegionCheckpoint::commitLocked($input->analysisRunId->value, replay: true);
            }
            $this->scheduleAfterCommitCleanup($cacheKey, null, null);

            return [];
        }

        if ($run->nullableInt('live_representation_id') === null
            || $run->nullableString('representation_deletion_marked_at') !== null
            || $run->nullableString('representation_evicted_at') !== null) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        $updated = DB::update(
            "UPDATE prc_analysis_runs SET publication_status = 'published', publication_digest = decode(?, 'hex')
             WHERE id = ? AND publication_status = 'unpublished' AND generation = ?",
            [$result->digest->hex, $input->analysisRunId->value, $input->resultGeneration],
        );
        if ($updated !== 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        if ($regional) {
            if ($facts === null) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $facts->publish($input->analysisRunId->value, $documentType, $run->nullableInt('procurement_id'));
            RegionCheckpoint::commitLocked($input->analysisRunId->value);
        }
        $coreAnalysisId = null;
        if ($run->string('run_role') === 'default') {
            $runSnapshot = $this->analyses->getRun($input->analysisRunId);
            DB::update(
                'UPDATE prc_document_versions SET published_analysis_run_id = ? WHERE id = ?',
                [$input->analysisRunId->value, $runSnapshot->documentVersionId],
            );
            $coreAnalysisId = $this->projection->activateIntelPointerLocked(
                run: $runSnapshot,
                documentType: $documentType,
                pointer: $pointer,
                activationCommandId: ProcessUuid::derived('auto-publish:'.$input->analysisRunId->value),
            );
        }

        $this->scheduleAfterCommitCleanup($cacheKey, $pointer, $coreAnalysisId);

        return [];
    }

    private function scheduleAfterCommitCleanup(
        string $cacheKey,
        ?IntelPointerProjection $pointer,
        ?int $coreAnalysisId,
    ): void {
        $syntheses = $this->syntheses;
        DB::afterCommit(static function () use ($cacheKey, $pointer, $coreAnalysisId, $syntheses): void {
            unset(self::$preparedPointers[$cacheKey]);
            if ($pointer === null || $coreAnalysisId === null || DB::transactionLevel() !== 0) {
                return;
            }
            try {
                $syntheses->linkCoreAnalysisId($pointer->epochMonth, $pointer->synthesisId, $coreAnalysisId);
            } catch (\Throwable) {
                // Fail-open backlink: intel synthesis and core pointer are already durably committed.
            }
        });
    }

    private static function isRunCurrentInCore(LedgerRow $runMeta): bool
    {
        if ($runMeta->nullableInt('current_version_id') !== $runMeta->int('document_version_id')) {
            return false;
        }
        if ($runMeta->int('head_generation') !== $runMeta->int('expected_document_head_generation')) {
            return false;
        }
        if ($runMeta->string('run_role') === 'default') {
            return $runMeta->nullableString('current_analysis_run_id') === $runMeta->string('id')
                && $runMeta->int('analysis_generation') === $runMeta->int('expected_analysis_generation');
        }

        return true;
    }

    private static function derivePreferredEpochMonth(?string $publishedAt, ?string $createdAt): ?string
    {
        $source = $publishedAt ?? $createdAt;
        if ($source === null || trim($source) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($source, 'UTC')->utc()->startOfMonth()->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function rememberPreparedPointer(PublicationCompleted $result, IntelPointerProjection $pointer, ?RegionFacts $facts): void
    {
        if (count(self::$preparedPointers) >= self::MAX_CACHED_POINTERS) {
            array_shift(self::$preparedPointers);
        }
        self::$preparedPointers[self::cacheKey($result)] = [$pointer, $facts];
    }

    private static function cacheKey(PublicationCompleted $result): string
    {
        return sprintf(
            '%s:%s:%d:%s',
            $result->runId->value,
            $result->recipeHash->hex,
            $result->generation,
            $result->digest->hex,
        );
    }
}
