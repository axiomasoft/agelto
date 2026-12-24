<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Benchmark;

use App\Enums\Procurement\Ai\AiDocumentType;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class HardEstimateCandidateRepository
{
    /** @return iterable<stdClass> */
    public function candidates(): iterable
    {
        return DB::cursor(
            "SELECT
                d.id AS document_id,
                d.procurement_id,
                p.source_identity_value AS procurement_external_id,
                d.title,
                d.extension,
                d.status AS document_status,
                d.source_url,
                v.id AS document_version_id,
                v.filename,
                v.mime,
                v.published_analysis_run_id,
                b.disk AS blob_disk,
                b.object_key AS blob_key,
                b.size_bytes,
                r.kind AS repr_kind,
                r.page_count,
                r.meta->>'ocr_page_ratio' AS ocr_page_ratio,
                e.id AS estimate_id,
                e.rows_extracted,
                e.total_amount::text AS total_amount,
                e.validation_status,
                ar.screening_result->>'document_type' AS screening_doc_type,
                ar.screening_result->>'complexity_tier' AS screening_complexity_tier,
                ar.screening_result->'complexity_signals'->>'requires_raw_pdf_vision' AS screening_requires_vision
             FROM prc_documents d
             LEFT JOIN prc_procurements p ON p.id = d.procurement_id
             JOIN prc_document_versions v ON v.id = d.current_version_id
             LEFT JOIN prc_document_blobs b ON b.id = v.blob_id AND b.deletion_marked_at IS NULL
             LEFT JOIN LATERAL (
                 SELECT kind, page_count, meta
                 FROM prc_document_representations
                 WHERE document_version_id = v.id
                 ORDER BY id DESC
                 LIMIT 1
             ) r ON true
             LEFT JOIN LATERAL (
                 SELECT id, rows_extracted, total_amount, validation_status
                 FROM prc_estimates
                 WHERE document_version_id = v.id
                 ORDER BY id DESC
                 LIMIT 1
             ) e ON true
             LEFT JOIN prc_analysis_runs ar ON ar.id = COALESCE(v.published_analysis_run_id, v.current_analysis_run_id)
             WHERE d.removed_at IS NULL
               AND d.failed_permanently = false
               AND lower(coalesce(d.extension, '')) NOT IN ('zip', 'rar', '7z', 'sig', 'p7s', 'json', 'html', 'txt', 'xml', 'onetoc2', 'bak')
               AND (
                   e.id IS NOT NULL
                   OR ar.screening_result->>'document_type' = '".AiDocumentType::Estimate->value."'
                   OR lower(coalesce(d.extension, '')) IN ('gsfx', 'gge')
                   OR coalesce(d.title, '') ~* '(смет|лср|вор|кс-?[23]|кац|дефект|расч[её]т|объектн|сводн|ссрсс|ведомость объ)'
                   OR coalesce(v.filename, '') ~* '(смет|лср|вор|кс-?[23]|кац|дефект|расч[её]т|объектн|сводн|ссрсс|ведомость объ)'
               )
             ORDER BY (e.id IS NOT NULL) DESC, d.id DESC
             LIMIT 12000"
        );
    }
}
