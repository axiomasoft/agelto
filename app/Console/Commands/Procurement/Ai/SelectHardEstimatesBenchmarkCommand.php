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
        {--include-all-types : Include unscreened PDF/image/Excel/GSFX/GGE/DOCX documents even without existing estimate rows}
        {--max-per-procurement=1 : Maximum number of documents to select from the same procurement}';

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
        $maxPerProcurement = max(1, (int) $this->option('max-per-procurement'));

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
             WHERE d.failed_permanently = false
               AND lower(coalesce(d.extension, '')) NOT IN ('zip', 'rar', '7z', 'sig', 'p7s', 'json', 'html', 'txt', 'xml', 'onetoc2', 'bak')
               AND (
                   e.id IS NOT NULL
                   OR ar.screening_result->>'document_type' = 'estimate'
                   OR lower(coalesce(d.extension, '')) IN ('gsfx', 'gge')
                   OR coalesce(d.title, '') ~* '(смет|лср|вор|кс-?[23]|кац|дефект|расч[её]т|объектн|сводн|ссрсс|ведомость объ)'
                   OR coalesce(v.filename, '') ~* '(смет|лср|вор|кс-?[23]|кац|дефект|расч[её]т|объектн|сводн|ссрсс|ведомость объ)'
               )
             ORDER BY (e.id IS NOT NULL) DESC, d.id DESC
             LIMIT 12000"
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

            $ocrRatio = is_numeric($row->ocr_page_ratio ?? null) ? (float) $row->ocr_page_ratio : 0.0;
            $docType = is_string($row->screening_doc_type ?? null) ? $row->screening_doc_type : null;
            $complexityTier = is_string($row->screening_complexity_tier ?? null) ? $row->screening_complexity_tier : null;
            $requiresVision = ($row->screening_requires_vision ?? null) === 'true' || ($row->screening_requires_vision ?? null) === true;

            $looksLikeEstimateByName = preg_match('/смет|лср|вор|кс-?[23]|кац|дефект|расч[её]т|объектн|сводн|ссрсс|ведомость объ/iu', $title.' '.$filename) === 1;
            $isEstimateCandidate = $estimateId !== null
                || $docType === 'estimate'
                || in_array($ext, ['gsfx', 'gge'], true)
                || ($includeAll && $looksLikeEstimateByName);
            if (! $isEstimateCandidate) {
                continue;
            }

            $blobDisk = is_string($row->blob_disk ?? null) ? $row->blob_disk : null;
            $blobKey = is_string($row->blob_key ?? null) ? $row->blob_key : null;
            $hasLocalBlob = $blobDisk !== null && $blobKey !== null;
            if ($onlyDownloaded && ! $hasLocalBlob) {
                continue;
            }

            // Compute explainable complexity score so scans, large PDFs, flagged estimates, and local blobs rise to top.
            $score = 0;
            $reasons = [];

            if ($hasLocalBlob) {
                $score += 25;
                $reasons[] = 'local_blob';
            }

            if (in_array($ext, ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'bmp'], true)) {
                $score += 40;
                $reasons[] = 'image_scan';
            } elseif ($ext === 'pdf') {
                $score += 30;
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
            } elseif (in_array($ext, ['gsfx', 'gge'], true)) {
                $score += 25;
                $reasons[] = "native_{$ext}";
            } elseif (in_array($ext, ['xlsx', 'xls', 'xlsm', 'xlsb', 'ods'], true)) {
                $score += 18;
                $reasons[] = 'spreadsheet';
            } elseif (in_array($ext, ['docx', 'rtf', 'doc'], true)) {
                $score += 15;
                $reasons[] = "document_{$ext}";
            }

            if ($complexityTier === 'high') {
                $score += 30;
                $reasons[] = 'tier_high';
            } elseif ($complexityTier === 'medium') {
                $score += 12;
                $reasons[] = 'tier_medium';
            }

            if ($validationStatus === 'arithmetic_discrepancy_flagged') {
                $score += 45;
                $reasons[] = 'validation:arithmetic_discrepancy_flagged';
            } elseif ($validationStatus !== null && $validationStatus !== 'valid') {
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

            $publishedRunId = is_numeric($row->published_analysis_run_id ?? null) ? (int) $row->published_analysis_run_id : null;

            $scored[] = [
                'complexity_score' => $score,
                'complexity_reasons' => $reasons,
                'document_id' => is_numeric($row->document_id ?? null) ? (int) $row->document_id : 0,
                'document_version_id' => is_numeric($row->document_version_id ?? null) ? (int) $row->document_version_id : 0,
                'procurement_id' => is_numeric($row->procurement_id ?? null) ? (int) $row->procurement_id : null,
                'procurement_external_id' => is_scalar($row->procurement_external_id ?? null) ? (string) $row->procurement_external_id : null,
                'published_analysis_run_id' => $publishedRunId,
                'title' => $title,
                'filename' => $filename,
                'extension' => $ext,
                'size_bytes' => $sizeBytes,
                'page_count' => $pageCount,
                'ocr_page_ratio' => $ocrRatio,
                'requires_vision' => $requiresVision,
                'has_local_blob' => $hasLocalBlob,
                'blob_disk' => $blobDisk,
                'blob_key' => $blobKey,
                'source_url' => is_scalar($row->source_url ?? null) ? (string) $row->source_url : null,
                'existing_estimate_id' => $estimateId,
                'existing_rows_extracted' => $rowsExtracted,
                'existing_total_amount' => is_scalar($row->total_amount ?? null) ? (string) $row->total_amount : null,
                'existing_validation_status' => $validationStatus,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => ($b['has_local_blob'] <=> $a['has_local_blob'])
            ?: ($b['complexity_score'] <=> $a['complexity_score'])
            ?: ($b['size_bytes'] <=> $a['size_bytes']));

        $selected = [];
        $selectedIds = [];
        $procCounts = [];
        $blobExistsCache = [];

        $tryAdd = static function (array $item, int $cap) use (&$selected, &$selectedIds, &$procCounts, &$blobExistsCache, $onlyDownloaded): bool {
            $docId = is_int($item['document_id'] ?? null) ? $item['document_id'] : 0;
            if (isset($selectedIds[$docId])) {
                return false;
            }
            $procId = is_int($item['procurement_id'] ?? null) ? $item['procurement_id'] : null;
            if ($procId !== null && ($procCounts[$procId] ?? 0) >= $cap) {
                return false;
            }

            $disk = $item['blob_disk'] ?? null;
            $key = $item['blob_key'] ?? null;
            if (is_string($disk) && is_string($key)) {
                $cacheKey = $disk.':'.$key;
                if (! array_key_exists($cacheKey, $blobExistsCache)) {
                    try {
                        $blobExistsCache[$cacheKey] = Storage::disk($disk)->exists($key);
                    } catch (\Throwable) {
                        $blobExistsCache[$cacheKey] = false;
                    }
                }
                $item['has_local_blob'] = $blobExistsCache[$cacheKey];
            } else {
                $item['has_local_blob'] = false;
            }

            if ($onlyDownloaded && ! $item['has_local_blob']) {
                return false;
            }

            $selected[] = $item;
            $selectedIds[$docId] = true;
            if ($procId !== null) {
                $procCounts[$procId] = ($procCounts[$procId] ?? 0) + 1;
            }

            return true;
        };

        if ($includeAll && $limit >= 10) {
            $buckets = [
                'pdf_flagged' => [],
                'pdf_scan' => [],
                'pdf_vector' => [],
                'xlsx' => [],
                'xls' => [],
                'gsfx' => [],
                'gge' => [],
                'doc_rtf' => [],
                'image' => [],
            ];

            foreach ($scored as $item) {
                $e = $item['extension'];
                $valStatus = $item['existing_validation_status'];
                $isFlagged = $valStatus !== null && $valStatus !== 'valid';
                $isScan = $item['ocr_page_ratio'] >= 0.3 || $item['requires_vision'];

                if ($e === 'pdf') {
                    if ($isFlagged) {
                        $buckets['pdf_flagged'][] = $item;
                    } elseif ($isScan) {
                        $buckets['pdf_scan'][] = $item;
                    } else {
                        $buckets['pdf_vector'][] = $item;
                    }
                } elseif (in_array($e, ['xlsx', 'xlsm', 'xlsb', 'ods'], true)) {
                    $buckets['xlsx'][] = $item;
                } elseif ($e === 'xls') {
                    $buckets['xls'][] = $item;
                } elseif ($e === 'gsfx') {
                    $buckets['gsfx'][] = $item;
                } elseif ($e === 'gge') {
                    $buckets['gge'][] = $item;
                } elseif (in_array($e, ['docx', 'rtf', 'doc'], true)) {
                    $buckets['doc_rtf'][] = $item;
                } elseif (in_array($e, ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'bmp'], true)) {
                    $buckets['image'][] = $item;
                }
            }

            $quotas = [
                'pdf_flagged' => (int) max(1, floor($limit * 0.08)),
                'pdf_scan' => (int) max(1, floor($limit * 0.16)),
                'pdf_vector' => (int) max(1, floor($limit * 0.12)),
                'xlsx' => (int) max(1, floor($limit * 0.22)),
                'xls' => (int) max(1, floor($limit * 0.10)),
                'gsfx' => (int) max(1, floor($limit * 0.12)),
                'gge' => (int) max(1, floor($limit * 0.10)),
                'doc_rtf' => (int) max(1, floor($limit * 0.06)),
                'image' => (int) max(1, floor($limit * 0.04)),
            ];

            foreach ($quotas as $bucket => $quota) {
                $added = 0;
                foreach ($buckets[$bucket] as $item) {
                    if ($added >= $quota || count($selected) >= $limit) {
                        break;
                    }
                    if ($tryAdd($item, $maxPerProcurement)) {
                        $added++;
                    }
                }
            }

            // Fill remaining slots respecting maxPerProcurement first, then relaxing by +1 if needed.
            for ($cap = $maxPerProcurement; $cap <= $maxPerProcurement + 2 && count($selected) < $limit; $cap++) {
                foreach ($scored as $item) {
                    if (count($selected) >= $limit) {
                        break;
                    }
                    $tryAdd($item, $cap);
                }
            }

            usort($selected, static fn (array $a, array $b): int => ($b['has_local_blob'] <=> $a['has_local_blob'])
                ?: ($b['complexity_score'] <=> $a['complexity_score'])
                ?: ($b['size_bytes'] <=> $a['size_bytes']));
        } else {
            for ($cap = $maxPerProcurement; $cap <= $maxPerProcurement + 2 && count($selected) < $limit; $cap++) {
                foreach ($scored as $item) {
                    if (count($selected) >= $limit) {
                        break;
                    }
                    $tryAdd($item, $cap);
                }
            }
        }

        $dir = storage_path('app/benchmark/'.$runId);
        File::ensureDirectoryExists($dir.'/reports');
        $manifestPath = $dir.'/selection.json';
        File::put($manifestPath, json_encode([
            'run_id' => $runId,
            'created_at' => gmdate('c'),
            'total_candidates_scanned' => count($scored),
            'selected_count' => count($selected),
            'unique_procurements' => count($procCounts),
            'max_per_procurement' => $maxPerProcurement,
            'items' => $selected,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $byExt = [];
        $localCount = 0;
        foreach ($selected as $item) {
            $rawExt = is_string($item['extension'] ?? null) ? $item['extension'] : '';
            $extKey = $rawExt !== '' ? $rawExt : 'unknown';
            $byExt[$extKey] = ($byExt[$extKey] ?? 0) + 1;
            if ($item['has_local_blob']) {
                $localCount++;
            }
        }

        $this->info(sprintf(
            'Selected %d / %d hard estimate candidates -> %s (unique procurements: %d, local blobs: %d, formats: %s)',
            count($selected),
            count($scored),
            $manifestPath,
            count($procCounts),
            $localCount,
            json_encode($byExt, JSON_UNESCAPED_UNICODE),
        ));

        return self::SUCCESS;
    }
}
