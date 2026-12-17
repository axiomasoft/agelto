<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Screening\ComplexityGuard;

/**
 * Objective structural signals extracted from Prepare artifacts (`prc_document_representations` +
 * `prc_document_versions`) for deterministic evaluation by {@see ComplexityGuard}.
 */
final readonly class PrepareRoutingMetrics
{
    public function __construct(
        public string $representationKind = 'text',
        public string $extension = 'pdf',
        public int $pageCount = 1,
        public float $ocrPageRatio = 0.0,
        public int $lowConfidencePages = 0,
        public bool $hasVectorTextLayer = true,
        public int $excelTotalRows = 0,
        public int $excelVisibleSheets = 0,
        public int $excelMaxCols = 0,
        public bool $hasSmetaRuSourceSheets = false,
        public int $sectionCount = 0,
        public bool $mixedTaxOrMethodSignals = false,
        public int $estimatedInputTokens = 0,
        public bool $hasCompletePageText = false,
    ) {}

    public static function fromRepresentationRow(?LedgerRow $row, ?string $filename = null, ?string $contentSample = null): self
    {
        if ($row === null) {
            return new self;
        }

        return self::fromRepresentationArray([
            'kind' => $row->string('kind'),
            'meta' => $row->nullableString('meta'),
            'coverage_manifest' => $row->nullableString('coverage_manifest'),
            'filename' => $row->nullableString('filename'),
            'page_count' => $row->nullableInt('page_count'),
            'token_estimate' => $row->nullableInt('token_estimate'),
            'size_bytes' => $row->nullableInt('size_bytes'),
        ], $filename, $contentSample);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRepresentationArray(array $row, ?string $filename = null, ?string $contentSample = null): self
    {
        $kind = is_string($row['kind'] ?? null) ? $row['kind'] : 'text';
        $metaRaw = is_string($row['meta'] ?? null) ? $row['meta'] : null;
        $coverageRaw = is_string($row['coverage_manifest'] ?? null) ? $row['coverage_manifest'] : null;
        $rowFilename = is_string($row['filename'] ?? null) ? $row['filename'] : null;
        $rowPageCount = is_int($row['page_count'] ?? null) ? $row['page_count'] : null;
        $tokenEstimate = is_int($row['token_estimate'] ?? null) ? $row['token_estimate'] : null;
        $sizeBytesRaw = is_int($row['size_bytes'] ?? null) ? $row['size_bytes'] : null;

        $meta = self::decodeJson($metaRaw);
        $coverage = self::decodeJson($coverageRaw);
        $resolvedFilename = $filename ?? $rowFilename;
        $extension = self::resolveExtension($resolvedFilename, $meta, $kind);

        $coverageUnit = is_string($coverage['unit'] ?? null) ? $coverage['unit'] : null;
        $sourceUnits = is_int($coverage['source_units'] ?? null) ? $coverage['source_units'] : null;
        $pageCount = max(
            1,
            is_int($meta['page_count'] ?? null)
                ? $meta['page_count']
                : ($rowPageCount ?? ($coverageUnit === 'page' ? $sourceUnits : null) ?? 1),
        );

        $ocrPages = 0;
        $nativePages = 0;
        $lowConfFromCoverage = 0;
        $coveragePages = is_array($coverage['pages'] ?? null) ? $coverage['pages'] : [];
        $hasCompletePageText = $kind === RepresentationKind::Text->value
            && $coverageUnit === 'page' && $sourceUnits === $pageCount
            && ($coverage['complete'] ?? false) === true && ($coverage['quality_label'] ?? null) === 'complete'
            && array_is_list($coveragePages) && count($coveragePages) === $pageCount;
        foreach ($coveragePages as $index => $page) {
            if (! is_array($page)) {
                $hasCompletePageText = false;

                continue;
            }
            $status = $page['status'] ?? null;
            $hasCompletePageText = $hasCompletePageText && is_int($index) && ($page['page'] ?? null) === $index + 1
                && is_string($status) && PageTextStatus::tryFrom($status)?->covered() === true;
            if ($status === PageTextStatus::OcrText->value) {
                $ocrPages++;
            } elseif ($status === PageTextStatus::NativeText->value) {
                $nativePages++;
            } elseif (in_array($status, [PageTextStatus::Unrecognized->value, PageTextStatus::Failed->value], true)) {
                $lowConfFromCoverage++;
            }
        }

        $ocrPageRatio = is_numeric($meta['ocr_page_ratio'] ?? null)
            ? round((float) $meta['ocr_page_ratio'], 4)
            : ($coveragePages !== [] ? round($ocrPages / $pageCount, 4) : 0.0);

        $lowConfidencePages = is_int($meta['low_confidence_pages'] ?? null)
            ? max(0, $meta['low_confidence_pages'])
            : $lowConfFromCoverage;

        $avgChars = is_int($meta['avg_chars_per_page'] ?? null) ? $meta['avg_chars_per_page'] : 0;
        $hasVector = is_bool($meta['has_vector_text_layer'] ?? null)
            ? $meta['has_vector_text_layer']
            : ($nativePages > 0 || ($ocrPageRatio < 1.0 && $avgChars > 0) || $coveragePages === []);

        $workbookManifest = is_array($meta['workbook_manifest'] ?? null) ? $meta['workbook_manifest'] : [];
        $visibleSheetsList = is_array($workbookManifest['visible_sheets'] ?? null) ? $workbookManifest['visible_sheets'] : [];
        $preservedSmetaFallback = ($workbookManifest['preserved_smeta_ru_fallback'] ?? $meta['preserved_smeta_ru_fallback'] ?? false) === true;

        if ($preservedSmetaFallback) {
            $excelVisibleSheets = 0;
        } elseif ($visibleSheetsList !== []) {
            $excelVisibleSheets = 0;
            foreach ($visibleSheetsList as $sheetMeta) {
                if (! is_array($sheetMeta) || ! is_string($sheetMeta['sheet_state'] ?? null) || $sheetMeta['sheet_state'] === 'visible') {
                    $excelVisibleSheets++;
                }
            }
        } else {
            $excelVisibleSheets = is_int($meta['sheets'] ?? null) ? max(0, $meta['sheets']) : 0;
        }

        $excelMaxCols = 0;
        foreach ($visibleSheetsList as $sheetMeta) {
            if (is_array($sheetMeta) && is_int($sheetMeta['cols'] ?? null)) {
                $excelMaxCols = max($excelMaxCols, $sheetMeta['cols']);
            }
        }

        $excelTotalRows = is_int($meta['rows'] ?? null)
            ? max(0, $meta['rows'])
            : (($kind === RepresentationKind::TextGrid->value && in_array($coverageUnit, ['row', 'sheet'], true) && $sourceUnits !== null)
                ? max(0, $sourceUnits)
                : 0);
        $hiddenStructured = is_array($workbookManifest['hidden_structured_sheets'] ?? $meta['hidden_structured_sheets'] ?? null)
            ? ($workbookManifest['hidden_structured_sheets'] ?? $meta['hidden_structured_sheets'])
            : [];
        $hasSmetaRu = ($workbookManifest['has_smeta_ru_source_sheets'] ?? $meta['has_smeta_ru_source_sheets'] ?? false) === true
            || $hiddenStructured !== []
            || $preservedSmetaFallback;
        $sectionCount = is_int($meta['sections'] ?? null) ? max(0, $meta['sections']) : 0;
        $mixedSignals = is_bool($meta['mixed_tax_or_method'] ?? null)
            ? $meta['mixed_tax_or_method']
            : self::detectMixedSignalsFromEvidence($contentSample, $workbookManifest);

        if ($tokenEstimate === null || $tokenEstimate <= 0) {
            $sizeBytes = max(0, $sizeBytesRaw ?? 0);
            $tokenEstimate = (int) ceil($sizeBytes / 4);
        }

        return new self(
            representationKind: $kind,
            extension: $extension,
            pageCount: $pageCount,
            ocrPageRatio: $ocrPageRatio,
            lowConfidencePages: $lowConfidencePages,
            hasVectorTextLayer: $hasVector,
            excelTotalRows: $excelTotalRows,
            excelVisibleSheets: $excelVisibleSheets,
            excelMaxCols: $excelMaxCols,
            hasSmetaRuSourceSheets: $hasSmetaRu,
            sectionCount: $sectionCount,
            mixedTaxOrMethodSignals: $mixedSignals,
            estimatedInputTokens: max(0, $tokenEstimate),
            hasCompletePageText: $hasCompletePageText && $ocrPages + $nativePages > 0,
        );
    }

    /**
     * Deterministically detects mixed calculation methods (e.g. BIM + RIM) or conflicting
     * tax cues (multiple VAT rates or USN mixed with OSNO VAT rates) from prepared text/preview.
     */
    public static function detectMixedTaxOrMethod(string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }

        $signals = self::collectMixedSignalCues($text);

        return self::hasMixedCues($signals);
    }

    /**
     * @return array{methods: array<string, true>, vat_rates: array<array-key, true>, has_usn: bool}
     */
    public static function collectMixedSignalCues(string $text): array
    {
        $methods = [];
        if (preg_match('/(?:^|[^\p{L}\p{N}_])БИМ(?:[^\p{L}\p{N}_]|$)|базисно[-\s]+индексн/iu', $text) === 1) {
            $methods['bim'] = true;
        }
        if (preg_match('/(?:^|[^\p{L}\p{N}_])РИМ(?:[^\p{L}\p{N}_]|$)|ресурсно[-\s]+индексн/iu', $text) === 1) {
            $methods['rim'] = true;
        }
        if (preg_match('/ресурсн(?:ый|ым|ого)\s+метод/iu', $text) === 1) {
            $methods['resource'] = true;
        }

        $vatRates = [];
        if (preg_match_all('/(?:\bНДС\b\s*(?:по\s+ставке\s*)?[-–:]?\s*(\d{1,2})\s*%|\b(\d{1,2})\s*%\s*НДС\b)/iu', $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $rate = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                if (in_array($rate, ['0', '5', '7', '10', '20', '22'], true)) {
                    $vatRates[$rate] = true;
                }
            }
        }

        $hasUsn = preg_match('/(?:^|[^\p{L}\p{N}_])УСН(?:[^\p{L}\p{N}_]|$)|компенсаци\w*\s+(?:входного\s+)?НДС|упрощ[её]нн(?:ая|ой)\s+систем/iu', $text) === 1;

        return [
            'methods' => $methods,
            'vat_rates' => $vatRates,
            'has_usn' => $hasUsn,
        ];
    }

    /**
     * @param  array{methods: array<string, true>, vat_rates: array<array-key, true>, has_usn: bool}  $cues
     */
    public static function hasMixedCues(array $cues): bool
    {
        if (count($cues['methods']) >= 2) {
            return true;
        }

        if (count($cues['vat_rates']) >= 2) {
            return true;
        }

        if ($cues['has_usn']) {
            foreach (array_keys($cues['vat_rates']) as $rate) {
                if (in_array((string) $rate, ['10', '20', '22'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $workbookManifest
     */
    private static function detectMixedSignalsFromEvidence(?string $contentSample, array $workbookManifest): bool
    {
        $chunks = [];
        if ($contentSample !== null && $contentSample !== '') {
            $chunks[] = $contentSample;
        }

        $previews = is_array($workbookManifest['previews'] ?? null) ? $workbookManifest['previews'] : [];
        foreach ($previews as $preview) {
            if (! is_array($preview)) {
                continue;
            }
            if (is_string($preview['sheet'] ?? null)) {
                $chunks[] = $preview['sheet'];
            }
            foreach (['head_rows', 'tail_rows'] as $rowGroup) {
                if (! is_array($preview[$rowGroup] ?? null)) {
                    continue;
                }
                foreach ($preview[$rowGroup] as $line) {
                    if (is_string($line) && $line !== '') {
                        $chunks[] = $line;
                    }
                }
            }
        }

        if ($chunks === []) {
            return false;
        }

        return self::detectMixedTaxOrMethod(implode("\n", $chunks));
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return [];
            }

            /** @var array<string, mixed> $out */
            $out = [];
            foreach ($decoded as $k => $v) {
                if (is_string($k)) {
                    $out[$k] = $v;
                }
            }

            return $out;
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function resolveExtension(?string $filename, array $meta, string $kind): string
    {
        if ($filename !== null && $filename !== '') {
            $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext !== '') {
                return $ext;
            }
        }

        foreach (['source_format', 'fallback_from', 'extension'] as $key) {
            if (is_string($meta[$key] ?? null) && $meta[$key] !== '') {
                return strtolower($meta[$key]);
            }
        }

        return match ($kind) {
            RepresentationKind::TextGrid->value => 'xlsx',
            RepresentationKind::StructuredXml->value => 'xml',
            default => 'pdf',
        };
    }
}
