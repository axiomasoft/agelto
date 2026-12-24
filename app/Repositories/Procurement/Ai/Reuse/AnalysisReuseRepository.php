<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Reuse;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Support\Database\PostgresBulkInserter;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisReuseRepository
{
    private const int BATCH_ESTIMATES = 16;

    private const int BATCH_ITEMS = 1000;

    // Повтор результата целого файла обошёл бы допуск каждой области.
    // В том числе нельзя отдавать решение родителя ignore/retain без его дочерних запусков.
    // Слепок без файла требует собственной актуальной квитанции и проверки отзыва.
    private const string NO_REGIONS = <<<'SQL'
        NOT starts_with(r.requested_reason,'prepared_ir:') AND
        NOT EXISTS (SELECT FROM prc_region_runs b WHERE b.parent_run_id=r.id OR b.analysis_run_id=r.id)
        SQL;

    private const string NOT_REJECTED = <<<'SQL'
        NOT EXISTS (
            SELECT 1 FROM prc_ai_analyses a
            WHERE a.analysis_run_id = r.id AND a.review_status = 'rejected'
        )
        SQL;

    /**
     * Даже при windowed_structured после скрининга модель может получить оригинал.
     * Сравниваем и исходные байты, и представление. Прежние копии не служат
     * источниками, поскольку до введения этой проверки они могли перенять чужой результат.
     *
     * D04 риск #2:
     * - Extract-reuse разрешён строго для `document_type = 'estimate'`;
     * - Версия `section_manifest` и версии промптов по ролям обязаны совпадать.
     *
     * @param  array<string, string>  $rolePromptVersions
     */
    public function findSource(
        AnalysisRunSnapshot $target,
        string $verifierVersion,
        ?string $sectionManifestVersion = null,
        array $rolePromptVersions = [],
    ): ?LedgerRow {
        $notRejected = self::NOT_REJECTED;
        $noRegions = self::NO_REGIONS;
        $extraClauses = '';
        $bindings = [
            $target->documentVersionId,
            $target->representationId,
            $target->recipe->hash->hex,
            AnalysisRecipe::CODEC_VERSION,
            $verifierVersion,
            $target->representationHash->hex,
            AiDocumentType::Estimate->value,
            PositionManifest::ALGORITHM,
        ];

        if (config()->boolean('intel.ir.enabled') && config()->boolean('intel.ir.region_dispatch')) {
            $extraClauses .= "\n               AND NOT EXISTS (SELECT FROM prc_analysis_regions a
                WHERE a.document_version_id=target.id AND a.prepared_hash=encode(target_rep.content_hash,'hex'))";
        }

        if ($sectionManifestVersion !== null) {
            $extraClauses .= "\n               AND prepared.meta->'section_manifest'->>'version' = ?";
            $bindings[] = $sectionManifestVersion;
        }

        if ($rolePromptVersions !== []) {
            ksort($rolePromptVersions, SORT_STRING);
            foreach ($rolePromptVersions as $role => $promptVersion) {
                $extraClauses .= "\n               AND prepared.meta->'section_manifest'->'role_prompt_versions'->>? = ?";
                $bindings[] = (string) $role;
                $bindings[] = $promptVersion;
            }
        }

        $publishedStatus = PublicationStatus::Published->value;
        $kindTextGrid = RepresentationKind::TextGrid->value;
        $dispositionExtract = ScreeningDisposition::Extract->value;
        $dispositionRetain = ScreeningDisposition::Retain->value;
        $dispositionIgnore = ScreeningDisposition::Ignore->value;

        return LedgerRow::one(
            "SELECT r.*, encode(r.publication_digest, 'hex') AS pub_digest_hex
             FROM prc_analysis_runs r
             JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
             JOIN prc_document_versions donor ON donor.id = r.document_version_id
             JOIN prc_document_representations prepared ON prepared.id=r.representation_id
             JOIN prc_document_versions target ON target.id = ?
               AND target.content_hash = donor.content_hash AND target.size_bytes = donor.size_bytes
             LEFT JOIN prc_document_representations target_rep ON target_rep.id = ?
             WHERE r.recipe_hash = decode(?, 'hex')
               AND r.recipe_schema_version = ?
               AND d.recipe_json->'arithmetic'->>'verifier_version' = ?
               AND r.representation_hash = decode(?, 'hex')
               AND COALESCE(prepared.meta->'section_manifest', '{}'::jsonb) = COALESCE(target_rep.meta->'section_manifest', '{}'::jsonb)
               AND donor.id <> target.id
               AND r.reused_from_run_id IS NULL
               AND r.screening_result IS NOT NULL
               AND {$notRejected}
               AND {$noRegions}
               AND (
                   r.screening_disposition IN ('{$dispositionIgnore}', '{$dispositionRetain}')
                   OR (
                       r.screening_disposition = '{$dispositionExtract}'
                       AND r.screening_result->>'document_type' = ?
                       AND (prepared.kind <> '{$kindTextGrid}' AND lower(donor.filename) NOT LIKE '%.pdf'
                            OR (prepared.meta->'position_manifest'->>'schema_version' = '1'
                                AND prepared.meta->'position_manifest'->>'confidence' = 'exact'
                                AND prepared.meta->'position_manifest'->>'algorithm_version' = ?
                                AND prepared.meta->'position_manifest'->>'representation_hash' = encode(prepared.content_hash,'hex')))
                       AND r.publication_status = '{$publishedStatus}'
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
               ){$extraClauses}
             ORDER BY r.id DESC
             LIMIT 1",
            $bindings,
        );
    }

    public function screeningProjection(string $runId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT result::text AS result_json, document_type
             FROM prc_ai_analyses
             WHERE analysis_run_id = ? AND step = '".AnalysisStep::Screening->value."' AND superseded_at IS NULL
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
     * Сначала проверяем прочитанный набор без блокировки другой закупки. После всех
     * записей получателя повторяем проверку под разделяемыми блокировками до commit.
     *
     * @param  list<int>  $estimateIds  В порядке ordinal, как при чтении заголовков.
     */
    public function confirmsSource(
        ProcessUuid $runId,
        int $versionId,
        ScreeningDisposition $disposition,
        ?ContentHash $digest,
        array $estimateIds,
        bool $beforeCommit = false,
    ): bool {
        CallerTransaction::require('Reused analysis source verification');

        $lock = $beforeCommit ? 'FOR SHARE SKIP LOCKED' : '';
        $runLock = $beforeCommit ? ' FOR SHARE OF r SKIP LOCKED' : '';
        if ($disposition === ScreeningDisposition::Extract) {
            if ($digest === null || $estimateIds === []) {
                return false;
            }
            $condition = "r.screening_disposition = '".ScreeningDisposition::Extract->value."'
               AND r.screening_result->>'document_type' = ?
               AND r.publication_status = '".PublicationStatus::Published->value."' AND r.publication_digest = decode(?, 'hex')
               AND (
                   SELECT bool_and(e.validation_status = 'valid' AND e.document_version_id = r.document_version_id)
                      AND array_agg(e.id ORDER BY e.ordinal) = ?::bigint[]
                   FROM (
                       SELECT id, ordinal, validation_status, document_version_id
                       FROM prc_estimates WHERE analysis_run_id = r.id {$lock}
                   ) e
               )";
            $bindings = [$runId->value, $versionId, AiDocumentType::Estimate->value, $digest->hex, PostgresBulkInserter::pgIntArray($estimateIds)];
        } elseif ($disposition === ScreeningDisposition::Ignore || $disposition === ScreeningDisposition::Retain) {
            if ($digest !== null || $estimateIds !== []) {
                return false;
            }
            $condition = 'r.screening_disposition = ?';
            $bindings = [$runId->value, $versionId, $disposition->value];
        } else {
            return false;
        }

        // Операторское ревью сначала блокирует версию. Новая команда под READ COMMITTED
        // увидит и решение оператора, принятое прямо перед получением этой блокировки.
        if ($beforeCommit && LedgerRow::one(
            'SELECT id FROM prc_document_versions WHERE id = ? FOR SHARE SKIP LOCKED',
            [$versionId],
        ) === null) {
            return false;
        }

        $notRejected = self::NOT_REJECTED;
        $noRegions = self::NO_REGIONS;

        return LedgerRow::one(
            "SELECT r.id FROM prc_analysis_runs r
             WHERE r.id = ? AND r.document_version_id = ? AND r.reused_from_run_id IS NULL AND {$notRejected}
               AND {$noRegions}
               AND {$condition}{$runLock}",
            $bindings,
        ) !== null;
    }

    /**
     * Пять чтений на пакет. Таблицы независимы, поэтому соединение всех дочерних
     * строк перемножило бы разделы, позиции, ресурсы и итоги одной сметы.
     *
     * @param  list<LedgerRow>  $headers
     * @return \Generator<int, EstimateSourceRows>
     */
    public function details(array $headers): \Generator
    {
        foreach ($this->batches($headers) as $batch) {
            $ids = PostgresBulkInserter::pgIntArray(array_map(static fn (LedgerRow $row): int => $row->int('id'), $batch));
            $sections = self::groupByEstimate(
                'SELECT * FROM prc_estimate_sections WHERE estimate_id = ANY(?::bigint[]) ORDER BY estimate_id, position, id', $ids);
            $totals = self::groupByEstimate(
                'SELECT * FROM prc_estimate_totals WHERE estimate_id = ANY(?::bigint[]) ORDER BY estimate_id, position, id', $ids);
            $types = self::groupByEstimate(
                'SELECT * FROM prc_estimate_work_types WHERE estimate_id = ANY(?::bigint[]) ORDER BY estimate_id, position, id', $ids);
            $items = self::groupByEstimate(
                'SELECT * FROM prc_estimate_items WHERE estimate_id = ANY(?::bigint[]) ORDER BY estimate_id, row_index, id', $ids);
            $resources = self::groupByEstimate(
                'SELECT i.estimate_id, r.* FROM prc_estimate_resources r
                 JOIN prc_estimate_items i ON i.id = r.item_id
                 WHERE i.estimate_id = ANY(?::bigint[]) ORDER BY i.estimate_id, i.row_index, r.id', $ids);

            // Выдача в порядке ordinal, локальные номера позиций могут повторяться в разных сметах.
            foreach ($batch as $header) {
                $id = $header->int('id');
                yield new EstimateSourceRows(
                    header: $header, sections: $sections[$id] ?? [], workTypes: $types[$id] ?? [],
                    items: $items[$id] ?? [], resources: $resources[$id] ?? [], totals: $totals[$id] ?? [],
                );
                unset($sections[$id], $types[$id], $items[$id], $resources[$id], $totals[$id]);
            }
        }
    }

    /**
     * Крупную смету и старую запись с неизвестным объёмом читаем отдельно.
     * Оценка числа позиций влияет только на размер пакета, никогда на полноту данных.
     *
     * @param  list<LedgerRow>  $headers
     * @return \Generator<int, non-empty-list<LedgerRow>>
     */
    private function batches(array $headers): \Generator
    {
        $batch = [];
        $size = 0;
        foreach ($headers as $header) {
            $rows = max(1, $header->nullableInt('rows_extracted') ?? self::BATCH_ITEMS);
            if ($batch !== [] && (count($batch) >= self::BATCH_ESTIMATES || $size + $rows > self::BATCH_ITEMS)) {
                yield $batch;
                $batch = [];
                $size = 0;
            }
            $batch[] = $header;
            $size += $rows;
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /** @return array<int, list<LedgerRow>> */
    private static function groupByEstimate(string $sql, string $ids): array
    {
        $grouped = [];
        foreach (LedgerRow::cursor($sql, [$ids]) as $row) {
            $grouped[$row->int('estimate_id')][] = $row;
        }

        return $grouped;
    }

    public function publishLocked(AnalysisRunSnapshot $run, ContentHash $publicationDigest): void
    {
        CallerTransaction::require('Reused analysis publication');
        $updated = DB::update(
            "UPDATE prc_analysis_runs SET publication_status='".PublicationStatus::Published->value."', publication_digest=decode(?, 'hex')
             WHERE id=? AND publication_status='".PublicationStatus::Unpublished->value."' AND generation=?",
            [$publicationDigest->hex, $run->id->value, $run->generation],
        );
        if ($updated !== 1) {
            throw new \LogicException('Reused analysis publication CAS failed.');
        }
    }
}
