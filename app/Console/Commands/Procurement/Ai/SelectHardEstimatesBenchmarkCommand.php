<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Ai;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Selects the top-N hardest estimate documents from the database (scans/images, large PDFs,
 * multi-estimate/complex Excel files, previously flagged discrepancies) and writes a structured
 * benchmark manifest to `storage/app/benchmark/<run-id>/selection.json` for AgentHub model testing.
 */
#[AsCommand(name: 'ai:benchmark:select-hard')]
final class SelectHardEstimatesBenchmarkCommand extends Command
{
    protected $signature = 'ai:benchmark:select-hard
        {--limit=50 : Number of hardest documents to select}
        {--run-id= : Benchmark folder name (defaults to UTC timestamp)}
        {--only-downloaded : Only include documents whose blob is already stored locally}
        {--include-all-types : Include unscreened PDF/image/Excel documents even without existing estimate rows}';

    protected $description = 'Select top-N hardest estimate documents from DB and save a benchmark manifest for AgentHub evaluation';

    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $rawRunId = $this->option('run-id');
        $runId = is_string($rawRunId) && trim($rawRunId) !== ''
            ? (string) preg_replace('/[^a-zA-Z0-9._-]+/', '-', trim($rawRunId))
            : 'bench-'.gmdate('Ymd-His');
        $onlyDownloaded = (bool) $this->option('only-downloaded');
        $includeAll = (bool) $this->option('include-all-types');

        $rows = DB::select(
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
                r.meta AS repr_meta,
                e.id AS estimate_id,
                e.rows_extracted,
                e.total_amount::text AS total_amount,
                e.validation_status,
                ar.screening_result AS screening_json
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
             WHERE d.failed_permanently = false
               AND lower(coalesce(d.extension, '')) NOT IN ('zip', 'rar', '7z', 'sig', 'p7s')
             ORDER BY d.id DESC
             LIMIT 3000"
        );

        $scored = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $ext = strtolower(is_scalar($row->extension ?? null) ? (string) $row->extension : '');
            $filename = is_scalar($row->filename ?? null) ? (string) $row->filename : (is_scalar($row->title ?? null) ? (string) $row->title : '');
            $title = is_scalar($row->title ?? null) ? (string) $row->title : $filename;
            $sizeBytes = is_numeric($row->size_bytes ?? null) ? (int) $row->size_bytes : 0;
            $pageCount = is_numeric($row->page_count ?? null) ? (int) $row->page_count : 0;
            $rowsExtracted = is_numeric($row->rows_extracted ?? null) ? (int) $row->rows_extracted : 0;
            $estimateId = is_numeric($row->estimate_id ?? null) ? (int) $row->estimate_id : null;
            $validationStatus = is_scalar($row->validation_status ?? null) ? (string) $row->validation_status : null;

            $meta = is_string($row->repr_meta ?? null) ? json_decode($row->repr_meta, true) : null;
            $metaArr = is_array($meta) ? $meta : [];
            $ocrRatio = is_numeric($metaArr['ocr_page_ratio'] ?? null) ? (float) $metaArr['ocr_page_ratio'] : 0.0;

            $screening = is_string($row->screening_json ?? null) ? json_decode($row->screening_json, true) : null;
            $screeningArr = is_array($screening) ? $screening : [];
            $docType = is_string($screeningArr['document_type'] ?? null) ? $screeningArr['document_type'] : null;
            $complexityTier = is_string($screeningArr['complexity_tier'] ?? null) ? $screeningArr['complexity_tier'] : null;
            $signals = is_array($screeningArr['complexity_signals'] ?? null) ? $screeningArr['complexity_signals'] : [];
            $requiresVision = ($signals['requires_raw_pdf_vision'] ?? false) === true;

            $looksLikeEstimateByName = preg_match('/смет|лср|вор|кс-?[23]|кац|дефект|расч[её]т|объектн|сводн/iu', $title.' '.$filename) === 1;
            $isEstimateCandidate = $estimateId !== null || $docType === 'estimate' || ($includeAll && $looksLikeEstimateByName);
            if (! $isEstimateCandidate) {
                continue;
            }

            $blobDisk = is_string($row->blob_disk ?? null) ? $row->blob_disk : null;
            $blobKey = is_string($row->blob_key ?? null) ? $row->blob_key : null;
            $hasLocalBlob = false;
            if ($blobDisk !== null && $blobKey !== null) {
                try {
                    $hasLocalBlob = Storage::disk($blobDisk)->exists($blobKey);
                } catch (\Throwable) {
                    $hasLocalBlob = false;
                }
            }
            if ($onlyDownloaded && ! $hasLocalBlob) {
                continue;
            }

