<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Reuse;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Support\Database\PostgresBulkInserter;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisReuseRepository
{
    /**
     * Даже при windowed_structured после скрининга модель может получить оригинал.
     * Сравниваем и исходные байты, и представление. Прежние копии не служат
     * источниками, поскольку до введения этой проверки они могли перенять чужой результат.
     */
    public function findSource(AnalysisRunSnapshot $target, string $verifierVersion): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT r.*, encode(r.publication_digest, 'hex') AS pub_digest_hex
             FROM prc_analysis_runs r
             JOIN prc_document_versions donor ON donor.id = r.document_version_id
             JOIN prc_document_versions target ON target.id = ?
               AND target.content_hash = donor.content_hash AND target.size_bytes = donor.size_bytes
             WHERE r.recipe_hash = decode(?, 'hex')
               AND r.recipe_schema_version = ?
               AND r.recipe_json->'arithmetic'->>'verifier_version' = ?
               AND r.representation_hash = decode(?, 'hex')
               AND donor.id <> target.id
               AND r.reused_from_run_id IS NULL
               AND r.screening_result IS NOT NULL
               AND (
                   r.screening_disposition IN ('ignore', 'retain')
                   OR (
                       r.screening_disposition = 'extract'
                       AND r.publication_status = 'published'
                       AND r.publication_digest IS NOT NULL
                       AND EXISTS (
                           SELECT 1 FROM prc_estimates e
                           WHERE e.analysis_run_id = r.id AND e.validation_status = 'valid'
                       )
                       AND NOT EXISTS (
                           SELECT 1 FROM prc_estimates e
                           WHERE e.analysis_run_id = r.id
                             AND (e.validation_status <> 'valid' OR e.document_version_id <> donor.id)
                       )
                   )
               )
             ORDER BY r.id DESC
             LIMIT 1",
            [
                $target->documentVersionId,
                $target->recipe->hash->hex,
                AnalysisRecipe::CODEC_VERSION,
                $verifierVersion,
                $target->representationHash->hex,
            ],
        );
    }

    public function screeningProjection(string $runId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT result::text AS result_json, document_type
             FROM prc_ai_analyses
             WHERE analysis_run_id = ? AND step = 'screening' AND superseded_at IS NULL
             ORDER BY id DESC LIMIT 1",
            [$runId],
        );
    }

    /** @return list<LedgerRow> */
    public function estimates(string $runId): array
    {
        return LedgerRow::all('SELECT * FROM prc_estimates WHERE analysis_run_id = ? ORDER BY ordinal ASC', [$runId]);
    }

    /**
     * Повторная сверка в транзакции получателя после чтения всех позиций.
     * Не берём блокировки смет чужой закупки перед её собственным порядком блокировок.
     *
     * @param  list<int>  $estimateIds  В порядке ordinal, как при чтении заголовков.
     */
    public function confirmsPublication(ProcessUuid $runId, int $versionId, ContentHash $digest, array $estimateIds): bool
    {
        CallerTransaction::require('Reused analysis source verification');

        return LedgerRow::one(
            "SELECT r.id FROM prc_analysis_runs r
             JOIN prc_estimates e ON e.analysis_run_id = r.id
             WHERE r.id = ? AND r.document_version_id = ? AND r.publication_status = 'published'
               AND r.publication_digest = decode(?, 'hex') AND r.reused_from_run_id IS NULL
             GROUP BY r.id
             HAVING bool_and(e.validation_status = 'valid' AND e.document_version_id = r.document_version_id)
                AND array_agg(e.id ORDER BY e.ordinal) = ?::bigint[]",
            [$runId->value, $versionId, $digest->hex, PostgresBulkInserter::pgIntArray($estimateIds)],
        ) !== null;
    }

    /** @return list<LedgerRow> */
    public function sections(int $estimateId): array
    {
        return LedgerRow::all('SELECT * FROM prc_estimate_sections WHERE estimate_id = ? ORDER BY position ASC, id ASC', [$estimateId]);
    }

    /** @return list<LedgerRow> */
    public function workTypes(int $estimateId): array
    {
        return LedgerRow::all('SELECT * FROM prc_estimate_work_types WHERE estimate_id = ? ORDER BY position ASC, id ASC', [$estimateId]);
    }

    /** @return list<LedgerRow> */
    public function items(int $estimateId): array
    {
        return LedgerRow::all('SELECT * FROM prc_estimate_items WHERE estimate_id = ? ORDER BY row_index ASC, id ASC', [$estimateId]);
    }

    /** @return list<LedgerRow> */
    public function resources(int $estimateId): array
    {
        return LedgerRow::all(
            'SELECT r.* FROM prc_estimate_resources r
             JOIN prc_estimate_items i ON i.id = r.item_id
             WHERE i.estimate_id = ?
             ORDER BY i.row_index ASC, r.id ASC',
            [$estimateId],
        );
    }

    /** @return list<LedgerRow> */
    public function totals(int $estimateId): array
    {
        return LedgerRow::all('SELECT * FROM prc_estimate_totals WHERE estimate_id = ? ORDER BY position ASC, id ASC', [$estimateId]);
    }

    public function publishLocked(AnalysisRunSnapshot $run, ContentHash $publicationDigest): void
    {
        CallerTransaction::require('Reused analysis publication');
        $updated = DB::update(
            "UPDATE prc_analysis_runs SET publication_status='published', publication_digest=decode(?, 'hex')
             WHERE id=? AND publication_status='unpublished' AND generation=?",
            [$publicationDigest->hex, $run->id->value, $run->generation],
        );
        if ($updated !== 1) {
            throw new \LogicException('Reused analysis publication CAS failed.');
        }
    }
}
