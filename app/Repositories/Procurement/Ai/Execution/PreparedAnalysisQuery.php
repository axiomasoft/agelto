<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Support\Database\PostgresBulkInserter;

/** Один порядок представлений для первого запуска и повтора. Словарь закреплён на время обхода. */
final readonly class PreparedAnalysisQuery
{
    public const int PAGE_SIZE = 50;

    private const string PREFERRED_REPRESENTATION = <<<'SQL'
        AND r.range_key = 'complete' AND r.kind IN ('structured_xml', 'text_grid', 'text')
        AND r.coverage_manifest_schema_version = 1
        AND r.coverage_manifest->'complete' = 'true'::jsonb
        ORDER BY CASE r.kind WHEN 'structured_xml' THEN 1 WHEN 'text_grid' THEN 2 ELSE 3 END, r.id DESC
        LIMIT 1
        SQL;

    /** Вычисляется внутри LIMIT 1 представления, до сортировки и сравнения с курсором. */
    private const string PRIORITY = <<<'SQL'
        CASE
            WHEN r.kind='structured_xml' OR resolved_ext IN ('gge','xml','gsfx','arps') THEN 10
            WHEN resolved_ext IN ('docx','doc','rtf') THEN 80
            WHEN EXISTS (SELECT 1 FROM jsonb_array_elements_text(?::jsonb) AS tok(val) WHERE strpos(normalized_title, tok.val) > 0)
              OR normalized_title ~ ? THEN
                CASE
                    WHEN r.kind='text_grid' OR resolved_ext IN ('xlsx','xls','ods') THEN 20
                    WHEN resolved_ext='pdf' AND is_scanned_pdf THEN 28
                    ELSE 24
                END
            WHEN EXISTS (SELECT 1 FROM jsonb_array_elements_text(?::jsonb) AS tok(val) WHERE strpos(normalized_title, tok.val) > 0) THEN 80
            WHEN strpos(normalized_title, 'техническое задание') > 0
              OR strpos(normalized_title, 'техзадание') > 0
              OR strpos(normalized_title, 'тех. задание') > 0
              OR strpos(normalized_title, 'тех задание') > 0
              OR normalized_title ~ '(^|[[:space:]._\(\[-])(тз|tz)($|[[:space:]._\)\]-])' THEN
                CASE
                    WHEN r.kind='text_grid' OR resolved_ext IN ('xlsx','xls','ods') THEN 33
                    WHEN resolved_ext='pdf' AND is_scanned_pdf THEN 37
                    ELSE 35
                END
            WHEN r.kind='text_grid' OR resolved_ext IN ('xlsx','xls','ods') THEN 50
            WHEN resolved_ext='pdf' AND is_scanned_pdf THEN 58
            ELSE 54
        END
        SQL;

    private string $highTokens;

    private string $lowTokens;

    /**
     * @param  list<string>  $highTokens
     * @param  list<string>  $lowTokens
     */
    public function __construct(array $highTokens, array $lowTokens, private ?string $abbreviationPattern)
    {
        $this->highTokens = json_encode($highTokens, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->lowTokens = json_encode($lowTokens, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return array{representation_id: int, representation_hash: ContentHash, preparation_hash: ContentHash}|null */
    public static function currentRepresentation(int $versionId): ?array
    {
        $row = LedgerRow::one(
            "SELECT r.id, encode(r.content_hash, 'hex') AS hash, encode(r.preparation_recipe_hash, 'hex') AS preparation_hash
             FROM prc_document_representations r WHERE r.document_version_id = ? ".self::PREFERRED_REPRESENTATION,
            [$versionId],
        );

        return $row === null ? null : [
            'representation_id' => $row->int('id'),
            'representation_hash' => new ContentHash($row->string('hash')),
            'preparation_hash' => new ContentHash($row->string('preparation_hash')),
        ];
    }

    /** @return \Generator<int,non-empty-list<PreparedAnalysisCandidate>> */
    public function pages(int $maxPages): \Generator
    {
        $after = null;
        $previousIds = [];
        for ($page = 0; $page < $maxPages; $page++) {
            // Исключаем только предыдущую страницу до расчёта приоритета. Размер SQL-параметра
            // ограничен, а переход через более ранние страницы по-прежнему задаёт курсор.
            $rows = $this->rows(excludeVersionIds: $previousIds, limit: self::PAGE_SIZE + 1, after: $after);
            // Лишняя строка лишь подтверждает продолжение. При следующем чтении снова
            // проверяем доступность версии, включая появившиеся ручные заявки.
            $hasMore = count($rows) > self::PAGE_SIZE;
            if ($hasMore) {
                array_pop($rows);
            }
            if ($rows === []) {
                return;
            }
            $candidates = array_map(self::candidate(...), $rows);
            unset($rows);
            yield $candidates;
            if (! $hasMore) {
                return;
            }
            $after = $candidates[array_key_last($candidates)];
            $previousIds = array_column($candidates, 'documentVersionId');
        }
    }

    /**
     * @param  list<int>  $excludeVersionIds
     * @return list<PreparedAnalysisCandidate>
     */
    public function fetch(
        ?int $versionId = null,
        bool $includeAnalyzed = false,
        array $excludeVersionIds = [],
        int $limit = self::PAGE_SIZE,
        ?PreparedAnalysisCandidate $after = null,
    ): array {
        return array_map(self::candidate(...), $this->rows(
            limit: max(1, min($limit, self::PAGE_SIZE)),
            versionId: $versionId,
            includeAnalyzed: $includeAnalyzed,
            excludeVersionIds: $excludeVersionIds,
            after: $after,
        ));
    }

    /**
     * @param  list<int>  $excludeVersionIds
     * @return list<LedgerRow>
     */
    private function rows(
        int $limit,
        ?int $versionId = null,
        bool $includeAnalyzed = false,
        array $excludeVersionIds = [],
        ?PreparedAnalysisCandidate $after = null,
    ): array {
        // Формат ключа document-analysis:<id>:<uuid>. LIKE исключает NULL до NOT IN.
        $bindings = [$versionId ?? DocumentAnalysisRequestRepository::TRIGGER_PREFIX.'%:%'];
        $filter = $versionId === null
            ? "AND d.status <> 'deduplicated_sibling' AND d.deduplicated_by_document_id IS NULL
               AND d.id::text NOT IN (
                   SELECT split_part(p.trigger_key, ':', 2) FROM prc_process_runs p
                   WHERE p.discovery_outcome='collecting' AND p.cancel_requested_at IS NULL AND p.trigger_key LIKE ?
               )"
            : 'AND v.id=?';
        if (! $includeAnalyzed) {
            $filter .= ' AND v.current_analysis_run_id IS NULL AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL';
        }
        if ($versionId === null && $excludeVersionIds !== []) {
            $filter .= ' AND NOT (v.id = ANY(?::bigint[]))';
            $bindings[] = PostgresBulkInserter::pgIntArray($excludeVersionIds);
        }
        $bindings[] = $this->highTokens;
        $bindings[] = $this->abbreviationPattern;
        $bindings[] = $this->lowTokens;
        $cursor = '';
        if ($after !== null) {
            $cursor = 'WHERE (priority_score, version_id) > (?::int, ?::bigint)';
            $bindings[] = $after->priority;
            $bindings[] = $after->documentVersionId;
        }
        $bindings[] = $limit;

        $preferred = self::PREFERRED_REPRESENTATION;
        $priority = self::PRIORITY;

        return LedgerRow::all(
            "WITH documents AS (
                SELECT d.id AS document_id, d.head_generation, d.platform_id, d.procurement_id,
                       d.title AS document_title, d.extension AS document_extension,
                       v.id AS version_id, v.analysis_generation, b.disk AS file_disk, b.object_key AS file_key,
                       COALESCE(
                           NULLIF(lower(ltrim(trim(d.extension), '.')), ''),
                           CASE WHEN position('.' IN trim(d.title)) > 0
                                THEN lower(regexp_replace(trim(d.title), '^.*[.]', ''))
                                ELSE '' END
                       ) AS resolved_ext,
                       lower(trim(d.title)) AS normalized_title
                FROM prc_documents d
                JOIN prc_document_versions v ON v.id=d.current_version_id AND v.document_id=d.id
                JOIN prc_document_blobs b ON b.id=v.blob_id
                WHERE d.removed_at IS NULL {$filter}
             ), page AS (
                SELECT d.*, chosen.*
                FROM documents d
                CROSS JOIN LATERAL (
                    SELECT r.id AS representation_id, r.kind AS representation_kind,
                           r.content_hash, r.preparation_recipe_hash,
                           {$priority} AS priority_score
                    FROM prc_document_representations r
                    CROSS JOIN LATERAL (SELECT trim(r.meta->>'ocr_page_ratio') AS ratio) ocr
                    CROSS JOIN LATERAL (
                        SELECT CASE WHEN ratio ~ '^[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?$'
                                         AND pg_input_is_valid(ratio, 'double precision')
                                    THEN ratio::double precision > 0.5
                                    ELSE false END AS is_scanned_pdf
                    ) pdf
                    WHERE r.document_version_id=d.version_id {$preferred}
                ) chosen
                {$cursor}
                ORDER BY priority_score, version_id LIMIT ?
             )
             SELECT page.document_id, page.head_generation, page.platform_id, p.code AS platform_code,
                    page.procurement_id, page.document_title, page.document_extension,
                    page.version_id, page.analysis_generation, page.file_disk, page.file_key,
                    page.representation_id, page.representation_kind, page.priority_score,
                    encode(page.content_hash,'hex') AS hash, encode(page.preparation_recipe_hash,'hex') AS preparation_hash
             FROM page
             LEFT JOIN prc_platforms p ON p.id=page.platform_id
             ORDER BY page.priority_score, page.version_id",
            $bindings,
        );
    }

    private static function candidate(LedgerRow $row): PreparedAnalysisCandidate
    {
        return new PreparedAnalysisCandidate(
            documentId: $row->int('document_id'),
            documentVersionId: $row->int('version_id'),
            representationId: $row->int('representation_id'),
            representationHash: new ContentHash($row->string('hash')),
            preparationHash: new ContentHash($row->string('preparation_hash')),
            documentHeadGeneration: $row->int('head_generation'),
            analysisGeneration: $row->int('analysis_generation'),
            platformId: $row->nullableInt('platform_id'),
            procurementId: $row->nullableInt('procurement_id'),
            fileDisk: $row->string('file_disk'),
            fileKey: $row->string('file_key'),
            representationKind: $row->string('representation_kind'),
            documentTitle: $row->string('document_title'),
            documentExtension: $row->nullableString('document_extension'),
            priority: $row->int('priority_score'),
            platformCode: $row->nullableString('platform_code'),
        );
    }
}
