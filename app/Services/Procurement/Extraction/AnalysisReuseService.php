<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Exceptions\Procurement\Ai\AnalysisReuseConflict;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Ai\Reuse\AnalysisReuseRepository;
use App\Repositories\Procurement\Estimate\Publication\EstimateMaterializationRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Publication\ReusedEstimateFactory;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Level B cross-document content-hash reuse of verified completed analyses.
 *
 * Matches original bytes, representation and analysis recipe across procurements/documents.
 * - `ignore`/`retain`: copies screening disposition & projection (`$0` LLM).
 * - `extract` (`published`, all estimates `valid`): materializes canonical estimates via `EstimateMaterializationRepository`
 *   with `provenance_kind = 'reused_content_hash'` and `reused_from_run_id`, preserving procurement ownership.
 */
final readonly class AnalysisReuseService
{
    public const string PROVENANCE_KIND = ReusedEstimateFactory::PROVENANCE_KIND;

    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisResultProjectionRepository $projection,
        private AnalysisPromotionRepository $promotions,
        private EstimateMaterializationRepository $writer,
        private IntentRepository $intents,
        private ProcessTransaction $transactions,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
        private ?EstimateParsingSettings $settings = null,
        private ?RunStoreRepository $runs = null,
        private ?AnalysisPlanRepository $plans = null,
        private AnalysisReuseRepository $reuse = new AnalysisReuseRepository,
    ) {}

    public function isEnabled(): bool
    {
        try {
            $settings = $this->settings ?? app(EstimateParsingSettings::class);

            return $settings->enable_content_hash_reuse;
        } catch (MissingSettings) {
            return true;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read analysis reuse policy from database.', previous: $failure);
        }
    }

    /**
     * Канонический ключ переиспользования анализа (D04 риск #2):
     * включает представление, рецепт, версию манифеста секций и версии промптов по ролям/задачам.
     *
     * @param  array<string, string>  $rolePromptVersions
     */
    public function reuseKey(
        AnalysisRunSnapshot $targetRun,
        ?string $sectionManifestVersion = null,
        array $rolePromptVersions = [],
    ): ContentHash {
        $taskPrompts = [];
        foreach ($targetRun->recipe->tasks->tasks as $task) {
            $purpose = TaskPurpose::fromPurpose($task->purpose)->value;
            $taskPrompts[$purpose] = [
                'prompt_version' => $task->prompt->version,
                'prompt_sha256' => $task->prompt->hash,
                'contract_version' => $task->contractVersion,
            ];
        }
        ksort($taskPrompts, SORT_STRING);

        $normalizedRoles = [];
        foreach ($rolePromptVersions as $role => $version) {
            $normalizedRoles[(string) $role] = $version;
        }
        ksort($normalizedRoles, SORT_STRING);

        return new ContentHash(CanonicalJson::hash([
            'version' => 2,
            'representation_hash' => $targetRun->representationHash->hex,
            'recipe_hash' => $targetRun->recipe->hash->hex,
            'verifier_version' => $targetRun->recipe->arithmetic?->verifierVersion,
            'section_manifest_version' => $sectionManifestVersion,
            'role_prompt_versions' => $normalizedRoles === [] ? (object) [] : $normalizedRoles,
            'task_prompts' => $taskPrompts,
        ]));
    }

    /**
     * @param  array<string, string>  $rolePromptVersions
     */
    public function tryReuse(
        PreparedAnalysisCandidate $candidate,
        AnalysisRunSnapshot $targetRun,
        bool $forceFresh = false,
        bool $manual = false,
        ?ProcessUuid $processRunId = null,
        ?int $actorId = null,
        ?string $sectionManifestVersion = null,
        array $rolePromptVersions = [],
        ?AiDocumentType $expectedDocumentType = null,
    ): bool {
        if ($forceFresh || ! $this->isEnabled()) {
            return false;
        }

        // Старый рецепт не может легализовать результат до введения гейта полноты.
        if ($targetRun->recipe->arithmetic?->verifierVersion !== EstimateArithmeticVerifier::VERSION) {
            return false;
        }
        $source = $this->reuse->findSource(
            $targetRun,
            EstimateArithmeticVerifier::VERSION,
            $sectionManifestVersion,
            $rolePromptVersions,
        );
        if ($source === null) {
            return false;
        }

        $disposition = ScreeningDisposition::tryFrom($source->string('screening_disposition'));
        if ($disposition === null) {
            return false;
        }

        $sourceRunId = new ProcessUuid($source->string('id'));
        $sourceDocVersionId = $source->int('document_version_id');
        $inputMode = AnalysisInputMode::tryFrom($source->string('input_mode')) ?? $targetRun->inputMode;
        $sourceManifest = in_array($source->nullableInt('declared_coverage_schema_version'), [2, 3], true) && $source->nullableString('declared_coverage') !== null
            ? $this->analyses->getRun($sourceRunId)->source
            : null;

        $run = new AnalysisRunSnapshot(
            id: $targetRun->id,
            documentVersionId: $targetRun->documentVersionId,
            representationId: $targetRun->representationId,
            representationHash: $targetRun->representationHash,
            recipe: $targetRun->recipe,
            generation: 1,
            expectedDocumentHeadGeneration: $targetRun->expectedDocumentHeadGeneration,
            expectedAnalysisGeneration: $targetRun->expectedAnalysisGeneration,
            requestedReason: $targetRun->requestedReason,
            source: $sourceManifest,
            runRole: $targetRun->runRole,
            inputMode: $inputMode,
        );

        $screeningMeta = $this->resolveScreeningProjectionInputs($source, $disposition);
        if ($screeningMeta === null) {
            return false;
        }

        if ($expectedDocumentType !== null && $screeningMeta['document_type'] !== $expectedDocumentType) {
            return false;
        }

        $sourceEstimates = [];
        $sourceEstimateIds = [];
        $publicationDigest = null;
        if ($disposition === ScreeningDisposition::Extract) {
            // D04 риск #2: Extract-reuse в v1 запрещён для несметных типов и рецептов с несметными задачами.
            if ($screeningMeta['document_type'] !== AiDocumentType::Estimate
                || ($expectedDocumentType !== null && $expectedDocumentType !== AiDocumentType::Estimate)
                || self::hasNonEstimateExtractionTask($targetRun)) {
                return false;
            }
            $pubHex = $source->nullableString('pub_digest_hex');
            if ($pubHex === null) {
                return false;
            }
            $publicationDigest = new ContentHash($pubHex);
            $estimateRows = $this->reuse->estimates($sourceRunId->value);
            $sourceEstimateIds = array_map(static fn (LedgerRow $row): int => $row->int('id'), $estimateRows);
            try {
                $sourceEstimates = $this->loadCanonicalDocumentsForReuse(
                    $estimateRows, $sourceRunId, $sourceDocVersionId, $run, $candidate,
                );
            } catch (\JsonException) {
                // Нельзя подменять повреждённое происхождение пустым объектом.
                return false;
            }
            if ($sourceEstimates === []) {
                return false;
            }
        }

        return $this->transactions->run(function () use (
            $candidate,
            $run,
            $source,
            $sourceRunId,
            $sourceDocVersionId,
            $sourceEstimateIds,
            $disposition,
            $screeningMeta,
            $sourceEstimates,
            $publicationDigest,
            $manual,
            $processRunId,
            $actorId,
        ): bool {
            if (! $this->reuse->confirmsSource(
                $sourceRunId, $sourceDocVersionId, $disposition, $publicationDigest, $sourceEstimateIds,
            )) {
                return false;
            }

            $started = $this->analyses->startReusedRunLocked(
                documentId: $candidate->documentId,
                run: $run,
                reusedFromRunId: $sourceRunId,
                complexityTier: $source->nullableString('complexity_tier'),
                analysisTrack: $source->nullableString('analysis_track'),
                screeningResultJson: $source->string('screening_result'),
                screeningResultSchemaVersion: $source->int('screening_result_schema_version'),
                screeningDisposition: $disposition->value,
                manual: $manual,
            );

            if (! $started) {
                return false;
            }

            $this->intents->retirePendingLocked(
                StageCode::Screening,
                new SubjectKey(SubjectKind::DocumentVersion, $candidate->documentVersionId),
            );

            $this->projection->screening($run, $screeningMeta['stored'], $screeningMeta['document_type']);

            if ($publicationDigest !== null) {
                if ($run->usesPositionPlan() || $run->inputMode !== AnalysisInputMode::AttachedDocumentDialogue) {
                    $plansRepo = $this->plans ?? app(AnalysisPlanRepository::class);
                    try {
                        $sourcePlans = $plansRepo->plans($this->analyses->getRun($sourceRunId));
                    } catch (PublicationBlocked) {
                        $sourcePlans = null;
                    }
                    if ($sourcePlans !== null) {
                        $plansRepo->copyPlansLocked($sourcePlans, $run);
                    }
                }

                foreach ($sourceEstimates as $estimate) {
                    $this->writer->writeEstimate($estimate);
                }

                $this->reuse->publishLocked($run, $publicationDigest);

                $this->promotions->activateLocked(
                    $this->analyses->getRun($run->id),
                    $publicationDigest,
                    ProcessUuid::derived('auto-publish:'.$run->id->value),
                    null,
                    $this->promotions->currentSelectionRevisionLocked($candidate->documentVersionId) + 1,
                    null,
                    'auto_initial_publish',
                );

                if ($candidate->procurementId !== null) {
                    ($this->deduplicator ?? new ProcurementSiblingDeduplicator)
                        ->deduplicateEstimatesForProcurementLocked($candidate->procurementId);
                }
            }

            if ($processRunId !== null) {
                ($this->runs ?? app(RunStoreRepository::class))->completeCreatedRunLocked(
                    runId: $processRunId,
                    eventId: ProcessUuid::derived('analysis-reuse-close:'.$processRunId->value),
                    projectionMessageId: ProcessUuid::derived('analysis-reuse-close-project:'.$processRunId->value),
                    actor: $actorId === null ? ActorKind::System : ActorKind::Operator,
                    actorId: $actorId,
                );
            }

            // Последняя операция в транзакции. При конфликте откатываем также активацию,
            // проекции и закрытие ручной заявки, включая вложенную точку сохранения.
            if (! $this->reuse->confirmsSource(
                $sourceRunId, $sourceDocVersionId, $disposition, $publicationDigest, $sourceEstimateIds, beforeCommit: true,
            )) {
                throw new AnalysisReuseConflict;
            }

            return true;
        });
    }

    /**
     * @return array{stored: StoredScreeningResult, document_type: AiDocumentType}|null
     */
    private function resolveScreeningProjectionInputs(LedgerRow $source, ScreeningDisposition $disposition): ?array
    {
        if ($disposition === ScreeningDisposition::Review) {
            return null;
        }

        try {
            $rawScreening = json_decode($source->string('screening_result'), associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($rawScreening)) {
                return null;
            }
            $docTypeRaw = $rawScreening['document_type'] ?? null;
            $documentType = is_string($docTypeRaw)
                ? (AiDocumentType::tryFrom($docTypeRaw) ?? AiDocumentType::Unknown)
                : AiDocumentType::Unknown;

            $existingProjection = $this->reuse->screeningProjection($source->string('id'));
            if ($existingProjection !== null) {
                $type = $existingProjection->nullableString('document_type');
                $result = $existingProjection->nullableString('result_json');
                if ($type === null || $result === null) {
                    return null;
                }
                $decoded = json_decode($result, associative: true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    return null;
                }
                $stored = StoredScreeningResult::fromArray(array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY));
                if ($stored->decision->disposition !== $disposition) {
                    return null;
                }

                return ['stored' => $stored, 'document_type' => AiDocumentType::tryFrom($type) ?? $documentType];
            }

            $confidence = is_numeric($rawScreening['confidence'] ?? null) ? (float) $rawScreening['confidence'] : 1.0;
            $summary = is_string($rawScreening['summary'] ?? null) && $rawScreening['summary'] !== '' ? $rawScreening['summary'] : 'Reused screening result';
            $cardinalityRaw = $rawScreening['estimate_cardinality'] ?? null;
            $cardinality = is_string($cardinalityRaw)
                ? (EstimateCardinality::tryFrom($cardinalityRaw) ?? EstimateCardinality::Unknown)
                : EstimateCardinality::Unknown;
            $tags = is_array($rawScreening['tags'] ?? null) ? array_values(array_filter($rawScreening['tags'], 'is_string')) : [];
            $note = is_string($rawScreening['classification_note'] ?? null) ? $rawScreening['classification_note'] : null;

            $reason = match ($disposition) {
                ScreeningDisposition::Ignore => ScreeningDecisionReason::IgnoreRule,
                ScreeningDisposition::Retain => ScreeningDecisionReason::KnownTypeNoAnalyzer,
                ScreeningDisposition::Extract => ScreeningDecisionReason::AnalyzerAvailable,
            };

            return [
                'stored' => new StoredScreeningResult(
                    confidence: $confidence,
                    summary: $summary,
                    estimateCardinality: $cardinality,
                    tags: $tags,
                    classificationNote: $note,
                    pageCountEstimate: null,
                    decision: new ScreeningDecision(
                        disposition: $disposition,
                        reason: $reason,
                        extractionDispatched: $disposition === ScreeningDisposition::Extract,
                    ),
                ),
                'document_type' => $documentType,
            ];
        } catch (\JsonException|\InvalidArgumentException) {
            // Повреждённые данные исключают перенос. При сбое БД решение о новом
            // анализе откладываем до повтора наравне с ошибкой чтения самого прогона.
            return null;
        }
    }

    /**
     * @param  list<LedgerRow>  $estimateRows
     * @return list<CanonicalEstimateDocument>
     */
    private function loadCanonicalDocumentsForReuse(
        array $estimateRows,
        ProcessUuid $sourceRunId,
        int $sourceDocVersionId,
        AnalysisRunSnapshot $targetRun,
        PreparedAnalysisCandidate $candidate,
    ): array {
        // У версии документа и прогона независимые внешние ключи.
        foreach ($estimateRows as $header) {
            if ($header->int('document_version_id') !== $sourceDocVersionId
                || $header->string('validation_status') !== EstimateValidationStatus::Valid->value) {
                return [];
            }
        }

        $factory = new ReusedEstimateFactory($sourceRunId, $sourceDocVersionId, $targetRun, $candidate);
        $documents = [];
        foreach ($this->reuse->details($estimateRows) as $rows) {
            $document = $factory->make($rows);
            if ($document === null) {
                // Ошибка любой связи отменяет весь набор до первой записи.
                return [];
            }
            $documents[] = $document;
        }

        return $documents;
    }

    private static function hasNonEstimateExtractionTask(AnalysisRunSnapshot $run): bool
    {
        foreach ($run->recipe->tasks->tasks as $task) {
            if (in_array(TaskPurpose::fromPurpose($task->purpose), [TaskPurpose::ExtractTechSpecProposal, TaskPurpose::ExtractContractDraft], true)) {
                return true;
            }
        }

        return false;
    }
}
