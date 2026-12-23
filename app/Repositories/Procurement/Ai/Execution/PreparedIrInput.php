<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use Illuminate\Support\Facades\DB;

/** Автоматическая очередь при утрате объекта. Для режимов с вложением нужен оригинал. */
final class PreparedIrInput
{
    public const string PREFIX = 'prepared_ir:';

    public static function reason(int $version): ?string
    {
        if (! config()->boolean('intel.ir.enabled')) {
            return null;
        }
        $receipt = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
            ->where('namespace', DocumentIrProof::KEY)->value('payload');

        // Даже просроченная квитанция требует проверки. Не заменять её автозагрузкой.
        return is_string($receipt) ? self::PREFIX.hash('sha256', $receipt) : null;
    }

    public static function matchesLocked(AnalysisRunSnapshot $run): bool
    {
        CallerTransaction::require('Verified IR activation');

        return self::source($run, true) !== null;
    }

    public static function text(AnalysisRunSnapshot $run, bool $planning = false): ?string
    {
        $row = self::source($run, $planning);
        if ($row === null) {
            return null;
        }
        $ir = app(CurrentDocumentIr::class)->read($run->documentVersionId, $row->string('sha'));
        if ($ir === null || $ir->builderVersion !== DocumentIrEnvelope::BUILDER_VERSION
            || ($ir->meta['representation'] ?? null) !== 'text'
            || ($ir->meta['prepare_recipe'] ?? null) !== $run->recipe->preparationHash->hex
            || $ir->ocrQuality !== DocumentIrEnvelope::OCR_NATIVE || ($ir->meta['gaps'] ?? null) !== []
            || ! in_array($ir->sourceExt, ['txt', 'rtf', 'doc', 'docx', 'odt'], true)
            || $row->string('unit') !== ($ir->sourceExt === 'txt' ? 'section' : 'page')
            || hash('sha256', $ir->toCanonicalJson()) !== $row->string('digest')) {
            return null;
        }

        return PreparedIrBytes::restore($ir, $run->representationHash->hex);
    }

    private static function source(AnalysisRunSnapshot $run, bool $planning): ?LedgerRow
    {
        if ($run->inputMode !== AnalysisInputMode::WindowedStructured || ! config()->boolean('intel.ir.enabled')) {
            return null;
        }

        $condition = $planning ? 'AND v.current_analysis_run_id IS NULL AND v.analysis_generation=?'
            : 'AND v.current_analysis_run_id=? AND v.analysis_generation=?';
        if ($planning && DB::transactionLevel() > 0) {
            $condition .= ' FOR SHARE OF s, r, b';
        }
        $args = [DocumentIrProof::KEY, $run->documentVersionId, $run->expectedDocumentHeadGeneration,
            $run->representationId, $run->representationHash->hex, $run->recipe->preparationHash->hex, $run->requestedReason];
        if ($planning) {
            $args[] = $run->expectedAnalysisGeneration - 1;
        } else {
            $args[] = $run->id->value;
            $args[] = $run->expectedAnalysisGeneration;
        }

        return LedgerRow::one(<<<SQL
            SELECT encode(v.content_hash,'hex') AS sha,s.payload->>'digest' AS digest,r.coverage_manifest->>'unit' AS unit
            FROM prc_document_versions v
            JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.removed_at IS NULL
            JOIN prc_document_blobs original ON original.id=v.blob_id AND original.content_hash=v.content_hash
              AND original.deletion_marked_at IS NULL AND original.evicted_at IS NULL
            JOIN prc_document_representations r ON r.document_version_id=v.id AND r.kind='text'
            JOIN prc_document_blobs b ON b.id=r.blob_id AND b.deletion_marked_at IS NULL AND b.evicted_at IS NULL
              AND b.content_hash=r.content_hash AND b.size_bytes=r.size_bytes
            JOIN prc_document_version_runtime_states s ON s.document_version_id=v.id AND s.namespace=?
            WHERE v.id=? AND d.head_generation=? AND r.id=? AND r.content_hash=decode(?,'hex')
              AND r.preparation_recipe_hash=decode(?,'hex')
              AND 'prepared_ir:'||encode(sha256(convert_to(s.payload::text,'UTF8')),'hex')=?
              AND v.parent_version_id IS NULL AND r.range_key='complete'
              AND r.coverage_manifest_schema_version=1 AND r.coverage_manifest @> '{"complete":true}'::jsonb
              AND r.coverage_manifest->'missing'='[]'::jsonb
              AND (r.coverage_manifest @> '{"unit":"section","source_units":1}'::jsonb
                OR r.coverage_manifest @> '{"unit":"page","quality_label":"complete"}'::jsonb)
              AND s.expires_at IS NULL AND s.payload->>'version'=v.id::text
              AND s.payload->>'source'=encode(v.content_hash,'hex') AND s.payload->>'prepared'=encode(r.content_hash,'hex')
              AND s.payload @> '{"exact":true,"structure_checked":true}'::jsonb
              {$condition}
            SQL, $args);
    }
}
