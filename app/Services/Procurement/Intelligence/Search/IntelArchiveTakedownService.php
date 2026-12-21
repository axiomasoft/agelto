<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Search;

use App\Repositories\Procurement\Intelligence\Search\AgeltoFactSourceRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Сервис неотвратимого 152-ФЗ отзыва в контуре `agelto_intel` (04.3, S04, S11).
 *
 * Последовательность гарантирует:
 * 1. Немедленная фиксация tombstone в `intel_archive_takedowns` (блокирует чтение и конкурирующую переиндексацию).
 * 2. Удаление внешних S3-объектов через `AnalysisPayloadStore::delete()` строго ВНЕ транзакции БД (идемпотентно).
 * 3. Атомарная зачистка `intel_searchable_facts`, `intel_entity_tags`, `intel_review_sentences`,
 *    `intel_document_sections` и обезличивание/отзыв `intel_document_syntheses` (`state=4, is_active=false, redacted_at`).
 * 4. Полная идемпотентность при повторном вызове даже после удаления S3-объектов.
 */
final readonly class IntelArchiveTakedownService
{
    public function __construct(
        private IntelTakedownRepository $takedownRepository = new IntelTakedownRepository,
        private AgeltoFactSourceRepository $sourceRepository = new AgeltoFactSourceRepository,
        private AnalysisPayloadStore $payloadStore = new AnalysisPayloadStore,
    ) {}

    /**
     * Выполняет полный неотвратимый 152-ФЗ отзыв всей закупки в `agelto_intel` и S3.
     *
     * @return array{
     *     procurement_id: int,
     *     document_version_id: ?int,
     *     epoch_month: string,
     *     takedown_recorded: bool,
     *     already_recorded: bool,
     *     s3_objects_deleted: int,
     *     facts_deleted: int,
     *     tags_deleted: int,
     *     review_sentences_deleted: int,
     *     sections_deleted: int,
     *     syntheses_redacted: int
     * }
     */
    public function takedownProcurement(
        int $procurementId,
        ?string $epochMonth = null,
        ?string $reason = null,
    ): array {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }

        $resolvedEpochMonth = $this->resolveEpochMonth($procurementId, $epochMonth);

        // Шаг 1: немедленная запись в intel_archive_takedowns — блокирует чтение и проекцию до удаления S3.
        $recorded = $this->takedownRepository->recordTakedown(
            procurementId: $procurementId,
            epochMonth: $resolvedEpochMonth,
            reason: $reason,
        );

        // Шаг 2: удаление S3-объектов AnalysisPayloadStore строго ВНЕ транзакции БД.
        $externalRefs = $this->takedownRepository->collectExternalPayloadRefs($procurementId);
        $s3Deleted = 0;
        foreach ($externalRefs as $ref) {
            $this->payloadStore->delete($ref);
            $s3Deleted++;
        }

        // Шаг 3: атомарная зачистка всех витрин поиска, тегов, фраз, секций и синтезов.
        $purged = $this->takedownRepository->purgeEntityFromSearchAndSynthesis(
            procurementId: $procurementId,
            documentVersionId: null,
            epochMonthForTakedown: $resolvedEpochMonth,
            recordArchiveTakedown: true,
        );

        return [
            'procurement_id' => $procurementId,
            'document_version_id' => null,
            'epoch_month' => $recorded['epoch_month'],
            'takedown_recorded' => true,
            'already_recorded' => $recorded['already_recorded'],
            's3_objects_deleted' => $s3Deleted,
            'facts_deleted' => $purged['facts_deleted'],
            'tags_deleted' => $purged['tags_deleted'],
            'review_sentences_deleted' => $purged['review_sentences_deleted'],
            'sections_deleted' => $purged['sections_deleted'],
            'syntheses_redacted' => $purged['syntheses_redacted'],
        ];
    }

    /**
     * Выполняет неотвратимый 152-ФЗ отзыв конкретной версии документа (и по умолчанию
     * фиксирует `intel_archive_takedowns` для закупки, чтобы архивные запросы >5 лет
     * немедленно исключили закупку через `ANTI JOIN`).
     *
     * @return array{
     *     procurement_id: int,
     *     document_version_id: int,
     *     epoch_month: string,
     *     takedown_recorded: bool,
     *     already_recorded: bool,
     *     s3_objects_deleted: int,
     *     facts_deleted: int,
     *     tags_deleted: int,
     *     review_sentences_deleted: int,
     *     sections_deleted: int,
     *     syntheses_redacted: int
     * }
     */
    public function takedownDocumentVersion(
        int $procurementId,
        int $documentVersionId,
        ?string $epochMonth = null,
        ?string $reason = null,
        bool $recordProcurementArchiveTakedown = true,
    ): array {
        if ($procurementId <= 0 || $documentVersionId <= 0) {
            throw new InvalidArgumentException('procurementId and documentVersionId must be positive.');
        }

        $resolvedEpochMonth = $this->resolveEpochMonth($procurementId, $epochMonth);
        $alreadyRecorded = false;
        $takedownRecorded = false;

        if ($recordProcurementArchiveTakedown) {
            $recorded = $this->takedownRepository->recordTakedown(
                procurementId: $procurementId,
                epochMonth: $resolvedEpochMonth,
                reason: $reason,
            );
            $resolvedEpochMonth = $recorded['epoch_month'];
            $alreadyRecorded = $recorded['already_recorded'];
            $takedownRecorded = true;
        }

        $externalRefs = $this->takedownRepository->collectExternalPayloadRefs($procurementId, $documentVersionId);
        $s3Deleted = 0;
        foreach ($externalRefs as $ref) {
            $this->payloadStore->delete($ref);
            $s3Deleted++;
        }

        $purged = $this->takedownRepository->purgeEntityFromSearchAndSynthesis(
            procurementId: $procurementId,
            documentVersionId: $documentVersionId,
            epochMonthForTakedown: $recordProcurementArchiveTakedown ? $resolvedEpochMonth : null,
            recordArchiveTakedown: $recordProcurementArchiveTakedown,
        );

        return [
            'procurement_id' => $procurementId,
            'document_version_id' => $documentVersionId,
            'epoch_month' => $resolvedEpochMonth,
            'takedown_recorded' => $takedownRecorded || $purged['takedown_recorded'],
            'already_recorded' => $alreadyRecorded,
            's3_objects_deleted' => $s3Deleted,
            'facts_deleted' => $purged['facts_deleted'],
            'tags_deleted' => $purged['tags_deleted'],
            'review_sentences_deleted' => $purged['review_sentences_deleted'],
            'sections_deleted' => $purged['sections_deleted'],
            'syntheses_redacted' => $purged['syntheses_redacted'],
        ];
    }

    public function isTakedownActive(?int $procurementId = null, ?int $documentVersionId = null): bool
    {
        return $this->takedownRepository->isTakedownActive($procurementId, $documentVersionId);
    }

    private function resolveEpochMonth(int $procurementId, ?string $explicitEpochMonth): string
    {
        if ($explicitEpochMonth !== null) {
            if (preg_match('/^(\d{4})-(\d{2})-01$/D', $explicitEpochMonth, $matches) !== 1
                || ! checkdate((int) $matches[2], 1, (int) $matches[1])) {
                throw new InvalidArgumentException("epoch_month must be YYYY-MM-01, got '{$explicitEpochMonth}'.");
            }

            return $explicitEpochMonth;
        }

        $fromIntel = $this->takedownRepository->resolveEpochMonthForProcurement($procurementId);
        if ($fromIntel !== null) {
            return $fromIntel;
        }

        $snapshot = $this->sourceRepository->loadProcurementSnapshot($procurementId);
        if ($snapshot !== null) {
            return $snapshot['epoch_month'];
        }

        return CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
    }
}