            // Compute explainable complexity score so scans, large PDFs, images, and flagged estimates rise to top.
            $score = 0;
            $reasons = [];

            if (in_array($ext, ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'bmp'], true)) {
                $score += 65;
                $reasons[] = 'image_scan';
            } elseif ($ext === 'pdf') {
                $score += 35;
                $reasons[] = 'pdf_source';
                if ($ocrRatio >= 0.3 || $requiresVision) {
                    $score += 40;
                    $reasons[] = sprintf('scanned_pdf(ocr=%.2f)', $ocrRatio);
                }
                if ($pageCount >= 30) {
                    $score += 35;
                    $reasons[] = "large_pdf({$pageCount}p)";
                } elseif ($pageCount >= 10) {
                    $score += 20;
                    $reasons[] = "medium_pdf({$pageCount}p)";
                }
            } elseif (in_array($ext, ['xlsx', 'xls', 'xlsm', 'xlsb', 'ods'], true)) {
                $score += 15;
                $reasons[] = 'spreadsheet';
            }

            if ($complexityTier === 'high') {
                $score += 30;
                $reasons[] = 'tier_high';
            } elseif ($complexityTier === 'medium') {
                $score += 12;
                $reasons[] = 'tier_medium';
            }

            if ($validationStatus !== null && $validationStatus !== 'valid') {
                $score += 35;
                $reasons[] = "validation:{$validationStatus}";
            }

            if ($rowsExtracted >= 200) {
                $score += 25;
                $reasons[] = "rows:{$rowsExtracted}";
            } elseif ($rowsExtracted >= 60) {
                $score += 12;
                $reasons[] = "rows:{$rowsExtracted}";
            }

            if ($sizeBytes >= 2_000_000) {
                $score += 15;
                $reasons[] = sprintf('size:%.1fMB', $sizeBytes / 1_048_576);
            } elseif ($sizeBytes >= 500_000) {
                $score += 8;
            }

            $scored[] = [
                'complexity_score' => $score,
                'complexity_reasons' => $reasons,
                'document_id' => is_numeric($row->document_id ?? null) ? (int) $row->document_id : 0,
                'document_version_id' => is_numeric($row->document_version_id ?? null) ? (int) $row->document_version_id : 0,
                'procurement_id' => is_numeric($row->procurement_id ?? null) ? (int) $row->procurement_id : null,
                'procurement_external_id' => is_scalar($row->procurement_external_id ?? null) ? (string) $row->procurement_external_id : null,
                'title' => $title,
                'filename' => $filename,
                'extension' => $ext,
                'size_bytes' => $sizeBytes,
                'page_count' => $pageCount,
                'ocr_page_ratio' => $ocrRatio,
                'has_local_blob' => $hasLocalBlob,
                'source_url' => is_scalar($row->source_url ?? null) ? (string) $row->source_url : null,
                'existing_estimate_id' => $estimateId,
                'existing_rows_extracted' => $rowsExtracted,
                'existing_total_amount' => is_scalar($row->total_amount ?? null) ? (string) $row->total_amount : null,
                'existing_validation_status' => $validationStatus,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => $b['complexity_score'] <=> $a['complexity_score'] ?: $b['size_bytes'] <=> $a['size_bytes']);
        $selected = array_slice($scored, 0, $limit);

        $dir = storage_path('app/benchmark/'.$runId);
        File::ensureDirectoryExists($dir.'/reports');
        $manifestPath = $dir.'/selection.json';
        File::put($manifestPath, json_encode([
            'run_id' => $runId,
            'created_at' => gmdate('c'),
            'total_candidates_scanned' => count($scored),
            'selected_count' => count($selected),
            'items' => $selected,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $byExt = [];
        $localCount = 0;
        foreach ($selected as $item) {
            $extKey = $item['extension'] !== '' ? $item['extension'] : 'unknown';
            $byExt[$extKey] = ($byExt[$extKey] ?? 0) + 1;
            if ($item['has_local_blob']) {
                $localCount++;
            }
        }

        $this->info(sprintf(
            'Selected %d / %d hard estimate candidates -> %s (local blobs: %d, formats: %s)',
            count($selected),
            count($scored),
            $manifestPath,
            $localCount,
            json_encode($byExt, JSON_UNESCAPED_UNICODE),
        ));

        return self::SUCCESS;
    }
}
