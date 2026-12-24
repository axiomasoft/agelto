<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Synthesis;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Intelligence\Contract\NullReason;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Репозиторий синтезов дополнительных (несметных и мульти-ролевых) документов
 * во внешней БД `agelto_intel` (`intel_document_syntheses` + `intel_document_sections`)
 * с хранением полного очищенного JSON через `AnalysisPayloadStore` (S11 §3–§4, D03, D04).
 *
 * Все операции выполняются строго на `DB::connection('intel')` (без 2PC и cross-DB JOIN)
 * и соблюдают инвариант v1 `tenant_id IS NULL`.
 *
 * @phpstan-type SectionSummaryEntry array{role: string, schema: string, status: string, claims_count: int, issues_count: int}
 * @phpstan-type NormalizedSectionRow array{
 *     id: string,
 *     role_id: int,
 *     role_key: string,
 *     span_hash: string,
 *     fragment_span_json: string,
 *     section_schema: string,
 *     status_id: int,
 *     status_key: string,
 *     null_reason_id: ?int,
 *     estimate_id: ?int,
 *     source_channel_id: ?int,
 *     prompt_version: string,
 *     claims_count: int,
 *     issues_count: int
 * }
 * @phpstan-type CandidateRecord array{
 *     document_id: int,
 *     procurement_id: ?int,
 *     subject_kind: SubjectKindCode,
 *     subject_id: int,
 *     recipe_hash: ContentHash,
 *     content_sha256: ContentHash,
 *     synthesis_id: ProcessUuid,
 *     epoch_month: string,
 *     document_version_id: int,
 *     analysis_run_id: ProcessUuid,
 *     step: AnalysisStep,
 *     schema_version: string,
 *     sections_summary: list<SectionSummaryEntry>,
 *     pii_state: PiiStateCode,
 *     state: SynthesisStateCode,
 *     is_active: bool,
 *     payload_storage: PayloadStorageCode,
 *     payload_inline: ?array<string, mixed>,
 *     payload_disk: ?string,
 *     payload_ref: ?string,
 *     payload_byte_offset: ?int,
 *     payload_byte_length: ?int,
 *     payload_sha256: ContentHash,
 *     payload_bytes: int
 * }
 * @phpstan-type ActivatedSynthesisResult array{
 *     synthesis_id: ProcessUuid,
 *     epoch_month: string,
 *     document_version_id: int,
 *     analysis_run_id: ProcessUuid,
 *     step: AnalysisStep,
 *     schema_version: string,
 *     sections_summary: list<SectionSummaryEntry>,
 *     payload_storage: PayloadStorageCode,
 *     payload_ref: ?string,
 *     payload_sha256: ContentHash,
 *     pii_state: PiiStateCode,
 *     state: SynthesisStateCode,
 *     is_active: bool,
 *     already_active: bool
 * }
 * @phpstan-type ActiveSynthesisRead array{
 *     synthesis_id: ProcessUuid,
 *     epoch_month: string,
 *     subject_kind: SubjectKindCode,
 *     subject_id: int,
 *     procurement_id: ?int,
 *     lot_id: ?int,
 *     document_id: int,
 *     document_version_id: int,
 *     content_sha256: ContentHash,
 *     structural_fingerprint: ?ContentHash,
 *     analysis_run_id: ProcessUuid,
 *     core_analysis_id: ?int,
 *     step: AnalysisStep,
 *     schema_version: string,
 *     recipe_hash: ContentHash,
 *     state: SynthesisStateCode,
 *     is_active: bool,
 *     sections_summary: list<SectionSummaryEntry>,
 *     coverage: array<string, mixed>,
 *     pii_state: PiiStateCode,
 *     redactor_version: int,
 *     payload_storage: PayloadStorageCode,
 *     payload_ref: ?string,
 *     payload_sha256: ContentHash,
 *     payload_bytes: int,
 *     source_observed_at: ?string,
 *     published_at: ?string,
 *     sections: list<array{
 *         id: string,
 *         role: SectionRoleCode,
 *         span_hash: string,
 *         fragment_span: array<string, mixed>,
 *         section_schema: string,
 *         status: SectionStatusCode,
 *         null_reason: ?NullReason,
 *         estimate_id: ?int,
 *         source_channel: ?SourceChannelCode,
 *         prompt_version: string,
 *         claims_count: int,
 *         issues_count: int
 *     }>,
 *     payload: ?array<string, mixed>
 * }
 * @phpstan-type TechSpecReviewPayload array{
 *     status: 'loaded'|'missing'|'unavailable'|'payload_unavailable',
 *     error: ?string,
 *     synthesis_id: ProcessUuid,
 *     epoch_month: string,
 *     document_version_id: ?int,
 *     schema_version: string,
 *     pii_state: PiiStateCode,
 *     redactor_version: ?int,
 *     payload_storage: PayloadStorageCode,
 *     payload_ref: ?string,
 *     payload_sha256: ContentHash,
 *     is_active: ?bool,
 *     state: ?SynthesisStateCode,
 *     source_observed_at: ?string,
 *     published_at: ?string,
 *     sections_summary: list<SectionSummaryEntry>,
 *     coverage: array<string, mixed>,
 *     sections: list<array{
 *         id: string,
 *         role: SectionRoleCode,
 *         span_hash: string,
 *         fragment_span: array<string, mixed>,
 *         section_schema: string,
 *         status: SectionStatusCode,
 *         null_reason: ?NullReason,
 *         estimate_id: ?int,
 *         source_channel: ?SourceChannelCode,
 *         prompt_version: string,
 *         claims_count: int,
 *         issues_count: int
 *     }>,
 *     payload: ?array<string, mixed>
 * }
 */
