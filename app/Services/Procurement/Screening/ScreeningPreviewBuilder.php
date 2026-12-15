<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Settings\EstimateParsingSettings;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Builds a fast, deterministic, bounded preview (<= 32_768 chars) of a prepared
 * document representation so cheap triage models classify accurately without
 * sending full 200-page documents (04 §2.1).
 */
final readonly class ScreeningPreviewBuilder
{
    public const int MAX_PREVIEW_CHARS = 32_768;

    private const int DEFAULT_HEAD_PAGES = 4;

    private const int DEFAULT_TAIL_PAGES = 2;

    private const int DEFAULT_EXCEL_HEAD_ROWS = 30;

    private const int DEFAULT_EXCEL_TAIL_ROWS = 25;

    private const int EXCEL_PREVIEW_SHEETS = 3;

    public function __construct(
        private AnalysisRepresentation $representation,
        private ?EstimateParsingSettings $settings = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function buildForRun(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): string
    {
        $row = $this->inputs->preview($run->representationId);

        $rawText = $this->representation->text(run: $run, context: $context);

        if ($row === null) {
            return $this->boundToLimit($rawText);
        }

        return $this->buildFromRepresentation(
            kind: $row->string('kind'),
            content: $rawText,
            meta: $this->decodeJsonObject($row->nullableString('meta')),
            coverage: $this->decodeJsonObject($row->nullableString('coverage')),
            filename: $row->nullableString('filename'),
            fileSizeBytes: $row->nullableInt('file_size_bytes') ?? $row->nullableInt('size_bytes'),
            pageCount: $row->nullableInt('page_count'),
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $coverage
     */
    public function buildFromRepresentation(
        string $kind,
        string $content,
        array $meta = [],
        array $coverage = [],
        ?string $filename = null,
        ?int $fileSizeBytes = null,
        ?int $pageCount = null,
    ): string {
        $extension = $this->resolveExtension($filename, $meta, $kind);

        if ($kind === RepresentationKind::TextGrid->value) {
            return $this->buildSpreadsheetPreview($content, $meta, $filename, $extension, $fileSizeBytes);
        }

        if ($kind === RepresentationKind::StructuredXml->value) {
            return $this->buildStructuredXmlPreview($content, $meta, $filename, $extension, $fileSizeBytes);
        }

        return $this->buildPagedTextPreview($content, $meta, $coverage, $filename, $extension, $fileSizeBytes, $pageCount);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $coverage
     */
    private function buildPagedTextPreview(
        string $content,
        array $meta,
        array $coverage,
        ?string $filename,
        string $extension,
        ?int $fileSizeBytes,
        ?int $pageCount,
    ): string {
        [$headPages, $tailPages] = $this->pageLimits();
        $pages = $this->splitAnchoredPages($content);
        $totalPages = $this->resolvePositiveInt($meta['page_count'] ?? null)
            ?? $pageCount
            ?? ($pages !== null ? count($pages) : 1);

        $stats = $this->computePdfStats($pages, $meta, $coverage, $totalPages, $content);
        $headerMeta = [
            'filename' => $filename ?? ($this->stringOrNull($meta['filename'] ?? null) ?? 'document.'.$extension),
            'extension' => $extension,
            'page_count' => $totalPages,
            'file_size_bytes' => $fileSizeBytes ?? strlen($content),
            'ocr_page_ratio' => $stats['ocr_page_ratio'],
            'low_confidence_pages' => $stats['low_confidence_pages'],
            'proved_blank_pages' => $stats['proved_blank_pages'],
            'avg_chars_per_page' => $stats['avg_chars_per_page'],
            'has_vector_text_layer' => $stats['has_vector_text_layer'],
        ];

        $prefix = $this->buildEnvelopePrefix($headerMeta);

        if ($pages === null) {
            $body = $this->slicePlainLines($content, $headPages * 45, $tailPages * 45);

            return $this->finalizeEnvelope($prefix, $body);
        }

        $total = count($pages);
        if ($total <= $headPages + $tailPages) {
            return $this->finalizeEnvelope($prefix, $this->renderPages($pages));
        }

        $head = array_slice($pages, 0, $headPages);
        $tail = $tailPages > 0 ? array_slice($pages, $total - $tailPages, $tailPages) : [];
        $middlePages = array_slice($pages, $headPages, $total - $headPages - count($tail));
        $headText = $this->renderPages($head);
        $tailText = $tail !== [] ? $this->renderPages($tail) : '';

        $remainingBudget = max(0, self::MAX_PREVIEW_CHARS - mb_strlen($prefix, 'UTF-8'));
        $hints = $this->extractMiddlePageHints($middlePages);
        if ($hints === []) {
            $omitted = count($middlePages);
            $midBlock = $omitted > 0 ? "[... omitted {$omitted} middle pages ...]" : '';

            return $this->assembleBoundedPagedPreview($prefix, $headText, $midBlock, $tailText, reserveMid: false);
        }

        $headLen = mb_strlen($headText, 'UTF-8');
        $tailLen = mb_strlen($tailText, 'UTF-8');
        $sepLen = ($headText !== '' ? 2 : 0) + ($tailText !== '' ? 2 : 0);
        $spareCapacity = max(0, $remainingBudget - $headLen - $tailLen - $sepLen);
        $baseReserveMax = min(8_192, max(2_048, (int) floor($remainingBudget * 0.25)));
        $midReserveMax = min(max(0, $remainingBudget - $sepLen), max($baseReserveMax, $spareCapacity));
        $midBlock = $this->formatMiddleHintsBlock($middlePages, $hints, $midReserveMax);

        return $this->assembleBoundedPagedPreview($prefix, $headText, $midBlock, $tailText, reserveMid: true);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function buildSpreadsheetPreview(
        string $content,
        array $meta,
        ?string $filename,
        string $extension,
        ?int $fileSizeBytes,
    ): string {
        [$headRows, $tailRows] = $this->excelRowLimits();
        $rawManifest = $this->stringKeyMap($meta['workbook_manifest'] ?? null);
        $parsedSheets = $this->parseRenderedSheets($content);

        $visibleSheets = is_array($rawManifest['visible_sheets'] ?? null)
            ? array_values($rawManifest['visible_sheets'])
            : array_map(static fn (array $sheet): array => [
                'name' => $sheet['name'],
                'rows' => count($sheet['rows']),
                'cols' => $sheet['cols'],
                'sheet_state' => 'visible',
            ], $parsedSheets);

        $hiddenStructured = $this->stringList($rawManifest['hidden_structured_sheets'] ?? $meta['hidden_structured_sheets'] ?? []);
        $filteredService = $this->stringList($rawManifest['filtered_service_sheets'] ?? []);
        $hasSmetaRu = ($rawManifest['has_smeta_ru_source_sheets'] ?? $meta['has_smeta_ru_source_sheets'] ?? ($hiddenStructured !== [])) === true;
        $preservedSmetaFallback = ($rawManifest['preserved_smeta_ru_fallback'] ?? false) === true;

        $totalRows = $this->resolveNonNegativeInt($meta['rows'] ?? null);
        if ($totalRows === null) {
            $totalRows = 0;
            foreach ($parsedSheets as $sheet) {
                $totalRows += count($sheet['rows']);
            }
        }

        $headerMeta = [
            'filename' => $filename ?? 'workbook.'.$extension,
            'extension' => $extension,
            'file_size_bytes' => $fileSizeBytes ?? strlen($content),
            'sheets' => $this->resolveNonNegativeInt($meta['sheets'] ?? null) ?? count($visibleSheets),
            'rows' => $totalRows,
            'hidden_structured_sheets' => $hiddenStructured,
            'has_smeta_ru_source_sheets' => $hasSmetaRu,
            'workbook_manifest' => [
                'visible_sheets' => $visibleSheets,
                'hidden_structured_sheets' => $hiddenStructured,
                'filtered_service_sheets' => $filteredService,
                'has_smeta_ru_source_sheets' => $hasSmetaRu,
                'preserved_smeta_ru_fallback' => $preservedSmetaFallback,
            ],
        ];

        $body = $this->buildExcelBody($parsedSheets, $rawManifest, $headRows, $tailRows);
        $samples = $this->additionalSheetSamples($parsedSheets, $rawManifest);

        return $this->formatEnvelope($headerMeta, $samples === '' ? $body : $samples."\n\n".$body);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function buildStructuredXmlPreview(
        string $content,
        array $meta,
        ?string $filename,
        string $extension,
        ?int $fileSizeBytes,
    ): string {
        $headerMeta = array_filter([
            'filename' => $filename ?? 'estimate.'.$extension,
            'extension' => $extension,
            'file_size_bytes' => $fileSizeBytes ?? strlen($content),
            'tool' => $this->stringOrNull($meta['tool'] ?? null),
            'schema_family' => $this->stringOrNull($meta['schema_family'] ?? null),
            'schema_version' => $this->stringOrNull($meta['schema_version'] ?? null),
            'sections' => $this->resolveNonNegativeInt($meta['sections'] ?? null),
            'positions' => $this->resolveNonNegativeInt($meta['positions'] ?? null),
        ], static fn (mixed $v): bool => $v !== null);

        return $this->formatEnvelope($headerMeta, $content);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function formatEnvelope(array $meta, string $body): string
    {
        return $this->finalizeEnvelope($this->buildEnvelopePrefix($meta), $body);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function buildEnvelopePrefix(array $meta): string
    {
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (! is_string($json)) {
            $json = '{}';
        }

        $prefix = "### SCREENING_METADATA\n".$json."\n\n### DOCUMENT_PREVIEW\n";
        $prefixLen = mb_strlen($prefix, 'UTF-8');

        if ($prefixLen >= self::MAX_PREVIEW_CHARS - 256) {
            if (isset($meta['workbook_manifest']) && is_array($meta['workbook_manifest'])
                && is_array($meta['workbook_manifest']['visible_sheets'] ?? null)) {
                $sheets = $meta['workbook_manifest']['visible_sheets'];
                $meta['workbook_manifest']['visible_sheets_truncated_from'] = count($sheets);
                $meta['workbook_manifest']['visible_sheets'] = array_slice($sheets, 0, 20);
                $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
                $prefix = "### SCREENING_METADATA\n".$json."\n\n### DOCUMENT_PREVIEW\n";
            }
        }

        return $prefix;
    }

    private function finalizeEnvelope(string $prefix, string $body): string
    {
        $prefixLen = mb_strlen($prefix, 'UTF-8');
        if ($prefixLen >= self::MAX_PREVIEW_CHARS) {
            return $this->boundToLimit($prefix.$body);
        }

        $remainingBudget = self::MAX_PREVIEW_CHARS - $prefixLen;
        $boundedBody = $this->truncateMiddle($body, $remainingBudget);

        return $prefix.$boundedBody;
    }

    private function assembleBoundedPagedPreview(
        string $prefix,
        string $headText,
        string $midBlock,
        string $tailText,
        bool $reserveMid,
    ): string {
        $prefixLen = mb_strlen($prefix, 'UTF-8');
        $parts = array_values(array_filter([$headText, $midBlock, $tailText], static fn (string $p): bool => $p !== ''));
        $fullBody = implode("\n\n", $parts);

        if ($prefixLen >= self::MAX_PREVIEW_CHARS) {
            return $this->boundToLimit($prefix.$fullBody);
        }

        $remaining = self::MAX_PREVIEW_CHARS - $prefixLen;
        if (mb_strlen($fullBody, 'UTF-8') <= $remaining) {
            return $prefix.$fullBody;
        }

        if (! $reserveMid) {
            return $prefix.$this->truncateMiddle($fullBody, $remaining);
        }

        $midLen = mb_strlen($midBlock, 'UTF-8');
        $sepLen = ($headText !== '' ? 2 : 0) + ($tailText !== '' ? 2 : 0);
        $headTailBudget = max(0, $remaining - $midLen - $sepLen);
        if ($headTailBudget <= 0) {
            return $prefix.mb_substr($midBlock, 0, $remaining, 'UTF-8');
        }

        $headLen = mb_strlen($headText, 'UTF-8');
        $tailLen = mb_strlen($tailText, 'UTF-8');
        if ($headLen + $tailLen <= $headTailBudget) {
            return $prefix.$fullBody;
        }

        $headCap = $tailText === '' ? $headTailBudget : (int) ceil($headTailBudget * 0.60);
        $tailCap = $headTailBudget - $headCap;
        if ($headLen < $headCap) {
            $tailCap += ($headCap - $headLen);
            $headCap = $headLen;
        } elseif ($tailLen < $tailCap) {
            $headCap += ($tailCap - $tailLen);
            $tailCap = $tailLen;
        }

        $boundedHead = $headText !== '' ? $this->truncateSide($headText, $headCap, fromStart: true) : '';
        $boundedTail = $tailText !== '' ? $this->truncateSide($tailText, $tailCap, fromStart: false) : '';
        $boundedParts = array_values(array_filter([$boundedHead, $midBlock, $boundedTail], static fn (string $p): bool => $p !== ''));

        return $prefix.implode("\n\n", $boundedParts);
    }

    private function truncateSide(string $text, int $maxChars, bool $fromStart): string
    {
        if ($maxChars <= 0) {
            return '';
        }

        $len = mb_strlen($text, 'UTF-8');
        if ($len <= $maxChars) {
            return $text;
        }

        $ellipsis = $fromStart ? "\n[...]" : "[...]\n";
        $ellipsisLen = mb_strlen($ellipsis, 'UTF-8');
        if ($maxChars <= $ellipsisLen) {
            return $fromStart
                ? mb_substr($text, 0, $maxChars, 'UTF-8')
                : mb_substr($text, $len - $maxChars, $maxChars, 'UTF-8');
        }

        $slice = $maxChars - $ellipsisLen;

        return $fromStart
            ? rtrim(mb_substr($text, 0, $slice, 'UTF-8')).$ellipsis
            : $ellipsis.ltrim(mb_substr($text, $len - $slice, $slice, 'UTF-8'));
    }

    /**
     * Scans omitted middle pages for section headers, TOC lines, and totals lines,
     * preserving their `[page:N]` source anchor.
     *
     * @param  list<array{page: int, text: string}>  $middlePages
     * @return list<array{page: int, category: 'toc'|'totals'|'section', line: string}>
     */
    private function extractMiddlePageHints(array $middlePages): array
    {
        $hints = [];
        $seen = [];

        foreach ($middlePages as $pageEntry) {
            $pageNum = $pageEntry['page'];
            $lines = preg_split('/\r\n|\r|\n/', $pageEntry['text']);
            if ($lines === false) {
                continue;
            }

            foreach ($lines as $rawLine) {
                $line = trim((string) preg_replace('/\s+/u', ' ', $rawLine));
                if ($line === '' || mb_strlen($line, 'UTF-8') < 3) {
                    continue;
                }

                $category = $this->classifyMiddleHintLine($line);
                if ($category === null) {
                    continue;
                }

                if (mb_strlen($line, 'UTF-8') > 220) {
                    $line = rtrim(mb_substr($line, 0, 217, 'UTF-8')).'...';
                }

                $dedupKey = mb_strtolower($line, 'UTF-8');
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = true;

                $hints[] = [
                    'page' => $pageNum,
                    'category' => $category,
                    'line' => "[page:{$pageNum}] {$line}",
                ];
            }
        }

        return $hints;
    }

    /**
     * @return 'toc'|'totals'|'section'|null
     */
    private function classifyMiddleHintLine(string $line): ?string
    {
        if (preg_match('/^(?:содержание|оглавление|table\s+of\s+contents)\b/iu', $line) === 1
            || preg_match('/^.{3,120}\.{3,}\s*\d+\s*$/u', $line) === 1
            || preg_match('/^(?:раздел|глава|section|chapter)\b.*\b(?:стр\.?|page)\s*\d+\b/iu', $line) === 1) {
            return 'toc';
        }

        if (preg_match('/(?:^|[^\p{L}\p{N}_])(?:итог[о]?|всего|ндс|прямые\s+затраты|накладные\s+расходы|сметная\s+прибыль|компенсац\w*\s+(?:входного\s+)?ндс|к\s+оплате|total|subtotal|grand\s+total|vat)(?:[^\p{L}\p{N}_]|$)/iu', $line) === 1) {
            return 'totals';
        }

        if ($this->hasEstimateSignal($line)
            || preg_match('/^(?:раздел|подраздел|глава|секция|часть|локальн(?:ая|ый)\s+смет[а-я]*|объектн(?:ая|ый)\s+смет[а-я]*|сводн(?:ый|ая)\s+сметн[а-я]*|ведомость\s+объ[её]мов|смет[аы]\s*№|section|chapter)\b/iu', $line) === 1
            || preg_match('/^(?:\d+\.(?:\d+\.)*)\s+\p{Lu}/u', $line) === 1) {
            return 'section';
        }

        return null;
    }

    /**
     * @param  list<array{page: int, text: string}>  $middlePages
     * @param  list<array{page: int, category: 'toc'|'totals'|'section', line: string}>  $hints
     */
    private function formatMiddleHintsBlock(array $middlePages, array $hints, int $maxChars): string
    {
        if ($middlePages === []) {
            return '';
        }
        $first = reset($middlePages);
        $last = end($middlePages);
        $firstPage = $first['page'];
        $lastPage = $last['page'];
        $omitted = count($middlePages);
        $header = "[... middle pages {$firstPage}..{$lastPage} ({$omitted} pages): preserved section/TOC/totals hints ...]";

        if ($maxChars <= mb_strlen($header, 'UTF-8') + 16) {
            return $header;
        }

        $bodyBudget = $maxChars - mb_strlen($header, 'UTF-8') - 2;
        $allLines = array_column($hints, 'line');
        $joinedAll = implode("\n", $allLines);

        if (mb_strlen($joinedAll, 'UTF-8') <= $bodyBudget) {
            return $header."\n".$joinedAll;
        }

        // Reserve separate budget per category (TOC, section, totals) so repeated totals
        // cannot crowd out unique TOC/section hints, then redistribute unused spare budget.
        $buckets = ['toc' => [], 'section' => [], 'totals' => []];
        foreach ($hints as $idx => $hint) {
            $buckets[$hint['category']][$idx] = $hint['line'];
        }

        $selected = $this->selectCategoryHints($buckets, $bodyBudget);

        ksort($selected, SORT_NUMERIC);
        if ($selected === []) {
            return $header;
        }

        return $header."\n".implode("\n", $selected);
    }

    /**
     * @param  array{toc: array<int, string>, section: array<int, string>, totals: array<int, string>}  $buckets
     * @return array<int, string>
     */
    private function selectCategoryHints(array $buckets, int $bodyBudget): array
    {
        $weights = ['toc' => 0.35, 'section' => 0.35, 'totals' => 0.30];
        $activeWeightSum = 0.0;
        foreach ($weights as $category => $weight) {
            if ($buckets[$category] !== []) {
                $activeWeightSum += $weight;
            }
        }
        if ($activeWeightSum <= 0.0) {
            return [];
        }

        $selected = [];
        $usedChars = 0;

        foreach (['toc', 'section', 'totals'] as $category) {
            $items = $buckets[$category];
            if ($items === []) {
                continue;
            }
            $catCap = (int) floor($bodyBudget * ($weights[$category] / $activeWeightSum));
            $catUsed = 0;
            $step = $category === 'toc' ? 1 : max(1, (int) floor(count($items) / 40));

            $pos = 0;
            foreach ($items as $idx => $line) {
                if ($pos++ % $step !== 0) {
                    continue;
                }
                $addLen = mb_strlen($line, 'UTF-8') + 1;
                if ($catUsed + $addLen > $catCap || $usedChars + $addLen > $bodyBudget) {
                    continue;
                }
                $selected[$idx] = $line;
                $catUsed += $addLen;
                $usedChars += $addLen;
            }
        }

        // Fill any remaining unused budget from unselected hints (TOC -> section -> totals).
        foreach (['toc', 'section', 'totals'] as $category) {
            foreach ($buckets[$category] as $idx => $line) {
                if (isset($selected[$idx])) {
                    continue;
                }
                $addLen = mb_strlen($line, 'UTF-8') + 1;
                if ($usedChars + $addLen > $bodyBudget) {
                    continue;
                }
                $selected[$idx] = $line;
                $usedChars += $addLen;
            }
        }

        return $selected;
    }

    private function truncateMiddle(string $text, int $maxChars): string
    {
        if ($maxChars <= 0) {
            return '';
        }

        $len = mb_strlen($text, 'UTF-8');
        if ($len <= $maxChars) {
            return $text;
        }

        $marker = "\n\n[... middle truncated to keep screening preview bounded ...]\n\n";
        $markerLen = mb_strlen($marker, 'UTF-8');
        if ($maxChars <= $markerLen + 20) {
            return mb_substr($text, 0, $maxChars, 'UTF-8');
        }

        $available = $maxChars - $markerLen;
        $headLen = (int) ceil($available * 0.60);
        $tailLen = $available - $headLen;

        $head = rtrim(mb_substr($text, 0, $headLen, 'UTF-8'));
        $tail = ltrim(mb_substr($text, $len - $tailLen, $tailLen, 'UTF-8'));

        return $head.$marker.$tail;
    }

    private function boundToLimit(string $text): string
    {
        return $this->truncateMiddle($text, self::MAX_PREVIEW_CHARS);
    }

    /**
     * @return list<array{page: int, text: string}>|null
     */
    private function splitAnchoredPages(string $text): ?array
    {
        if (preg_match_all('/^\[page:([0-9]+)\]\r?$/m', $text, $matches, PREG_OFFSET_CAPTURE) === false || $matches[0] === []) {
            return null;
        }

        $pages = [];
        foreach ($matches[0] as $i => $match) {
            $marker = $match[0];
            $offset = $match[1];
            $pageNum = (int) ($matches[1][$i][0] ?? 0);
            $start = $offset + strlen($marker);
            $end = $matches[0][$i + 1][1] ?? strlen($text);
            $pages[] = [
                'page' => $pageNum,
                'text' => trim(substr($text, $start, $end - $start), "\r\n"),
            ];
        }

        return $pages;
    }

    /**
     * @param  list<array{page: int, text: string}>  $pages
     */
    private function renderPages(array $pages): string
    {
        $blocks = [];
        foreach ($pages as $page) {
            $blocks[] = "[page:{$page['page']}]\n".$page['text'];
        }

        return implode("\n\n", $blocks);
    }

    private function slicePlainLines(string $text, int $headLines, int $tailLines): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text);
        if ($lines === false) {
            return $text;
        }

        $total = count($lines);
        if ($total <= $headLines + $tailLines) {
            return implode("\n", $lines);
        }

        $head = array_slice($lines, 0, $headLines);
        $tail = $tailLines > 0 ? array_slice($lines, $total - $tailLines, $tailLines) : [];
        $omitted = $total - count($head) - count($tail);

        return implode("\n", [
            ...$head,
            "[... omitted {$omitted} middle lines ...]",
            ...$tail,
        ]);
    }

    /**
     * @param  list<array{page: int, text: string}>|null  $pages
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $coverage
     * @return array{
     *     ocr_page_ratio: float,
     *     low_confidence_pages: int,
     *     proved_blank_pages: int,
     *     avg_chars_per_page: int,
     *     has_vector_text_layer: bool
     * }
     */
    private function computePdfStats(
        ?array $pages,
        array $meta,
        array $coverage,
        int $totalPages,
        string $rawText,
    ): array {
        $ocrPages = 0;
        $nativePages = 0;
        $provedBlankPages = 0;
        $lowConfidencePages = 0;

        $coveragePages = is_array($coverage['pages'] ?? null) ? $coverage['pages'] : [];
        foreach ($coveragePages as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $status = $entry['status'] ?? null;
            if ($status === PageTextStatus::OcrText->value) {
                $ocrPages++;
            } elseif ($status === PageTextStatus::NativeText->value) {
                $nativePages++;
            } elseif ($status === PageTextStatus::ProvedBlank->value) {
                $provedBlankPages++;
            } elseif (in_array($status, [PageTextStatus::Unrecognized->value, PageTextStatus::Failed->value], true)) {
                $lowConfidencePages++;
            }
        }

        $pageDenom = max(1, $totalPages);
        $ocrRatio = is_numeric($meta['ocr_page_ratio'] ?? null)
            ? round((float) $meta['ocr_page_ratio'], 4)
            : ($coveragePages !== [] ? round($ocrPages / $pageDenom, 4) : 0.0);

        $lowConfidence = $this->resolveNonNegativeInt($meta['low_confidence_pages'] ?? null) ?? $lowConfidencePages;
        $provedBlank = $this->resolveNonNegativeInt($meta['proved_blank_pages'] ?? null) ?? $provedBlankPages;

        $avgChars = $this->resolveNonNegativeInt($meta['avg_chars_per_page'] ?? null);
        if ($avgChars === null) {
            $nonWs = 0;
            if ($pages !== null) {
                foreach ($pages as $page) {
                    $stripped = preg_replace('/\s+/u', '', $page['text']);
                    $nonWs += is_string($stripped) ? mb_strlen($stripped, 'UTF-8') : 0;
                }
            } else {
                $stripped = preg_replace('/\s+/u', '', $rawText);
                $nonWs = is_string($stripped) ? mb_strlen($stripped, 'UTF-8') : 0;
            }
            $avgChars = (int) round($nonWs / $pageDenom);
        }

        $hasVector = is_bool($meta['has_vector_text_layer'] ?? null)
            ? $meta['has_vector_text_layer']
            : ($nativePages > 0 || ($ocrRatio < 1.0 && $avgChars > 0));

        return [
            'ocr_page_ratio' => $ocrRatio,
            'low_confidence_pages' => $lowConfidence,
            'proved_blank_pages' => $provedBlank,
            'avg_chars_per_page' => $avgChars,
            'has_vector_text_layer' => $hasVector,
        ];
    }

    /**
     * @return list<array{name: string, rows: list<string>, cols: int}>
     */
    private function parseRenderedSheets(string $content): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $content);
        if ($lines === false) {
            return [];
        }

        $sheets = [];
        $current = null;

        foreach ($lines as $line) {
            if (trim($line) === DeterministicSpreadsheetEstimateParser::TEXT_GRID_ESCAPED_MARKER) {
                continue;
            }
            if (str_starts_with($line, '## SHEET: ')) {
                if ($current !== null) {
                    $sheets[] = $current;
                }
                $current = [
                    'name' => trim(substr($line, strlen('## SHEET: '))),
                    'rows' => [],
                    'cols' => 0,
                ];

                continue;
            }

            if ($current === null) {
                if (trim($line) === '') {
                    continue;
                }
                $current = ['name' => 'Лист 1', 'rows' => [], 'cols' => 0];
            }

            if (preg_match('/^\[sheet:\d+:row:\d+\]$/', $line) === 1 || trim($line) === '') {
                continue;
            }

            $current['rows'][] = $line;
            $colCount = substr_count($line, "\t");
            if ($colCount > $current['cols']) {
                $current['cols'] = $colCount;
            }
        }

        if ($current !== null) {
            $sheets[] = $current;
        }

        return $sheets;
    }

    private function hasEstimateSignal(string $line): bool
    {
        return preg_match('/(?<![\p{L}\d])(?:ЛСР|ССРСС|сметн(?:ая|ой)\s+стоимост[ьи]?|(?:ГЭСН|ФЕР|ТЕР)[а-я]{0,2}\s*\d{2}[-.]\d{2})(?!\p{L})/iu', $line) === 1;
    }

    /**
     * Preserve one bounded example from later sheets even if the full previews are truncated.
     *
     * @param  list<array{name: string, rows: list<string>, cols: int}>  $parsedSheets
     * @param  array<string, mixed>  $rawManifest
     */
    private function additionalSheetSamples(array $parsedSheets, array $rawManifest): string
    {
        if ($parsedSheets === [] && is_array($rawManifest['previews'] ?? null)) {
            foreach ($rawManifest['previews'] as $entry) {
                if (is_array($entry)) {
                    $parsedSheets[] = [
                        'name' => is_string($entry['sheet'] ?? null) ? $entry['sheet'] : 'Sheet',
                        'rows' => [...$this->stringList($entry['head_rows'] ?? []), ...$this->stringList($entry['tail_rows'] ?? [])],
                        'cols' => 0,
                    ];
                }
            }
        }
        $later = array_slice($parsedSheets, self::EXCEL_PREVIEW_SHEETS);
        $signals = [];
        $examples = [];
        foreach ($later as $sheet) {
            $sample = null;
            $signal = false;
            foreach ($sheet['rows'] as $row) {
                $sample ??= $row;
                if (in_array($this->classifyMiddleHintLine(trim($row)), ['section', 'totals'], true)) {
                    $sample = $row;
                    $signal = true;
                    break;
                }
            }
            if ($sample === null) {
                continue;
            }
            $line = '[sheet '.mb_substr($sheet['name'], 0, 64).'] '.mb_substr($sample, 0, 200);
            if ($signal) {
                $signals[] = $line;
            } elseif (count($examples) < 32) {
                $examples[] = $line;
            }
            if (count($signals) >= 32) {
                break;
            }
        }

        return mb_substr(implode("\n", [...$signals, ...$examples]), 0, 4096);
    }

    /**
     * @param  list<array{name: string, rows: list<string>, cols: int}>  $parsedSheets
     * @param  array<string, mixed>  $rawManifest
     */
    private function buildExcelBody(array $parsedSheets, array $rawManifest, int $headRows, int $tailRows): string
    {
        $blocks = [];

        if ($parsedSheets !== []) {
            $previewSheets = array_slice($parsedSheets, 0, self::EXCEL_PREVIEW_SHEETS);
            foreach ($previewSheets as $sheet) {
                $blocks[] = $this->renderSheetPreview($sheet['name'], $sheet['rows'], $headRows, $tailRows);
            }
            $remaining = count($parsedSheets) - count($previewSheets);
            if ($remaining > 0) {
                $blocks[] = "[... {$remaining} more visible sheets listed in workbook_manifest ...]";
            }

            return implode("\n\n", $blocks);
        }

        $manifestPreviews = is_array($rawManifest['previews'] ?? null) ? $rawManifest['previews'] : [];
        foreach (array_slice($manifestPreviews, 0, self::EXCEL_PREVIEW_SHEETS) as $preview) {
            if (! is_array($preview)) {
                continue;
            }
            $name = is_string($preview['sheet'] ?? null) ? $preview['sheet'] : 'Sheet';
            $head = $this->stringList($preview['head_rows'] ?? []);
            $tail = $this->stringList($preview['tail_rows'] ?? []);
            $total = $this->resolveNonNegativeInt($preview['rows'] ?? null) ?? (count($head) + count($tail));
            $headSlice = array_slice($head, 0, $headRows);
            $tailSlice = $tailRows > 0 ? array_slice($tail, max(0, count($tail) - $tailRows)) : [];

            $sheetLines = ["## SHEET: {$name} (rows={$total})"];
            foreach ($headSlice as $rowLine) {
                $sheetLines[] = $rowLine;
            }
            if ($tailSlice !== []) {
                $omitted = max(0, $total - count($headSlice) - count($tailSlice));
                if ($omitted > 0) {
                    $sheetLines[] = "[... omitted {$omitted} middle rows ...]";
                }
                foreach ($tailSlice as $rowLine) {
                    $sheetLines[] = $rowLine;
                }
            }
            $blocks[] = implode("\n", $sheetLines);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @param  list<string>  $rows
     */
    private function renderSheetPreview(string $sheetName, array $rows, int $headRows, int $tailRows): string
    {
        $total = count($rows);
        $lines = ["## SHEET: {$sheetName} (rows={$total})"];

        if ($total <= $headRows + $tailRows) {
            foreach ($rows as $rowLine) {
                $lines[] = $rowLine;
            }

            return implode("\n", $lines);
        }

        $head = array_slice($rows, 0, $headRows);
        $tail = $tailRows > 0 ? array_slice($rows, $total - $tailRows, $tailRows) : [];
        $omitted = $total - count($head) - count($tail);

        foreach ($head as $rowLine) {
            $lines[] = $rowLine;
        }
        if ($omitted > 0) {
            $lines[] = "[... omitted {$omitted} middle rows ...]";
        }
        foreach ($tail as $rowLine) {
            $lines[] = $rowLine;
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function pageLimits(): array
    {
        $settings = $this->resolveSettings();

        return [
            max(1, $settings !== null ? $settings->screening_preview_head_pages : self::DEFAULT_HEAD_PAGES),
            max(0, $settings !== null ? $settings->screening_preview_tail_pages : self::DEFAULT_TAIL_PAGES),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function excelRowLimits(): array
    {
        $settings = $this->resolveSettings();

        return [
            max(1, $settings !== null ? $settings->screening_excel_preview_head_rows : self::DEFAULT_EXCEL_HEAD_ROWS),
            max(0, $settings !== null ? $settings->screening_excel_preview_tail_rows : self::DEFAULT_EXCEL_TAIL_ROWS),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stringKeyMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $out[$key] = $item;
            }
        }

        return $out;
    }

    private function resolveSettings(): ?EstimateParsingSettings
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        try {
            return app(EstimateParsingSettings::class);
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function resolveExtension(?string $filename, array $meta, string $kind): string
    {
        if ($filename !== null && $filename !== '') {
            $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext !== '') {
                return $ext;
            }
        }

        foreach (['source_format', 'fallback_from', 'extension'] as $key) {
            $candidate = $this->stringOrNull($meta[$key] ?? null);
            if ($candidate !== null) {
                return strtolower($candidate);
            }
        }

        return match ($kind) {
            RepresentationKind::TextGrid->value => 'xlsx',
            RepresentationKind::StructuredXml->value => 'xml',
            default => 'pdf',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return [];
            }

            /** @var array<string, mixed> $result */
            $result = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $result[$key] = $value;
                }
            }

            return $result;
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function resolvePositiveInt(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0
            ? (int) $value
            : null;
    }

    private function resolveNonNegativeInt(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= 0
            ? (int) $value
            : null;
    }
}
