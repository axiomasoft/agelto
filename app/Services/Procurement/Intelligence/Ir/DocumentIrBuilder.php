<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Prepare\DocxStructure;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use DOMDocument;
use DOMElement;

/**
 * Детерминированный построитель конверта `document-ir/1` из готовых результатов `Prepare` (IR0.1, S12 §2).
 *
 * Особенности:
 * - поддерживает все 4 вида частей: `flow`, `grid`, `xml_tree`, `layout`;
 * - помечает повторы и сохраняет их адреса;
 * - маркирует шумовые части в `outline` через `noise_hint` (`null|blank|stamp_only|eds_signature|drawing_raster|duplicate_page`);
 * - вычисляет детерминированный `structural_fingerprint`;
 * - обязательно прогоняет `PiiRedactor::redactPayload()` ДО сохранения (`pii_state IN (1, 2)`).
 */
final readonly class DocumentIrBuilder
{
    public function __construct(
        private PiiRedactor $redactor = new PiiRedactor,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<LayoutBlockInput>  $layoutBlocks
     */
    public function build(
        RepresentationKind $kind,
        string $content,
        ?string $sourceExt = null,
        string $mime = 'text/plain',
        array $meta = [],
        ?PrepareOcrCheckpoint $manifest = null,
        array $layoutBlocks = [],
    ): DocumentIrEnvelope {
        $ext = $this->normalizeExtension(is_string($meta['detected_format'] ?? null) ? $meta['detected_format'] : $sourceExt);
        $parts = [];
        $outline = [];
        $sheetCount = 0;
        $pageCount = 0;

        $isBinaryPdf = $this->isBinaryPdfPayload($kind, $content);

        if ($kind === RepresentationKind::TextGrid) {
            [$gridParts, $gridOutline] = $this->buildGridParts($this->sanitizeUtf8($content), $meta);
            $parts = $gridParts;
            $outline = $gridOutline;
            // The format marker before the first named sheet is a separate text fragment.
            $sheetCount = count(array_filter($gridParts, static fn (array $part): bool => $part['explicit_sheet'] === true)) ?: count($gridParts);
        } elseif ($kind === RepresentationKind::StructuredXml) {
            [$xmlPart, $xmlOutline] = $this->buildXmlPart($this->sanitizeUtf8($content), 0);
            $parts[] = $xmlPart;
            $outline[] = $xmlOutline;
        } elseif (! $isBinaryPdf && trim($content) !== '') {
            [$flowParts, $flowOutline] = $this->buildFlowParts($this->sanitizeUtf8($content));
            $parts = $flowParts;
            $outline = $flowOutline;
            $pageCount = count($flowParts);
        }

        // Добавляем OCR/визуальные/встроенные layout-блоки (включая скриншоты Ozon/WB, переданные через LayoutBlockInput).
        foreach ($layoutBlocks as $layoutInput) {
            $partIndex = count($parts);
            [$layoutPart, $layoutOutline] = $this->buildLayoutPart($layoutInput, $partIndex);
            $parts[] = $layoutPart;
            $outline[] = $layoutOutline;
            $pageCount = max($pageCount, $layoutInput->page);
        }

        // Если для бинарного PDF не передано layout-блоков, фиксируем минимальную часть с честным noise_hint.
        if ($parts === []) {
            $noiseHint = $isBinaryPdf ? 'drawing_raster' : 'blank';
            $parts[] = [
                'kind' => $isBinaryPdf ? 'layout' : 'flow',
                'page' => 1,
                'blocks' => [],
            ];
            $outline[] = [
                'part_index' => 0,
                'title' => $isBinaryPdf ? 'PDF (без текстового слоя)' : 'Пустой документ',
                'kind' => $isBinaryPdf ? 'layout' : 'flow',
                'kind_hint' => null,
                'noise_hint' => $noiseHint,
                'blocks' => 0,
            ];
            $pageCount = 1;
        }

        if ($manifest !== null && $manifest->originalPages > $pageCount) {
            $pageCount = $manifest->originalPages;
        } elseif (is_int($meta['page_count'] ?? null) && $meta['page_count'] > $pageCount) {
            $pageCount = $meta['page_count'];
        }

        $ocrQuality = $this->resolveOcrQuality($kind, $meta, $manifest, $layoutBlocks);
        $orientationFixed = (bool) ($meta['orientation_fixed'] ?? false);

        $workbook = $meta['workbook_manifest'] ?? null;
        $inventory = [];
        if ($kind === RepresentationKind::TextGrid && is_array($workbook) && isset($workbook['source_sheets'])) {
            $inventory = WorkbookInventory::normalize($workbook['source_sheets'], $sheetCount);
        }
        // Обязательная очистка ПДн (152-ФЗ) ДО расчёта отпечатка/сохранения слепка.
        $redaction = $this->redactor->redactPayload([
            'outline' => $outline,
            'parts' => $parts,
            'source_sheets' => $inventory,
        ]);

        /** @var list<array<string, mixed>> $cleanOutline */
        $cleanOutline = array_values(is_array($redaction->payload['outline'] ?? null) ? $redaction->payload['outline'] : []);
        /** @var list<array<string, mixed>> $cleanParts */
        $cleanParts = array_values(is_array($redaction->payload['parts'] ?? null) ? $redaction->payload['parts'] : []);

        $delimiter = $meta['delimiter'] ?? null;
        $links = (new FlowStructure)->annotate($cleanParts, $meta['page_geometry'] ?? null, $parts,
            in_array($delimiter, ["\t", ';', ','], true) ? $delimiter : null);
        $blanks = $meta['proved_blank_pages'] ?? [];
        $pageGaps = [];
        $evidence = $manifest?->pages() ?? ($meta['prepare_pages'] ?? null);
        if ($evidence !== null) {
            if (! is_array($evidence) || ! array_is_list($evidence)) {
                throw new \UnexpectedValueException('Invalid PDF page evidence.');
            }
            if ($manifest === null && (count($evidence) !== $pageCount || array_column($evidence, 'page') !== range(1, $pageCount))) {
                $ocrQuality = DocumentIrEnvelope::OCR_LOW;
                $pageGaps[] = 'page_coverage';
            }
            $blanks = [];
            foreach ($evidence as $page) {
                if (! $page instanceof PreparePage) {
                    throw new \UnexpectedValueException('Invalid PDF page status.');
                }
                if (! $page->status->covered()) {
                    $reason = in_array($page->evidence, ['qpdf_warning', 'ocr_failed'], true) ? $page->evidence : $page->status->value;
                    $pageGaps[] = $reason.':'.$page->page;
                    $ocrQuality = DocumentIrEnvelope::OCR_LOW;
                }
                if ($page->status === PageTextStatus::ProvedBlank && str_starts_with((string) $page->evidence, 'raster_blank:')) {
                    $blanks[] = $page->page;
                }
            }
        }
        foreach ($cleanParts as $index => $part) {
            if (($part['kind'] ?? null) === 'flow' && $part['blocks'] === [] && is_array($blanks)
                && in_array($index + 1, $blanks, true) && is_array($part['geometry'] ?? null)
                && ($part['geometry']['source'] ?? null) === 'blank' && ($part['geometry']['words'] ?? null) === []
                && ($part['geometry']['unmapped'] ?? null) === 0) {
                $cleanParts[$index]['proved_blank'] = true;
            }
        }
        $structuralFingerprint = $this->computeStructuralFingerprint($cleanOutline, $cleanParts);
        $kindFlags = DocumentIrEnvelope::computeKindFlags($cleanParts);

        $xml = is_array($meta['xml_inventory'] ?? null) ? $meta['xml_inventory'] : [];
        $piiState = ($meta['inventory_redacted'] ?? false) === true || ($xml['redacted'] ?? false) === true ? PiiState::Redacted : $redaction->piiState;
        $envelopeMeta = [
            'source_ext' => $ext,
            'mime' => $mime !== '' ? $mime : 'application/octet-stream',
            'builder_version' => DocumentIrEnvelope::BUILDER_VERSION,
            'prepared_sha256' => hash('sha256', $content),
            'representation' => $kind->value,
            'flow' => $links,
            'page_count' => $pageCount,
            'sheet_count' => $sheetCount,
            'ocr_quality' => DocumentIrEnvelope::ocrQualityLabel($ocrQuality),
            'orientation_fixed' => $orientationFixed,
            'pii_state' => $piiState->value,
        ];

        $envelopeMeta['source_sheets'] = $redaction->payload['source_sheets'];
        $gaps = $links['gaps'];
        if ($kind === RepresentationKind::TextGrid && $ext === 'xlsx' && is_array($workbook)
            && ($index = XlsxCellIndex::normalize($workbook['cell_index'] ?? null)) !== null) {
            $envelopeMeta['cell_index'] = $index;
            $gaps[] = 'cell_source_required';
        }
        if ($ext === 'docx' && ! DocxStructure::bind($cleanParts, $meta['docx_structure'] ?? null)) {
            $gaps[] = 'docx_structure_unverified';
        }
        if ($xml !== []) {
            if (! is_array($xml['events'] ?? null) || ! array_is_list($xml['events'])) {
                throw new \UnexpectedValueException('Invalid XML inventory.');
            }
            $safeXml = $this->redactor->redactPayload($xml['events']);
            if ($safeXml->piiState !== PiiState::Clean) {
                throw new \UnexpectedValueException('Unredacted XML inventory.');
            }
            $envelopeMeta['xml_events'] = $safeXml->payload;
            if (($xml['gap'] ?? null) !== null || $safeXml->payload === []) {
                $gaps[] = ($xml['gap'] ?? null) === 'xml_inventory_limit' ? 'xml_inventory_limit' : 'xml_unavailable';
            }
        } elseif (in_array($ext, ['gge', 'gsfx', 'xml'], true) && (! is_array($parts[0]['tree'] ?? null) || ! isset($parts[0]['tree']['tag']))) {
            $gaps[] = 'xml_unavailable';
        }
        if (($parts[0]['kind'] ?? null) === 'flow' && preg_match_all('/^\[page:(\d+)\]\h*(?:\n|$)/m', str_replace(["\r\n", "\r"], "\n", $content), $anchors)) {
            if (count($anchors[1]) !== count($flowParts ?? []) || array_map('intval', $anchors[1]) !== range(1, count($anchors[1]))) {
                $gaps[] = 'ambiguous_page_anchors';
            }
        }
        if (($meta['geometry_incomplete'] ?? false) === true
            || ($kind === RepresentationKind::Text && $ext === 'pdf' && ! is_array($meta['page_geometry'] ?? null))) {
            $gaps[] = 'geometry_incomplete';
        }
        if ($kind === RepresentationKind::TextGrid) {
            array_push($gaps, ...GridAddresses::bind($cleanParts, $inventory));
            if ($ext === 'xlsx') {
                $catalog = is_array($workbook) ? ($workbook['sheet_catalog'] ?? null) : null;
                $envelopeMeta['formula_links'] = WorkbookCoverage::check($inventory, $cleanParts, $catalog, $gaps);
                $envelopeMeta['declared_sheets'] = is_array($catalog) ? count($catalog) : null;
            }
            if ($inventory === []) {
                $gaps[] = 'missing_sheet_inventory';
            }
            foreach ($inventory as $number => $sheet) {
                if ($sheet['observations_incomplete']) {
                    $gaps[] = 'cell_inventory_incomplete:'.($number + 1);
                }
                foreach ($sheet['formulas'] as [, , $formula]) {
                    if (str_contains($formula, '[') || str_contains($formula, '#REF!')) {
                        $gaps[] = 'unresolved_formula:'.($number + 1);
                        break;
                    }
                }
                if ($sheet['truncated'] || $sheet['grid'] === null) {
                    $gaps[] = 'supplemental_sheet:'.($number + 1);
                }
            }
        }
        if (isset($meta['office_objects']) && is_array($meta['office_objects']) && $meta['office_objects'] !== []) {
            $gaps[] = 'embedded_objects';
            OfficeObjects::validate($meta['office_objects'], false, $gaps);
            $envelopeMeta['office_objects'] = $meta['office_objects'];
        }
        if ($ext === 'gsfx') {
            if (($meta['gsfx_members'] ?? []) === []) {
                $gaps[] = 'missing_container_inventory';
            } else {
                OfficeObjects::validate($meta['gsfx_members'], true, $gaps);
                $envelopeMeta['gsfx_members'] = $meta['gsfx_members'];
            }
        }
        if (is_string($meta['tool'] ?? null) && preg_match('/^[a-z0-9+._-]{1,64}$/D', $meta['tool'])) {
            $envelopeMeta['tool'] = $meta['tool'];
        }
        if (is_string($meta['detected_format'] ?? null) && preg_match('/^[a-z0-9]{1,12}$/D', $meta['detected_format'])) {
            $envelopeMeta['detected_format'] = $meta['detected_format'];
        }
        if (is_string($meta['prepare_recipe'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $meta['prepare_recipe'])) {
            $envelopeMeta['prepare_recipe'] = $meta['prepare_recipe'];
        }
        if (($meta['has_attachments'] ?? false) === true) {
            $gaps[] = 'attachments';
        }
        if (($meta['encoding_inferred'] ?? false) === true) {
            $gaps[] = 'encoding_inferred';
        }
        if (isset($meta['fallback_from'])) {
            $gaps[] = 'office_fallback';
        }
        if ($ocrQuality === DocumentIrEnvelope::OCR_HIGH) {
            $gaps[] = 'ocr_unverified';
        } elseif ($ocrQuality === DocumentIrEnvelope::OCR_LOW) {
            $gaps[] = 'ocr_incomplete';
            array_push($gaps, ...$pageGaps);
        }
        $envelopeMeta['gaps'] = array_values(array_unique($gaps));
        if ($kind === RepresentationKind::TextGrid && is_array($workbook) && isset($workbook['grid_merges'])) {
            // Copy only the integer coordinates, never the unredacted workbook preview.
            $maps = $workbook['grid_merges'];
            if (! is_array($maps) || ! array_is_list($maps) || count($maps) !== $sheetCount) {
                throw new \UnexpectedValueException('IR merge metadata does not match sheets.');
            }
            foreach ($maps as $ranges) {
                if (! is_array($ranges) || ! array_is_list($ranges)) {
                    throw new \UnexpectedValueException('Invalid IR merge coordinates.');
                }
                foreach ($ranges as $span) {
                    if (! is_array($span) || ! array_is_list($span) || count($span) !== 4
                        || ! array_all($span, static fn (mixed $n): bool => is_int($n) && $n > 0 && $n <= 1_048_576)) {
                        throw new \UnexpectedValueException('Invalid IR merge range.');
                    }
                }
            }
            $envelopeMeta['grid_merges'] = $maps;
        }
        if ($piiState === PiiState::Clean) {
            $envelopeMeta['separators'] = PreparedIrBytes::separators($content, $cleanParts);
        }

        return new DocumentIrEnvelope(
            schema: DocumentIrEnvelope::SCHEMA,
            meta: $envelopeMeta,
            outline: $cleanOutline,
            parts: $cleanParts,
            kindFlags: $kindFlags,
            ocrQuality: $ocrQuality,
            piiState: $piiState,
            redactorVersion: $redaction->redactorVersion,
            structuralFingerprint: $structuralFingerprint,
            builderVersion: DocumentIrEnvelope::BUILDER_VERSION,
            sourceExt: $ext,
        );
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function buildFlowParts(string $content): array
    {
        $rawPages = $this->splitFlowPages($content);
        $lineFrequency = [];

        foreach ($rawPages as $pageLines) {
            $first = $this->firstNonEmptyLine($pageLines);
            $last = $this->lastNonEmptyLine($pageLines);
            foreach (array_unique(array_filter([$first, $last], static fn (?string $line): bool => $line !== null && mb_strlen($line) <= 160)) as $edgeLine) {
                $norm = $this->headerIdentity($edgeLine);
                $lineFrequency[$norm] = ($lineFrequency[$norm] ?? 0) + 1;
            }
        }

        // Повторяющиеся колонтитулы/водяные знаки (на >=3 страницах при наличии >=3 страниц) помечаем без удаления.
        $boilerplate = [];
        if (count($rawPages) >= 3) {
            foreach ($lineFrequency as $norm => $freq) {
                if ($freq >= 3 && $norm !== '') {
                    $boilerplate[$norm] = true;
                }
            }
        }

        $parts = [];
        $outline = [];
        $seenNormalizedPages = [];

        foreach ($rawPages as $index => $lines) {
            $pageNumber = $index + 1;
            $blocks = [];
            $textLines = [];
            $title = null;

            $offset = 0;
            foreach ($lines as $lineIndex => $rawLine) {
                $start = $offset + strlen($rawLine) - strlen(ltrim($rawLine));
                $offset += strlen($rawLine) + 1;
                $line = trim($rawLine);
                if ($line === '') {
                    continue;
                }
                $repeat = isset($boilerplate[$this->headerIdentity($line)]);

                $type = $this->classifyFlowLine($line);
                if ($title === null && $type === 'heading') {
                    $title = mb_substr($line, 0, 120);
                }

                $blocks[] = [
                    'type' => $type,
                    'text' => $line,
                    'line' => $lineIndex + 1,
                    'offset' => $start,
                    'repeated' => $repeat,
                ];
                if (! $repeat) {
                    $textLines[] = $line;
                }
            }

            $pageText = implode("\n", $textLines);
            $pageHash = hash('sha256', mb_strtolower($pageText));
            $noiseHint = $this->detectFlowNoiseHint($pageText, isset($seenNormalizedPages[$pageHash]));

            if ($pageText !== '') {
                $seenNormalizedPages[$pageHash] = true;
            }

            $partIndex = count($parts);
            $parts[] = [
                'kind' => 'flow',
                'page' => $pageNumber,
                'blocks' => $blocks,
            ];

            $outline[] = [
                'part_index' => $partIndex,
                'title' => $title ?? "Страница {$pageNumber}",
                'kind' => 'flow',
                'kind_hint' => $this->detectKindHint($pageText),
                'noise_hint' => $noiseHint,
                'blocks' => count($blocks),
            ];
        }

        return [$parts, $outline];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function buildGridParts(string $content, array $meta): array
    {
        $rawSheets = $this->splitGridSheets($content);
        $metaMergedBySheet = $this->extractMetaMergedRanges($meta);

        $parts = [];
        $outline = [];

        foreach ($rawSheets as $sheetIdx => $sheet) {
            $name = $sheet['name'];
            $lines = $sheet['lines'];
            $separator = $this->detectGridSeparator($lines);

            $parsedRows = [];
            $maxCol = -1;

            foreach ($lines as $rawLine) {
                if (trim($rawLine) === '') {
                    $parsedRows[] = [];

                    continue;
                }

                $cells = $separator === "\t"
                    ? explode("\t", $rawLine)
                    : array_map('trim', explode($separator, $rawLine));

                // Обрезаем пустые хвостовые столбцы строки.
                while ($cells !== [] && trim((string) end($cells)) === '') {
                    array_pop($cells);
                }

                if ($cells === []) {
                    $parsedRows[] = [];

                    continue;
                }

                $sparse = [];
                foreach ($cells as $colIdx => $rawVal) {
                    $val = trim($rawVal);
                    if ($val === '') {
                        continue;
                    }
                    $maxCol = max($maxCol, $colIdx);
                    $sparse[] = [$colIdx, $val, null, null];
                }

                $parsedRows[] = $sparse;
            }

            // Обрезаем пустые хвостовые строки.
            while ($parsedRows !== [] && end($parsedRows) === []) {
                array_pop($parsedRows);
            }

            // Убираем ведущие пустые строки, если лист полностью пустой.
            $nonEmptyRows = array_values(array_filter($parsedRows, static fn (array $r): bool => $r !== []));
            $isBlank = $nonEmptyRows === [];

            $mergedRanges = $metaMergedBySheet[$name] ?? $metaMergedBySheet[$sheetIdx] ?? [];
            $sampleText = $this->gridSampleText($name, $nonEmptyRows);
            $noiseHint = $isBlank ? 'blank' : $this->detectFlowNoiseHint($sampleText, false);

            $partIndex = count($parts);
            $parts[] = [
                'kind' => 'grid',
                'sheet' => $name,
                'explicit_sheet' => $sheet['explicit'],
                'row_numbers' => array_keys(array_filter($parsedRows, static fn (array $r): bool => $r !== [])),
                'cols' => $isBlank ? 0 : ($maxCol + 1),
                'merged_ranges' => $mergedRanges,
                'rows' => $isBlank ? [] : $nonEmptyRows,
            ];

            $outline[] = [
                'part_index' => $partIndex,
                'title' => $name,
                'kind' => 'grid',
                'kind_hint' => $isBlank ? null : $this->detectKindHint($sampleText),
                'noise_hint' => $noiseHint,
                'rows' => $isBlank ? 0 : count($nonEmptyRows),
            ];
        }

        return [$parts, $outline];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function buildXmlPart(string $content, int $partIndex): array
    {
        $trimmed = trim($content);
        $rootName = 'raw';
        $namespace = null;
        $tree = ['raw' => $trimmed];
        $noiseHint = $trimmed === '' ? 'blank' : null;

        if ($trimmed !== '' && str_starts_with($trimmed, '<') && ! preg_match('/<!DOCTYPE|<!ENTITY/i', $trimmed)) {
            $dom = new DOMDocument;
            $previousUseErrors = libxml_use_internal_errors(true);
            try {
                $loaded = $dom->loadXML($trimmed, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
                if ($loaded && $dom->documentElement instanceof DOMElement) {
                    $rootName = $dom->documentElement->nodeName;
                    $namespace = $dom->documentElement->namespaceURI !== '' ? $dom->documentElement->namespaceURI : null;
                    $tree = $this->xmlElementToArray($dom->documentElement);
                    $noiseHint = null;
                }
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previousUseErrors);
            }
        }

        $part = [
            'kind' => 'xml_tree',
            'root' => $rootName,
            'namespace' => $namespace,
            'tree' => $tree,
        ];

        $outline = [
            'part_index' => $partIndex,
            'title' => $rootName,
            'kind' => 'xml_tree',
            'kind_hint' => $this->detectKindHint($rootName.' '.mb_substr($trimmed, 0, 500)),
            'noise_hint' => $noiseHint,
        ];

        return [$part, $outline];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function buildLayoutPart(LayoutBlockInput $input, int $partIndex): array
    {
        $hasTextOrTable = false;
        $sampleParts = [];

        foreach ($input->blocks as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'text' || $type === 'table') {
                $hasTextOrTable = true;
            }
            if (is_string($block['text'] ?? null) && trim($block['text']) !== '') {
                $sampleParts[] = trim($block['text']);
            }
        }

        $sampleText = implode(' ', $sampleParts);
        $noiseHint = match (true) {
            $input->blocks === [] => 'blank',
            ! $hasTextOrTable => 'drawing_raster',
            default => $this->detectFlowNoiseHint($sampleText, false),
        };

        $part = [
            'kind' => 'layout',
            'page' => $input->page,
            'width' => $input->width,
            'height' => $input->height,
            'rotation_deg' => $input->rotationDeg,
            'blocks' => $input->blocks,
        ];

        $kindHint = $this->detectKindHint($sampleText);
        if ($kindHint === null && preg_match('/ozon|wildberries|wb\b|маркетплейс/iu', ($input->title ?? '').' '.$sampleText) === 1) {
            $kindHint = 'marketplace_offer';
        }

        $outline = [
            'part_index' => $partIndex,
            'title' => $input->title ?? "Страница {$input->page} (layout)",
            'kind' => 'layout',
            'kind_hint' => $kindHint,
            'noise_hint' => $noiseHint,
            'blocks' => count($input->blocks),
        ];

        return [$part, $outline];
    }

    /**
     * @return array<int, list<string>>
     */
    private function splitFlowPages(string $content): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $pages = preg_split('/^\[page:\d+\]\h*(?:\n|$)/m', $normalized);
        if (is_array($pages) && count($pages) > 1) {
            if (trim($pages[0]) === '') {
                array_shift($pages);
            }
        } else {
            $pages = explode("\f", $normalized);
        }

        return array_map(static fn (string $page): array => explode("\n", $page), $pages);
    }

    /**
     * @return list<array{name: string, lines: list<string>, explicit: bool}>
     */
    private function splitGridSheets(string $content): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", $normalized);
        $sheets = [];
        $currentName = null;
        $currentLines = [];

        foreach ($lines as $line) {
            if (preg_match('/^(?:## SHEET:\s*(.+?)|===\s*(?:Лист|Sheet)\s*:\s*(.+?)\s*===|\[sheet:(?!\d+:row:)\s*(.+?)\s*\])$/iu', trim($line), $match) === 1) {
                if ($currentName !== null || $currentLines !== []) {
                    $sheets[] = [
                        'name' => $currentName ?? 'Лист 1',
                        'lines' => $currentLines, 'explicit' => $currentName !== null,
                    ];
                }
                $currentName = trim(end($match));
                $currentLines = [];

                continue;
            }
            $currentLines[] = $line;
        }

        $sheets[] = [
            'name' => $currentName ?? 'Лист 1',
            'lines' => $currentLines, 'explicit' => $currentName !== null,
        ];

        return $sheets;
    }

    /**
     * @param  list<string>  $lines
     * @return non-empty-string
     */
    private function detectGridSeparator(array $lines): string
    {
        foreach ($lines as $line) {
            if (str_contains($line, "\t")) {
                return "\t";
            }
        }

        foreach ($lines as $line) {
            if (str_contains($line, ' | ')) {
                return ' | ';
            }
        }

        return "\t";
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<int|string, list<string>>
     */
    private function extractMetaMergedRanges(array $meta): array
    {
        $result = [];
        $raw = $meta['merged_ranges'] ?? null;
        if (is_array($raw)) {
            if (array_is_list($raw)) {
                $result[0] = array_values(array_map('strval', array_filter($raw, 'is_scalar')));
            } else {
                foreach ($raw as $sheetKey => $ranges) {
                    if (is_array($ranges)) {
                        $result[(string) $sheetKey] = array_values(array_map('strval', array_filter($ranges, 'is_scalar')));
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function xmlElementToArray(DOMElement $element): array
    {
        $attrs = [];
        foreach ($element->attributes as $attr) {
            $attrs[$attr->nodeName] = $attr->nodeValue;
        }

        $children = [];
        $textParts = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[] = $this->xmlElementToArray($child);
            } elseif (in_array($child->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], true)) {
                $text = trim((string) $child->nodeValue);
                if ($text !== '') {
                    $textParts[] = $text;
                }
            }
        }

        $node = ['tag' => $element->nodeName];
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        if ($textParts !== []) {
            $node['text'] = implode(' ', $textParts);
        }
        if ($children !== []) {
            $node['children'] = $children;
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<LayoutBlockInput>  $layoutBlocks
     */
    private function resolveOcrQuality(
        RepresentationKind $kind,
        array $meta,
        ?PrepareOcrCheckpoint $manifest,
        array $layoutBlocks,
    ): int {
        if ($manifest !== null && ($manifest->pending !== [] || $manifest->truncated()
            || array_any($manifest->pages(), static fn ($page): bool => ! $page->status->covered()))) {
            return DocumentIrEnvelope::OCR_LOW;
        }
        if (array_key_exists('ocr_quality', $meta) && (is_string($meta['ocr_quality']) || is_int($meta['ocr_quality']))) {
            return DocumentIrEnvelope::ocrQualityCode($meta['ocr_quality']);
        }

        if ($manifest !== null) {
            $hasOcr = false;
            foreach ($manifest->pages() as $page) {
                if ($page->status === PageTextStatus::OcrText) {
                    $hasOcr = true;
                }
            }

            if ($hasOcr) {
                $conf = $meta['ocr_conf'] ?? null;

                return (is_numeric($conf) && (float) $conf < 0.7)
                    ? DocumentIrEnvelope::OCR_LOW
                    : DocumentIrEnvelope::OCR_HIGH;
            }

            return DocumentIrEnvelope::OCR_NATIVE;
        }

        $confs = [];
        foreach ($layoutBlocks as $layout) {
            foreach ($layout->blocks as $block) {
                if (is_numeric($block['ocr_conf'] ?? null)) {
                    $confs[] = (float) $block['ocr_conf'];
                }
            }
        }
        if ($confs !== []) {
            $avg = array_sum($confs) / count($confs);

            return $avg < 0.7 ? DocumentIrEnvelope::OCR_LOW : DocumentIrEnvelope::OCR_HIGH;
        }

        return $kind === RepresentationKind::PdfOcr
            ? DocumentIrEnvelope::OCR_HIGH
            : DocumentIrEnvelope::OCR_NATIVE;
    }

    /**
     * @param  list<array<string, mixed>>  $outline
     * @param  list<array<string, mixed>>  $parts
     */
    private function computeStructuralFingerprint(array $outline, array $parts): string
    {
        $signature = [];
        foreach ($outline as $idx => $entry) {
            $part = $parts[$idx] ?? [];
            $kind = is_string($entry['kind'] ?? null) ? $entry['kind'] : '';
            $title = is_string($entry['title'] ?? null) ? $this->normalizeNoiseLine($entry['title']) : '';
            $headers = [];

            if ($kind === 'grid' && is_array($part['rows'] ?? null) && isset($part['rows'][0]) && is_array($part['rows'][0])) {
                foreach ($part['rows'][0] as $cell) {
                    if (is_array($cell) && isset($cell[1]) && is_string($cell[1])) {
                        $headers[] = $this->normalizeNoiseLine($cell[1]);
                    }
                }
            } elseif ($kind === 'xml_tree' && is_string($part['root'] ?? null)) {
                $headers[] = mb_strtolower($part['root']);
            }

            $signature[] = [
                'kind' => $kind,
                'title' => $title,
                'headers' => $headers,
            ];
        }

        $encoded = json_encode($signature, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $encoded);
    }

    private function detectFlowNoiseHint(string $text, bool $isDuplicate): ?string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return 'blank';
        }
        if ($isDuplicate) {
            return 'duplicate_page';
        }
        if (mb_strlen($trimmed) <= 600 && preg_match('/подписано\s+эп|усиленной\s+квалифицированной\s+электронной\s+подписью|сертификат:\s*[0-9a-f]/iu', $trimmed) === 1) {
            return 'eds_signature';
        }
        if (mb_strlen($trimmed) <= 200 && preg_match('/^(?:м\.?\s*п\.?|печать|штамп|копия\s+верна)[\s.,!;:]*$/iu', $trimmed) === 1) {
            return 'stamp_only';
        }

        return null;
    }

    private function detectKindHint(string $text): ?string
    {
        if (trim($text) === '') {
            return null;
        }
        if (preg_match('/л\s*с\s*р|локальн\w*\s+смет|гэсн|фер|тер\b|сметн\w*\s+стоимост|объектная\s+смета|сводный\s+сметный/iu', $text) === 1) {
            return 'estimate';
        }
        if (preg_match('/ведомост\w*\s+объем|вор\b/iu', $text) === 1) {
            return 'vor';
        }
        if (preg_match('/спецификаци\w*/iu', $text) === 1) {
            return 'specification';
        }
        if (preg_match('/техническ\w*\s+задани|\bтз\b/iu', $text) === 1) {
            return 'tech_spec';
        }
        if (preg_match('/ozon|wildberries|маркетплейс/iu', $text) === 1) {
            return 'marketplace_offer';
        }

        return null;
    }

    private function classifyFlowLine(string $line): string
    {
        if (preg_match('/^(?:[-*•–]\s+|\d+[.)]\s+)/u', $line) === 1) {
            return 'list_item';
        }
        if (mb_strlen($line) <= 100 && preg_match('/^(?:раздел|глава|приложение|\d+\.\s+[А-ЯЁA-Z])/u', $line) === 1) {
            return 'heading';
        }

        return 'paragraph';
    }

    /**
     * @param  list<string>  $lines
     */
    private function firstNonEmptyLine(array $lines): ?string
    {
        foreach ($lines as $line) {
            $trimmed = $this->normalizeWhitespace($line);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     */
    private function lastNonEmptyLine(array $lines): ?string
    {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $trimmed = $this->normalizeWhitespace($lines[$i]);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * @param  list<list<array{0: int, 1: string, 2: null, 3: null}>>  $rows
     */
    private function gridSampleText(string $sheetName, array $rows): string
    {
        $chunks = [$sheetName];
        $limit = min(5, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            foreach ($rows[$i] as $cell) {
                $chunks[] = $cell[1];
            }
        }

        return implode(' ', $chunks);
    }

    private function normalizeWhitespace(string $value): string
    {
        $replaced = preg_replace('/[\h\x{00A0}]+/u', ' ', $value);

        return trim($replaced ?? $value);
    }

    private function normalizeNoiseLine(string $value): string
    {
        $lower = $this->headerIdentity($value);

        return preg_replace('/\d+/u', '#', $lower) ?? $lower;
    }

    private function headerIdentity(string $value): string
    {
        // Numbered line items on different pages are not repeated headers.
        return mb_strtolower($this->normalizeWhitespace($value));
    }

    private function sanitizeUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $cleaned = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return is_string($cleaned) ? $cleaned : '';
    }

    private function isBinaryPdfPayload(RepresentationKind $kind, string $content): bool
    {
        if (in_array($kind, [RepresentationKind::Pdf, RepresentationKind::PdfAlt], true)) {
            return true;
        }

        return str_starts_with($content, '%PDF-');
    }

    private function normalizeExtension(?string $sourceExt): ?string
    {
        if ($sourceExt === null) {
            return null;
        }

        $ext = strtolower(ltrim(trim($sourceExt), '.'));

        return $ext === '' ? null : $ext;
    }
}
