<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;

/** Operator review metadata only; accepted data and execution stay with WorkFinalizer. */
final readonly class AnalysisReviewRepository
{
    /** Lock the shared version before its result projection; historical analyses remain reviewable. */
    public function lockForReview(int $analysisId): Analysis
    {
        CallerTransaction::require('Analysis review locks');
        $analysis = Analysis::query()->findOrFail($analysisId);
        DocumentVersion::query()->lockForUpdate()->findOrFail($analysis->document_version_id);

        $locked = Analysis::query()->lockForUpdate()->findOrFail($analysisId);
        if ($locked->document_version_id !== $analysis->document_version_id) {
            throw new \LogicException('Analysis review ancestry changed.');
        }

        return $locked;
    }

    /** @param array<string,mixed> $attributes */
    public function update(Analysis $analysis, array $attributes): void
    {
        if (array_diff(array_keys($attributes), ['review_status', 'reviewed_by', 'reviewed_at', 'operator_comment']) !== []) {
            throw new \InvalidArgumentException('Only operator review metadata may be edited.');
        }
        $analysis->update($attributes);
    }

    /** @param array<string,mixed> $attributes */
    public function storeCorrectionLocked(Analysis $analysis, int $reviewerId, string $uuid, array $attributes): void
    {
        CallerTransaction::require('Analysis review correction');
        $fieldPath = $attributes['field_path'] ?? null;
        $reason = array_key_exists('reason', $attributes)
            ? $attributes['reason']
            : throw new \InvalidArgumentException('Correction reason is required.');
        $content = array_key_exists('content', $attributes)
            ? $attributes['content']
            : throw new \InvalidArgumentException('Correction content is required.');
        $hint = array_key_exists('hint', $attributes) && is_string($attributes['hint']) && trim($attributes['hint']) !== ''
            ? trim($attributes['hint'])
            : null;
        Correction::query()->create([
            'uuid' => $uuid,
            'analysis_id' => $analysis->id,
            'document_type' => $analysis->document_type,
            'field_path' => $fieldPath === '' ? null : $fieldPath,
            'reason' => $reason,
            'content' => $content,
            'hint' => $hint,
            'is_reusable' => (bool) ($attributes['is_reusable'] ?? false),
            'created_by' => $reviewerId,
        ]);
    }

    /**
     * Проверяет сохранность исходного файла и проверенного представления версии документа
     * (для fallback при GC-удалении исходника/представления в карточке анализа).
     *
     * @return array{
     *     original_evicted: bool,
     *     original_available: bool,
     *     representation_available: bool,
     *     representation_evicted: bool,
     *     representation_kind: ?string,
     *     representation_id: ?int
     * }
     */
    public function sourceAvailability(int $documentVersionId, ?int $representationId = null): array
    {
        $versionRow = LedgerRow::one(
            'SELECT v.blob_id, v.storage_path,
                    b.evicted_at IS NOT NULL OR b.deletion_marked_at IS NOT NULL AS blob_evicted,
                    b.id IS NOT NULL AS has_blob
             FROM prc_document_versions v
             LEFT JOIN prc_document_blobs b ON b.id = v.blob_id
             WHERE v.id = ?',
            [$documentVersionId],
        );

        $originalEvicted = false;
        $originalAvailable = false;
        if ($versionRow !== null) {
            $hasBlob = $versionRow->bool('has_blob');
            if ($hasBlob) {
                $originalEvicted = $versionRow->bool('blob_evicted');
                $originalAvailable = ! $originalEvicted;
            } else {
                $originalAvailable = $versionRow->nullableString('storage_path') !== null;
            }
        }

        $repRow = null;
        if ($representationId !== null && $representationId > 0) {
            $repRow = LedgerRow::one(
                'SELECT r.id, r.kind, r.blob_id,
                        b.evicted_at IS NOT NULL OR b.deletion_marked_at IS NOT NULL AS blob_evicted,
                        b.id IS NOT NULL AS has_blob
                 FROM prc_document_representations r
                 LEFT JOIN prc_document_blobs b ON b.id = r.blob_id
                 WHERE r.document_version_id = ? AND r.id = ?
                 LIMIT 1',
                [$documentVersionId, $representationId],
            );
        }

        if ($repRow === null) {
            $repRow = LedgerRow::one(
                'SELECT r.id, r.kind, r.blob_id,
                        b.evicted_at IS NOT NULL OR b.deletion_marked_at IS NOT NULL AS blob_evicted,
                        b.id IS NOT NULL AS has_blob
                 FROM prc_document_representations r
                 LEFT JOIN prc_document_blobs b ON b.id = r.blob_id
                 WHERE r.document_version_id = ?
                 ORDER BY (b.id IS NULL OR (b.evicted_at IS NULL AND b.deletion_marked_at IS NULL)) DESC, r.id DESC
                 LIMIT 1',
                [$documentVersionId],
            );
        }

        $representationAvailable = false;
        $representationEvicted = false;
        $representationKind = null;
        $resolvedRepId = null;

        if ($repRow !== null) {
            $resolvedRepId = $repRow->int('id');
            $representationKind = $repRow->nullableString('kind');
            $repHasBlob = $repRow->bool('has_blob');
            if ($repHasBlob) {
                $representationEvicted = $repRow->bool('blob_evicted');
                $representationAvailable = ! $representationEvicted;
            } else {
                $representationAvailable = true;
            }
        }

        return [
            'original_evicted' => $originalEvicted,
            'original_available' => $originalAvailable,
            'representation_available' => $representationAvailable,
            'representation_evicted' => $representationEvicted,
            'representation_kind' => $representationKind,
            'representation_id' => $resolvedRepId,
        ];
    }
}