final readonly class IntelSynthesisRepository
{
    public function __construct(
        private AnalysisPayloadStore $payloadStore = new AnalysisPayloadStore,
        private string $connection = 'intel',
    ) {}

    /**
     * Идемпотентно сохраняет или обновляет кандидата синтеза по `(epoch_month, document_version_id, analysis_run_id)`
     * вместе с секциями (`intel_document_sections`) и очищенным телом через `AnalysisPayloadStore`.
     *
     * @return array{
     *     synthesis_id: ProcessUuid,
     *     epoch_month: string,
     *     payload: StoredPayloadRef,
     *     sections_summary: list<SectionSummaryEntry>,
     *     pii_state: PiiStateCode,
     *     state: SynthesisStateCode,
     *     is_active: bool
     * }
     */
    public function upsertCandidate(
        string $epochMonth,
        SubjectKindCode $subjectKind,
        int $subjectId,
        ?int $procurementId,
        ?int $lotId,
        int $documentId,
        int $documentVersionId,
        ContentHash $contentSha256,
        ProcessUuid $analysisRunId,
        ContentHash $recipeHash,
        DocumentExtractionEnvelope $envelope,
        PiiStateCode $piiState,
        int $redactorVersion = 1,
        ?ContentHash $structuralFingerprint = null,
        AnalysisStep $step = AnalysisStep::Extraction,
        ?ProcessUuid $synthesisId = null,
        bool $forceExternalPayload = false,
    ): array {
        self::assertValidEpochMonth($epochMonth);
        if ($subjectId <= 0 || $documentId <= 0 || $documentVersionId <= 0 || $redactorVersion < 0) {
            throw new InvalidArgumentException('Intel synthesis identifiers must be positive and redactorVersion non-negative.');
        }
        if (! $piiState->isPublishable()) {
            throw new InvalidArgumentException('152-FZ guard: PiiRedactor must verify payload before writing to agelto_intel.');
        }

        $resolvedSynthesisId = $synthesisId ?? ProcessUuid::derived(
            sprintf('intel-synthesis:%s:%d:%s', $epochMonth, $documentVersionId, $analysisRunId->value),
        );

        $keyPrefix = sprintf('syntheses/%s/v%d', str_replace('-', '/', substr($epochMonth, 0, 7)), $documentVersionId);
        $storedPayload = $this->payloadStore->put($envelope->toArray(), $keyPrefix, $forceExternalPayload);

        [$sectionsSummary, $sectionRows] = $this->normalizeSections($resolvedSynthesisId->value, $envelope->sections);
        $sectionsSummaryJson = CanonicalJson::encode($sectionsSummary);
        $coverageJson = CanonicalJson::encode($envelope->coverage === [] ? (object) [] : $envelope->coverage);
        $payloadInlineJson = $storedPayload->inlinePayload === null
            ? null
            : json_encode($storedPayload->inlinePayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $connection = DB::connection($this->connection);

        /** @var array{id: string, state: int, is_active: bool} $persisted */
        $persisted = $connection->transaction(function () use (
            $connection,
            $epochMonth,
            $resolvedSynthesisId,
            $subjectKind,
            $subjectId,
            $procurementId,
            $lotId,
            $documentId,
            $documentVersionId,
            $contentSha256,
            $structuralFingerprint,
            $analysisRunId,
            $step,
            $envelope,
            $recipeHash,
            $sectionsSummaryJson,
            $coverageJson,
            $piiState,
            $redactorVersion,
            $storedPayload,
            $payloadInlineJson,
            $sectionRows,
        ): array {
            $row = $connection->selectOne(<<<'SQL'
                INSERT INTO intel_document_syntheses (
                    epoch_month, id, subject_kind_id, subject_id, procurement_id, lot_id, tenant_id,
                    document_id, document_version_id, content_sha256, structural_fingerprint,
                    analysis_run_id, step, schema_version, recipe_hash,
                    state, is_active, sections_summary, coverage,
                    pii_state, redactor_version,
                    payload_storage, payload_inline, payload_disk, payload_ref,
                    payload_byte_offset, payload_byte_length, payload_sha256, payload_bytes,
                    source_observed_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, NULL,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, false, ?::jsonb, ?::jsonb,
                    ?, ?,
                    ?, ?::jsonb, ?, ?,
                    ?, ?, ?, ?,
                    ?
                )
                ON CONFLICT (epoch_month, document_version_id, analysis_run_id)
                DO UPDATE SET
                    subject_kind_id = EXCLUDED.subject_kind_id,
                    subject_id = EXCLUDED.subject_id,
                    procurement_id = EXCLUDED.procurement_id,
                    lot_id = EXCLUDED.lot_id,
                    document_id = EXCLUDED.document_id,
                    content_sha256 = EXCLUDED.content_sha256,
                    structural_fingerprint = EXCLUDED.structural_fingerprint,
                    step = EXCLUDED.step,
                    schema_version = EXCLUDED.schema_version,
                    recipe_hash = EXCLUDED.recipe_hash,
                    sections_summary = EXCLUDED.sections_summary,
                    coverage = EXCLUDED.coverage,
                    pii_state = EXCLUDED.pii_state,
                    redactor_version = EXCLUDED.redactor_version,
                    payload_storage = EXCLUDED.payload_storage,
                    payload_inline = EXCLUDED.payload_inline,
                    payload_disk = EXCLUDED.payload_disk,
                    payload_ref = EXCLUDED.payload_ref,
                    payload_byte_offset = EXCLUDED.payload_byte_offset,
                    payload_byte_length = EXCLUDED.payload_byte_length,
                    payload_sha256 = EXCLUDED.payload_sha256,
                    payload_bytes = EXCLUDED.payload_bytes,
                    source_observed_at = EXCLUDED.source_observed_at
                WHERE intel_document_syntheses.tenant_id IS NULL
                  AND intel_document_syntheses.redacted_at IS NULL
                  AND intel_document_syntheses.is_active = false
                  AND intel_document_syntheses.state = ?
                RETURNING id, state, is_active
                SQL, [
                $epochMonth,
                $resolvedSynthesisId->value,
                $subjectKind->value,
                $subjectId,
                $procurementId,
                $lotId,
                $documentId,
                $documentVersionId,
                $contentSha256->hex,
                $structuralFingerprint?->hex,
                $analysisRunId->value,
                $step->value,
                $envelope->schema,
                $recipeHash->hex,
                SynthesisStateCode::Candidate->value,
                $sectionsSummaryJson,
                $coverageJson,
                $piiState->value,
                $redactorVersion,
                $storedPayload->storage->value,
                $payloadInlineJson,
                $storedPayload->disk,
                $storedPayload->ref,
                $storedPayload->byteOffset,
                $storedPayload->byteLength,
                $storedPayload->sha256,
                $storedPayload->bytes,
                $envelope->sourceObservedAt,
                SynthesisStateCode::Candidate->value,
            ]);

            if ($row === null) {
                $existing = $connection->selectOne(<<<'SQL'
                    SELECT id, state, is_active, payload_sha256, redacted_at
                    FROM intel_document_syntheses
                    WHERE epoch_month = ?
                      AND document_version_id = ?
                      AND analysis_run_id = ?
                      AND tenant_id IS NULL
                    FOR UPDATE
                    SQL, [$epochMonth, $documentVersionId, $analysisRunId->value]);

                if ($existing === null) {
                    throw new RuntimeException('Failed to upsert or locate intel synthesis candidate.');
                }

                $attrs = self::rowArray($existing);
                if ($attrs['redacted_at'] !== null) {
                    throw new RuntimeException('Cannot upsert candidate over a redacted intel synthesis.');
                }
                $existingSha = strtolower(trim(self::reqString($attrs, 'payload_sha256')));
                if (! hash_equals($existingSha, strtolower($storedPayload->sha256))) {
                    throw new LogicException('Cannot overwrite an already activated/superseded intel synthesis with different payload.');
                }

                return [
                    'id' => self::reqString($attrs, 'id'),
                    'state' => self::reqInt($attrs, 'state'),
                    'is_active' => self::reqBool($attrs, 'is_active'),
                ];
            }

            $attrs = self::rowArray($row);
            $actualSynthesisId = self::reqString($attrs, 'id');
            $this->syncSectionsLocked($connection, $epochMonth, $actualSynthesisId, $sectionRows);

            return [
                'id' => $actualSynthesisId,
                'state' => self::reqInt($attrs, 'state'),
                'is_active' => self::reqBool($attrs, 'is_active'),
            ];
        });

        return [
            'synthesis_id' => new ProcessUuid($persisted['id']),
            'epoch_month' => $epochMonth,
            'payload' => $storedPayload,
            'sections_summary' => $sectionsSummary,
            'pii_state' => $piiState,
            'state' => SynthesisStateCode::from($persisted['state']),
            'is_active' => $persisted['is_active'],
        ];
    }

    /**
     * Атомарно активирует синтез кандидата в `DB::connection('intel')`:
     * переводит прежний активный синтез в `superseded` (`state=3, is_active=false`)
     * и активирует текущий (`state=2, is_active=true, published_at=clock_timestamp()`).
     * Полностью идемпотентен при повторной доставке уже активной записи.
     *
     * @return ActivatedSynthesisResult
     */
    public function activateSynthesis(
        string $epochMonth,
        int $documentVersionId,
        ProcessUuid $analysisRunId,
        ?ContentHash $expectedPayloadSha256 = null,
    ): array {
        self::assertValidEpochMonth($epochMonth);
        if ($documentVersionId <= 0) {
            throw new InvalidArgumentException('documentVersionId must be positive.');
        }

        $connection = DB::connection($this->connection);

        /** @var ActivatedSynthesisResult $activated */
        $activated = $connection->transaction(function () use (
            $connection,
            $epochMonth,
            $documentVersionId,
            $analysisRunId,
            $expectedPayloadSha256,
        ): array {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [sprintf('intel-synthesis:%s:%d', $epochMonth, $documentVersionId)],
            );

            $target = $connection->selectOne(<<<'SQL'
                SELECT id, epoch_month::text AS epoch_month, document_version_id, analysis_run_id,
                       step, schema_version, state, is_active,
                       sections_summary::text AS sections_summary,
                       pii_state, redacted_at, payload_storage, payload_ref, payload_sha256
                FROM intel_document_syntheses
                WHERE epoch_month = ?
                  AND document_version_id = ?
                  AND analysis_run_id = ?
                  AND tenant_id IS NULL
                FOR UPDATE
                SQL, [$epochMonth, $documentVersionId, $analysisRunId->value]);

            if ($target === null) {
                throw new RuntimeException('Intel synthesis candidate not found for activation.');
            }

            $attrs = self::rowArray($target);
            if ($attrs['redacted_at'] !== null) {
                throw new RuntimeException('Redacted intel synthesis cannot be activated.');
            }

            $piiState = PiiStateCode::from(self::reqInt($attrs, 'pii_state'));
            if (! $piiState->isPublishable()) {
                throw new InvalidArgumentException('152-FZ guard: unchecked intel synthesis cannot be activated.');
            }

            $storedSha = new ContentHash(strtolower(trim(self::reqString($attrs, 'payload_sha256'))));
            if ($expectedPayloadSha256 !== null && ! hash_equals($storedSha->hex, $expectedPayloadSha256->hex)) {
                throw new LogicException('Intel synthesis payload digest mismatch during activation.');
            }

            $synthesisId = self::reqString($attrs, 'id');
            $step = AnalysisStep::from(self::reqString($attrs, 'step'));
            $currentState = SynthesisStateCode::from(self::reqInt($attrs, 'state'));
            $isActive = self::reqBool($attrs, 'is_active');
            $sectionsSummary = self::decodeSectionsSummary(self::reqString($attrs, 'sections_summary'));

            if ($isActive && $currentState === SynthesisStateCode::Active) {
                $this->assertSingleActiveInvariant($connection, $epochMonth, $documentVersionId, $step);

                return $this->buildActivatedResult($attrs, $synthesisId, $step, $sectionsSummary, $storedSha, $piiState, true);
            }

            $connection->update(<<<'SQL'
                UPDATE intel_document_syntheses
                SET state = ?, is_active = false
                WHERE epoch_month = ?
                  AND document_version_id = ?
                  AND step = ?
                  AND tenant_id IS NULL
                  AND is_active = true
                  AND redacted_at IS NULL
                  AND id <> ?
                SQL, [
                SynthesisStateCode::Superseded->value,
                $epochMonth,
                $documentVersionId,
                $step->value,
                $synthesisId,
            ]);

            $updated = $connection->update(<<<'SQL'
                UPDATE intel_document_syntheses
                SET state = ?, is_active = true, published_at = COALESCE(published_at, clock_timestamp())
                WHERE epoch_month = ?
                  AND id = ?
                  AND tenant_id IS NULL
                  AND redacted_at IS NULL
                SQL, [
                SynthesisStateCode::Active->value,
                $epochMonth,
                $synthesisId,
            ]);

            if ($updated !== 1) {
                throw new RuntimeException('Failed to activate target intel synthesis row.');
            }

            $this->assertSingleActiveInvariant($connection, $epochMonth, $documentVersionId, $step);

            return $this->buildActivatedResult($attrs, $synthesisId, $step, $sectionsSummary, $storedSha, $piiState, false);
        });

        return $activated;
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @param  list<SectionSummaryEntry>  $sectionsSummary
     * @return ActivatedSynthesisResult
     */
    private function buildActivatedResult(
        array $attrs,
        string $synthesisId,
        AnalysisStep $step,
        array $sectionsSummary,
        ContentHash $storedSha,
        PiiStateCode $piiState,
        bool $alreadyActive,
    ): array {
        return [
            'synthesis_id' => new ProcessUuid($synthesisId),
            'epoch_month' => self::reqString($attrs, 'epoch_month'),
            'document_version_id' => self::reqInt($attrs, 'document_version_id'),
            'analysis_run_id' => new ProcessUuid(self::reqString($attrs, 'analysis_run_id')),
            'step' => $step,
            'schema_version' => self::reqString($attrs, 'schema_version'),
            'sections_summary' => $sectionsSummary,
            'payload_storage' => PayloadStorageCode::from(self::reqInt($attrs, 'payload_storage')),
            'payload_ref' => self::nullableString($attrs, 'payload_ref'),
            'payload_sha256' => $storedSha,
            'pii_state' => $piiState,
            'state' => SynthesisStateCode::Active,
            'is_active' => true,
            'already_active' => $alreadyActive,
        ];
    }

    /**
     * Ищет запись синтеза по `(document_version_id, analysis_run_id)` с partition pruning
     * при известном `$preferredEpochMonth` и безопасным fallback по партициям.
     *
     * @return CandidateRecord|null
     */
    public function findCandidateForRun(
        int $documentVersionId,
        ProcessUuid $analysisRunId,
        ?string $preferredEpochMonth = null,
    ): ?array {
        if ($documentVersionId <= 0) {
            throw new InvalidArgumentException('documentVersionId must be positive.');
        }

        $connection = DB::connection($this->connection);
        $baseSql = <<<'SQL'
            SELECT id, epoch_month::text AS epoch_month, document_version_id, analysis_run_id,
                   subject_kind_id, subject_id, document_id, procurement_id, recipe_hash, content_sha256,
                   step, schema_version, state, is_active,
                   sections_summary::text AS sections_summary,
                   pii_state, payload_storage, payload_inline::text AS payload_inline,
                   payload_disk, payload_ref, payload_byte_offset, payload_byte_length,
                   payload_sha256, payload_bytes
            FROM intel_document_syntheses
            WHERE document_version_id = ?
              AND analysis_run_id = ?
              AND tenant_id IS NULL
              AND redacted_at IS NULL
            SQL;

        $row = null;
        if ($preferredEpochMonth !== null) {
            self::assertValidEpochMonth($preferredEpochMonth);
            $row = $connection->selectOne(
                $baseSql.' AND epoch_month = ? LIMIT 1',
                [$documentVersionId, $analysisRunId->value, $preferredEpochMonth],
            );
        }

        if ($row === null) {
            $row = $connection->selectOne(
                $baseSql.' ORDER BY epoch_month DESC LIMIT 1',
                [$documentVersionId, $analysisRunId->value],
            );
        }

        if ($row === null) {
            return null;
        }

        $attrs = self::rowArray($row);
        $inlineJson = self::nullableString($attrs, 'payload_inline');
        $inlinePayload = null;
        if ($inlineJson !== null) {
            $decodedInline = json_decode($inlineJson, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decodedInline)) {
                /** @var array<string, mixed> $inlinePayload */
                $inlinePayload = $decodedInline;
            }
        }

        return [
            'synthesis_id' => new ProcessUuid(self::reqString($attrs, 'id')),
            'document_id' => self::reqInt($attrs, 'document_id'),
            'procurement_id' => self::nullableInt($attrs, 'procurement_id'),
            'subject_kind' => SubjectKindCode::from(self::reqInt($attrs, 'subject_kind_id')),
            'subject_id' => self::reqInt($attrs, 'subject_id'),
            'recipe_hash' => new ContentHash(strtolower(trim(self::reqString($attrs, 'recipe_hash')))),
            'content_sha256' => new ContentHash(strtolower(trim(self::reqString($attrs, 'content_sha256')))),
            'epoch_month' => self::reqString($attrs, 'epoch_month'),
            'document_version_id' => self::reqInt($attrs, 'document_version_id'),
            'analysis_run_id' => new ProcessUuid(self::reqString($attrs, 'analysis_run_id')),
            'step' => AnalysisStep::from(self::reqString($attrs, 'step')),
            'schema_version' => self::reqString($attrs, 'schema_version'),
            'sections_summary' => self::decodeSectionsSummary(self::reqString($attrs, 'sections_summary')),
            'pii_state' => PiiStateCode::from(self::reqInt($attrs, 'pii_state')),
            'state' => SynthesisStateCode::from(self::reqInt($attrs, 'state')),
            'is_active' => self::reqBool($attrs, 'is_active'),
            'payload_storage' => PayloadStorageCode::from(self::reqInt($attrs, 'payload_storage')),
            'payload_inline' => $inlinePayload,
            'payload_disk' => self::nullableString($attrs, 'payload_disk'),
            'payload_ref' => self::nullableString($attrs, 'payload_ref'),
            'payload_byte_offset' => self::nullableInt($attrs, 'payload_byte_offset'),
            'payload_byte_length' => self::nullableInt($attrs, 'payload_byte_length'),
            'payload_sha256' => new ContentHash(strtolower(trim(self::reqString($attrs, 'payload_sha256')))),
            'payload_bytes' => self::reqInt($attrs, 'payload_bytes'),
        ];
    }

    /**
     * Для S3-кандидата проверяет доступность и целостность объекта через `AnalysisPayloadStore`
     * до активации в `agelto_intel` (для `inline` обращений к S3 не выполняется).
     *
     * @param  CandidateRecord  $candidate
     */
    public function verifyExternalPayload(array $candidate): void
    {
        if ($candidate['payload_storage'] !== PayloadStorageCode::S3) {
            return;
        }

        $ref = new StoredPayloadRef(
            storage: $candidate['payload_storage'],
            inlinePayload: null,
            disk: $candidate['payload_disk'],
            ref: $candidate['payload_ref'],
            byteOffset: $candidate['payload_byte_offset'],
            byteLength: $candidate['payload_byte_length'],
            sha256: $candidate['payload_sha256']->hex,
            bytes: $candidate['payload_bytes'],
        );

        $this->payloadStore->get($ref);
    }

    /**
     * Записывает обратную ссылку `core_analysis_id` на квитанцию `agelto.prc_ai_analyses.id`
     * строго после commit транзакции основной БД (fail-open).
     */
    public function linkCoreAnalysisId(string $epochMonth, ProcessUuid $synthesisId, int $coreAnalysisId): void
    {
        self::assertValidEpochMonth($epochMonth);
        if ($coreAnalysisId <= 0) {
            return;
        }

        DB::connection($this->connection)->update(<<<'SQL'
            UPDATE intel_document_syntheses
            SET core_analysis_id = ?
            WHERE epoch_month = ?
              AND id = ?
              AND tenant_id IS NULL
              AND core_analysis_id IS NULL
            SQL, [$coreAnalysisId, $epochMonth, $synthesisId->value]);
    }

    /**
     * Читает активный синтез для версии документа вместе с секциями (`intel_document_sections`)
     * и проверенным payload через `AnalysisPayloadStore` (используется `04.1` и `04.2`).
     *
     * @return ActiveSynthesisRead|null
     */
    public function findActiveForVersion(
        int $documentVersionId,
        ?string $epochMonth = null,
        AnalysisStep $step = AnalysisStep::Extraction,
        bool $includePayload = true,
    ): ?array {
        if ($documentVersionId <= 0) {
            throw new InvalidArgumentException('documentVersionId must be positive.');
        }

        $connection = DB::connection($this->connection);
        $bindings = [$documentVersionId, $step->value];
        $epochClause = '';
        if ($epochMonth !== null) {
            self::assertValidEpochMonth($epochMonth);
            $epochClause = 'AND epoch_month = ?';
            $bindings[] = $epochMonth;
        }

        $row = $connection->selectOne(<<<SQL
            SELECT id, epoch_month::text AS epoch_month, subject_kind_id, subject_id,
                   procurement_id, lot_id, document_id, document_version_id,
                   content_sha256, structural_fingerprint, analysis_run_id, core_analysis_id,
                   step, schema_version, recipe_hash, state, is_active,
                   sections_summary::text AS sections_summary,
                   coverage::text AS coverage,
                   pii_state, redactor_version,
                   payload_storage, payload_inline::text AS payload_inline,
                   payload_disk, payload_ref, payload_byte_offset, payload_byte_length,
                   payload_sha256, payload_bytes,
                   source_observed_at::text AS source_observed_at,
                   published_at::text AS published_at
            FROM intel_document_syntheses
            WHERE document_version_id = ?
              AND step = ?
              AND tenant_id IS NULL
              AND is_active = true
              AND redacted_at IS NULL
              {$epochClause}
            ORDER BY published_at DESC NULLS LAST, epoch_month DESC
            LIMIT 1
            SQL, $bindings);

        if ($row === null) {
            return null;
        }

        $attrs = self::rowArray($row);
        $resolvedEpoch = self::reqString($attrs, 'epoch_month');
        $synthesisId = self::reqString($attrs, 'id');

        $sectionObjects = $connection->select(<<<'SQL'
            SELECT id, section_role_id, span_hash, fragment_span::text AS fragment_span,
                   section_schema, status_id, null_reason_id, estimate_id, source_channel_id,
                   prompt_version, claims_count, issues_count
            FROM intel_document_sections
            WHERE epoch_month = ?
              AND synthesis_id = ?
            ORDER BY section_role_id ASC, id ASC
            SQL, [$resolvedEpoch, $synthesisId]);

        $sections = [];
        foreach ($sectionObjects as $sectionObj) {
            $sec = self::rowArray($sectionObj);
            $decodedSpan = json_decode(self::reqString($sec, 'fragment_span'), true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $fragmentSpan */
            $fragmentSpan = is_array($decodedSpan) ? $decodedSpan : [];
            $sourceChannelId = self::nullableInt($sec, 'source_channel_id');

            $sections[] = [
                'id' => self::reqString($sec, 'id'),
                'role' => SectionRoleCode::from(self::reqInt($sec, 'section_role_id')),
                'span_hash' => strtolower(trim(self::reqString($sec, 'span_hash'))),
                'fragment_span' => $fragmentSpan,
                'section_schema' => self::reqString($sec, 'section_schema'),
                'status' => SectionStatusCode::from(self::reqInt($sec, 'status_id')),
                'null_reason' => self::nullReasonFromStorageCode(self::nullableInt($sec, 'null_reason_id')),
                'estimate_id' => self::nullableInt($sec, 'estimate_id'),
                'source_channel' => $sourceChannelId === null ? null : SourceChannelCode::from($sourceChannelId),
                'prompt_version' => self::reqString($sec, 'prompt_version'),
                'claims_count' => self::reqInt($sec, 'claims_count'),
                'issues_count' => self::reqInt($sec, 'issues_count'),
            ];
        }

        $payloadStorage = PayloadStorageCode::from(self::reqInt($attrs, 'payload_storage'));
        $payloadSha256 = new ContentHash(strtolower(trim(self::reqString($attrs, 'payload_sha256'))));
        $payloadBytes = self::reqInt($attrs, 'payload_bytes');

        $payload = null;
        if ($includePayload) {
            $inlineJson = self::nullableString($attrs, 'payload_inline');
            $inlineDecoded = null;
            if ($inlineJson !== null) {
                $decoded = json_decode($inlineJson, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $inlineDecoded */
                    $inlineDecoded = $decoded;
                }
            }

            $payload = $this->payloadStore->get(new StoredPayloadRef(
                storage: $payloadStorage,
                inlinePayload: $inlineDecoded,
                disk: self::nullableString($attrs, 'payload_disk'),
                ref: self::nullableString($attrs, 'payload_ref'),
                byteOffset: self::nullableInt($attrs, 'payload_byte_offset'),
                byteLength: self::nullableInt($attrs, 'payload_byte_length'),
                sha256: $payloadSha256->hex,
                bytes: $payloadBytes,
            ));
        }

        $decodedCoverage = json_decode(self::reqString($attrs, 'coverage'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $coverage */
        $coverage = is_array($decodedCoverage) ? $decodedCoverage : [];
        $structuralFingerprint = self::nullableString($attrs, 'structural_fingerprint');

        return [
            'synthesis_id' => new ProcessUuid($synthesisId),
            'epoch_month' => $resolvedEpoch,
            'subject_kind' => SubjectKindCode::from(self::reqInt($attrs, 'subject_kind_id')),
            'subject_id' => self::reqInt($attrs, 'subject_id'),
            'procurement_id' => self::nullableInt($attrs, 'procurement_id'),
            'lot_id' => self::nullableInt($attrs, 'lot_id'),
            'document_id' => self::reqInt($attrs, 'document_id'),
            'document_version_id' => self::reqInt($attrs, 'document_version_id'),
            'content_sha256' => new ContentHash(strtolower(trim(self::reqString($attrs, 'content_sha256')))),
            'structural_fingerprint' => $structuralFingerprint !== null ? new ContentHash(strtolower(trim($structuralFingerprint))) : null,
            'analysis_run_id' => new ProcessUuid(self::reqString($attrs, 'analysis_run_id')),
            'core_analysis_id' => self::nullableInt($attrs, 'core_analysis_id'),
            'step' => AnalysisStep::from(self::reqString($attrs, 'step')),
            'schema_version' => self::reqString($attrs, 'schema_version'),
            'recipe_hash' => new ContentHash(strtolower(trim(self::reqString($attrs, 'recipe_hash')))),
            'state' => SynthesisStateCode::from(self::reqInt($attrs, 'state')),
            'is_active' => self::reqBool($attrs, 'is_active'),
            'sections_summary' => self::decodeSectionsSummary(self::reqString($attrs, 'sections_summary')),
            'coverage' => $coverage,
            'pii_state' => PiiStateCode::from(self::reqInt($attrs, 'pii_state')),
            'redactor_version' => self::reqInt($attrs, 'redactor_version'),
            'payload_storage' => $payloadStorage,
            'payload_ref' => self::nullableString($attrs, 'payload_ref'),
            'payload_sha256' => $payloadSha256,
            'payload_bytes' => $payloadBytes,
            'source_observed_at' => self::nullableString($attrs, 'source_observed_at'),
            'published_at' => self::nullableString($attrs, 'published_at'),
            'sections' => $sections,
            'payload' => $payload,
        ];
    }

    /**
     * Безопасно загружает синтез по квитанции `intel-pointer/1` для отображения в Filament
     * (`AnalysisResultSection`).
     *
     * Соблюдает `tenant_id IS NULL`, `redacted_at IS NULL`, `pii_state IN (1, 2)` и проверяет
     * совпадение `document_version_id` при передаче `$expectedDocumentVersionId`.
     * При недоступности БД `intel`, отсутствии записи или удалённом/повреждённом S3 payload
     * возвращает degraded-структуру без исключения 500.
     *
     * @return TechSpecReviewPayload
     */
    public function loadForAnalysisView(
        IntelPointerProjection $pointer,
        ?int $expectedDocumentVersionId = null,
    ): array {
        try {
            $connection = DB::connection($this->connection);
            $row = $connection->selectOne(<<<'SQL'
                SELECT id, epoch_month::text AS epoch_month, document_version_id,
                       schema_version, state, is_active,
                       sections_summary::text AS sections_summary,
                       coverage::text AS coverage,
                       pii_state, redactor_version,
                       payload_storage, payload_inline::text AS payload_inline,
                       payload_disk, payload_ref, payload_byte_offset, payload_byte_length,
                       payload_sha256, payload_bytes,
                       source_observed_at::text AS source_observed_at,
                       published_at::text AS published_at
                FROM intel_document_syntheses
                WHERE epoch_month = ?
                  AND id = ?
                  AND tenant_id IS NULL
                  AND redacted_at IS NULL
                LIMIT 1
                SQL, [$pointer->epochMonth, $pointer->synthesisId->value]);

            if ($row === null) {
                return self::degradedAnalysisView(
                    pointer: $pointer,
                    status: 'missing',
                    error: 'Запись синтеза отсутствует в базе обзоров (agelto_intel) или отозвана по 152-ФЗ.',
                );
            }

            $attrs = self::rowArray($row);
            $documentVersionId = self::reqInt($attrs, 'document_version_id');
            if ($expectedDocumentVersionId !== null && $documentVersionId !== $expectedDocumentVersionId) {
                return self::degradedAnalysisView(
                    pointer: $pointer,
                    status: 'missing',
                    error: 'Ссылка указывает на другую версию документа и скрыта проверкой принадлежности.',
                );
            }

            $piiState = PiiStateCode::from(self::reqInt($attrs, 'pii_state'));
            if (! $piiState->isPublishable()) {
                return self::degradedAnalysisView(
                    pointer: $pointer,
                    status: 'missing',
                    error: 'Синтез не прошёл проверку обезличивания (152-ФЗ) и не может быть показан.',
                );
            }

            $resolvedEpoch = self::reqString($attrs, 'epoch_month');
            $synthesisId = self::reqString($attrs, 'id');
            $sectionObjects = $connection->select(<<<'SQL'
                SELECT id, section_role_id, span_hash, fragment_span::text AS fragment_span,
                       section_schema, status_id, null_reason_id, estimate_id, source_channel_id,
                       prompt_version, claims_count, issues_count
                FROM intel_document_sections
                WHERE epoch_month = ?
                  AND synthesis_id = ?
                ORDER BY section_role_id ASC, id ASC
                SQL, [$resolvedEpoch, $synthesisId]);

            $sections = [];
            foreach ($sectionObjects as $sectionObj) {
                $sec = self::rowArray($sectionObj);
                $decodedSpan = json_decode(self::reqString($sec, 'fragment_span'), true, 512, JSON_THROW_ON_ERROR);
                /** @var array<string, mixed> $fragmentSpan */
                $fragmentSpan = is_array($decodedSpan) ? $decodedSpan : [];
                $sourceChannelId = self::nullableInt($sec, 'source_channel_id');

                $sections[] = [
                    'id' => self::reqString($sec, 'id'),
                    'role' => SectionRoleCode::from(self::reqInt($sec, 'section_role_id')),
                    'span_hash' => strtolower(trim(self::reqString($sec, 'span_hash'))),
                    'fragment_span' => $fragmentSpan,
                    'section_schema' => self::reqString($sec, 'section_schema'),
                    'status' => SectionStatusCode::from(self::reqInt($sec, 'status_id')),
                    'null_reason' => self::nullReasonFromStorageCode(self::nullableInt($sec, 'null_reason_id')),
                    'estimate_id' => self::nullableInt($sec, 'estimate_id'),
                    'source_channel' => $sourceChannelId === null ? null : SourceChannelCode::from($sourceChannelId),
                    'prompt_version' => self::reqString($sec, 'prompt_version'),
                    'claims_count' => self::reqInt($sec, 'claims_count'),
                    'issues_count' => self::reqInt($sec, 'issues_count'),
                ];
            }

            $sectionsSummary = self::decodeSectionsSummary(self::reqString($attrs, 'sections_summary'));
            $decodedCoverage = json_decode(self::reqString($attrs, 'coverage'), true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $coverage */
            $coverage = is_array($decodedCoverage) ? $decodedCoverage : [];
            $payloadStorage = PayloadStorageCode::from(self::reqInt($attrs, 'payload_storage'));
            $payloadSha256 = new ContentHash(strtolower(trim(self::reqString($attrs, 'payload_sha256'))));
            $payloadBytes = self::reqInt($attrs, 'payload_bytes');
            $redactorVersion = self::reqInt($attrs, 'redactor_version');
            $isActive = self::reqBool($attrs, 'is_active');
            $state = SynthesisStateCode::from(self::reqInt($attrs, 'state'));
            $sourceObservedAt = self::nullableString($attrs, 'source_observed_at');
            $publishedAt = self::nullableString($attrs, 'published_at');
            $schemaVersion = self::reqString($attrs, 'schema_version');
            $payloadRef = self::nullableString($attrs, 'payload_ref');

            try {
                $inlineJson = self::nullableString($attrs, 'payload_inline');
                $inlineDecoded = null;
                if ($inlineJson !== null) {
                    $decoded = json_decode($inlineJson, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        /** @var array<string, mixed> $inlineDecoded */
                        $inlineDecoded = $decoded;
                    }
                }

                $payload = $this->payloadStore->get(new StoredPayloadRef(
                    storage: $payloadStorage,
                    inlinePayload: $inlineDecoded,
                    disk: self::nullableString($attrs, 'payload_disk'),
                    ref: $payloadRef,
                    byteOffset: self::nullableInt($attrs, 'payload_byte_offset'),
                    byteLength: self::nullableInt($attrs, 'payload_byte_length'),
                    sha256: $payloadSha256->hex,
                    bytes: $payloadBytes,
                ));
            } catch (Throwable) {
                return self::degradedAnalysisView(
                    pointer: $pointer,
                    status: 'payload_unavailable',
                    error: 'Полный текст обзора недоступен в хранилище; показаны сводные метаданные секций.',
                    documentVersionId: $documentVersionId,
                    redactorVersion: $redactorVersion,
                    isActive: $isActive,
                    state: $state,
                    sourceObservedAt: $sourceObservedAt,
                    publishedAt: $publishedAt,
                    sectionsSummary: $sectionsSummary,
                    coverage: $coverage,
                    sections: $sections,
                );
            }

            return [
                'status' => 'loaded',
                'error' => null,
                'synthesis_id' => new ProcessUuid($synthesisId),
                'epoch_month' => $resolvedEpoch,
                'document_version_id' => $documentVersionId,
                'schema_version' => $schemaVersion,
                'pii_state' => $piiState,
                'redactor_version' => $redactorVersion,
                'payload_storage' => $payloadStorage,
                'payload_ref' => $payloadRef,
                'payload_sha256' => $payloadSha256,
                'is_active' => $isActive,
                'state' => $state,
                'source_observed_at' => $sourceObservedAt,
                'published_at' => $publishedAt,
                'sections_summary' => $sectionsSummary,
                'coverage' => $coverage,
                'sections' => $sections,
                'payload' => $payload,
            ];
        } catch (Throwable) {
            return self::degradedAnalysisView(
                pointer: $pointer,
                status: 'unavailable',
                error: 'Хранилище обзоров (agelto_intel) временно недоступно; показаны сводные метаданные квитанции.',
            );
        }
    }

    /**
     * @param  'missing'|'unavailable'|'payload_unavailable'  $status
     * @param  list<SectionSummaryEntry>  $sectionsSummary
     * @param  array<string, mixed>  $coverage
     * @param  list<array{
     *     id: string,
     *     role: SectionRoleCode,
     *     span_hash: string,
     *     fragment_span: array<string, mixed>,
     *     section_schema: string,
     *     status: SectionStatusCode,
     *     null_reason: ?NullReason,
     *     estimate_id: ?int,
     *     source_channel: ?SourceChannelCode,
     *     prompt_version: string,
     *     claims_count: int,
     *     issues_count: int
     * }>  $sections
     * @return TechSpecReviewPayload
     */
    private static function degradedAnalysisView(
        IntelPointerProjection $pointer,
        string $status,
        string $error,
        ?int $documentVersionId = null,
        ?int $redactorVersion = null,
        ?bool $isActive = null,
        ?SynthesisStateCode $state = null,
        ?string $sourceObservedAt = null,
        ?string $publishedAt = null,
        array $sectionsSummary = [],
        array $coverage = [],
        array $sections = [],
    ): array {
        return [
            'status' => $status,
            'error' => $error,
            'synthesis_id' => $pointer->synthesisId,
            'epoch_month' => $pointer->epochMonth,
            'document_version_id' => $documentVersionId,
            'schema_version' => $pointer->schemaVersion,
            'pii_state' => $pointer->piiState,
            'redactor_version' => $redactorVersion,
            'payload_storage' => $pointer->payloadStorage,
            'payload_ref' => $pointer->payloadRef,
            'payload_sha256' => $pointer->payloadSha256,
            'is_active' => $isActive,
            'state' => $state,
            'source_observed_at' => $sourceObservedAt,
            'published_at' => $publishedAt,
            'sections_summary' => $sectionsSummary !== [] ? $sectionsSummary : $pointer->sectionsSummary,
            'coverage' => $coverage,
            'sections' => $sections,
            'payload' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return array{0: list<SectionSummaryEntry>, 1: list<NormalizedSectionRow>}
     */
    private function normalizeSections(string $synthesisId, array $sections): array
    {
        $summary = [];
        $rows = [];

        foreach ($sections as $section) {
            $roleKey = is_string($section['role'] ?? null) ? $section['role'] : throw new InvalidArgumentException('Section role must be a string.');
            $role = SectionRoleCode::fromKey($roleKey);

            $statusKey = is_string($section['status'] ?? null) ? $section['status'] : throw new InvalidArgumentException('Section status must be a string.');
            $status = SectionStatusCode::fromKey($statusKey);

            $sectionSchema = is_string($section['schema'] ?? null) ? $section['schema'] : throw new InvalidArgumentException('Section schema must be a string.');

            $fragmentSpan = is_array($section['fragment_span'] ?? null) ? $section['fragment_span'] : [];
            $fragmentSpanJson = CanonicalJson::encode($fragmentSpan === [] ? (object) [] : $fragmentSpan);

            $spanHash = is_string($section['span_hash'] ?? null)
                ? (new ContentHash($section['span_hash']))->hex
                : ContentHash::of($fragmentSpanJson)->hex;

            $nullReasonId = null;
            if (is_string($section['null_reason'] ?? null)) {
                $nullReasonId = NullReason::from($section['null_reason'])->storageCode();
            }

            $estimateId = is_int($section['estimate_id'] ?? null) ? $section['estimate_id'] : null;

            $sourceChannelId = null;
            if (is_string($section['source_channel'] ?? null)) {
                $sourceChannelId = SourceChannelCode::fromKey($section['source_channel'])->value;
            }

            $promptVersion = is_string($section['prompt_version'] ?? null) && trim($section['prompt_version']) !== ''
                ? trim($section['prompt_version'])
                : 'unspecified';

            $payload = is_array($section['payload'] ?? null) ? $section['payload'] : null;
            $claimsCount = is_int($section['claims_count'] ?? null)
                ? $section['claims_count']
                : (is_array($payload['claims'] ?? null) ? count($payload['claims']) : 0);
            $issuesCount = is_int($section['issues_count'] ?? null)
                ? $section['issues_count']
                : (is_array($payload['issues'] ?? null) ? count($payload['issues']) : 0);

            $sectionId = ProcessUuid::derived(sprintf(
                'intel-section:%s:%d:%s:%s',
                $synthesisId,
                $role->value,
                $sectionSchema,
                $spanHash,
            ))->value;

            $summary[] = [
                'role' => $role->key(),
                'schema' => $sectionSchema,
                'status' => $status->key(),
                'claims_count' => $claimsCount,
                'issues_count' => $issuesCount,
            ];

            $rows[] = [
                'id' => $sectionId,
                'role_id' => $role->value,
                'role_key' => $role->key(),
                'span_hash' => $spanHash,
                'fragment_span_json' => $fragmentSpanJson,
                'section_schema' => $sectionSchema,
                'status_id' => $status->value,
                'status_key' => $status->key(),
                'null_reason_id' => $nullReasonId,
                'estimate_id' => $estimateId,
                'source_channel_id' => $sourceChannelId,
                'prompt_version' => $promptVersion,
                'claims_count' => $claimsCount,
                'issues_count' => $issuesCount,
            ];
        }

        return [$summary, $rows];
    }

    /**
     * @param  list<NormalizedSectionRow>  $sectionRows
     */
    private function syncSectionsLocked(
        Connection $connection,
        string $epochMonth,
        string $synthesisId,
        array $sectionRows,
    ): void {
        if ($sectionRows === []) {
            $connection->delete(
                'DELETE FROM intel_document_sections WHERE epoch_month = ? AND synthesis_id = ?',
                [$epochMonth, $synthesisId],
            );

            return;
        }

        $keptIds = [];
        foreach ($sectionRows as $section) {
            $row = $connection->selectOne(<<<'SQL'
                INSERT INTO intel_document_sections (
                    epoch_month, id, synthesis_id, section_role_id, span_hash, fragment_span,
                    section_schema, status_id, null_reason_id, estimate_id, source_channel_id,
                    prompt_version, claims_count, issues_count
                ) VALUES (
                    ?, ?, ?, ?, ?, ?::jsonb,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?
                )
                ON CONFLICT (epoch_month, synthesis_id, section_role_id, section_schema, span_hash)
                DO UPDATE SET
                    fragment_span = EXCLUDED.fragment_span,
                    status_id = EXCLUDED.status_id,
                    null_reason_id = EXCLUDED.null_reason_id,
                    estimate_id = EXCLUDED.estimate_id,
                    source_channel_id = EXCLUDED.source_channel_id,
                    prompt_version = EXCLUDED.prompt_version,
                    claims_count = EXCLUDED.claims_count,
                    issues_count = EXCLUDED.issues_count
                RETURNING id
                SQL, [
                $epochMonth,
                $section['id'],
                $synthesisId,
                $section['role_id'],
                $section['span_hash'],
                $section['fragment_span_json'],
                $section['section_schema'],
                $section['status_id'],
                $section['null_reason_id'],
                $section['estimate_id'],
                $section['source_channel_id'],
                $section['prompt_version'],
                $section['claims_count'],
                $section['issues_count'],
            ]);

            if ($row !== null) {
                $keptIds[] = self::reqString(self::rowArray($row), 'id');
            }
        }

        $placeholders = implode(', ', array_fill(0, count($keptIds), '?'));
        $connection->delete(
            "DELETE FROM intel_document_sections WHERE epoch_month = ? AND synthesis_id = ? AND id NOT IN ({$placeholders})",
            [$epochMonth, $synthesisId, ...$keptIds],
        );
    }

    private function assertSingleActiveInvariant(
        Connection $connection,
        string $epochMonth,
        int $documentVersionId,
        AnalysisStep $step,
    ): void {
        $countRow = $connection->selectOne(<<<'SQL'
            SELECT count(*) AS active_count
            FROM intel_document_syntheses
            WHERE epoch_month = ?
              AND document_version_id = ?
              AND step = ?
              AND tenant_id IS NULL
              AND is_active = true
              AND redacted_at IS NULL
            SQL, [$epochMonth, $documentVersionId, $step->value]);

        $activeCount = $countRow === null ? 0 : self::reqInt(self::rowArray($countRow), 'active_count');
        if ($activeCount !== 1) {
            throw new LogicException("Intel synthesis active invariant violated: expected 1 active row, got {$activeCount}.");
        }
    }

    /**
     * @return list<SectionSummaryEntry>
     */
    private static function decodeSectionsSummary(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            return [];
        }

        $summary = [];
        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $role = $entry['role'] ?? null;
            $schema = $entry['schema'] ?? null;
            $status = $entry['status'] ?? null;
            $claims = $entry['claims_count'] ?? 0;
            $issues = $entry['issues_count'] ?? 0;
            if (! is_string($role) || ! is_string($schema) || ! is_string($status) || ! is_int($claims) || ! is_int($issues)) {
                continue;
            }
            $summary[] = [
                'role' => $role,
                'schema' => $schema,
                'status' => $status,
                'claims_count' => $claims,
                'issues_count' => $issues,
            ];
        }

        return $summary;
    }

    private static function nullReasonFromStorageCode(?int $code): ?NullReason
    {
        return match ($code) {
            null => null,
            1 => NullReason::NotRead,
            2 => NullReason::NotStated,
            3 => NullReason::NotApplicable,
            4 => NullReason::Conflict,
            default => throw new InvalidArgumentException("Unknown NullReason storage code: {$code}."),
        };
    }

    private static function assertValidEpochMonth(string $value): void
    {
        if (preg_match('/^(\d{4})-(\d{2})-01$/D', $value, $matches) !== 1
            || ! checkdate((int) $matches[2], 1, (int) $matches[1])) {
            throw new InvalidArgumentException("epochMonth must be a valid YYYY-MM-01 date, got '{$value}'.");
        }
    }

    /** @return array<string, mixed> */
    private static function rowArray(mixed $row): array
    {
        if (! is_object($row)) {
            throw new LogicException('Expected stdClass row from intel database.');
        }

        /** @var array<string, mixed> $attrs */
        $attrs = get_object_vars($row);

        return $attrs;
    }

    /** @param array<string, mixed> $row */
    private static function reqString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (! is_string($value)) {
            throw new LogicException("Expected string column '{$key}' from intel database.");
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new LogicException("Expected nullable string column '{$key}' from intel database.");
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function reqInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new LogicException("Expected integer column '{$key}' from intel database.");
    }

    /** @param array<string, mixed> $row */
    private static function nullableInt(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return self::reqInt($row, $key);
    }

    /** @param array<string, mixed> $row */
    private static function reqBool(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 't' || $value === 'true' || $value === 1 || $value === '1') {
            return true;
        }
        if ($value === 'f' || $value === 'false' || $value === 0 || $value === '0') {
            return false;
        }

        throw new LogicException("Expected boolean column '{$key}' from intel database.");
    }
}
