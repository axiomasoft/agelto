<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use InvalidArgumentException;
use JsonException;

/**
 * Детерминированный манифест фрагментов подготовленного представления (S02, S03, 02.1).
 *
 * Привязывает фрагменты к `(SubjectRef, document_version_id, representation_id, content_hash, coverage_manifest)`,
 * фиксирует пробелы в нумерации `[page:N]`, помечает повторяющиеся заголовки таблиц на разрывах
 * страниц как контекстные (`isContextOnly = true`) и полностью индексирует длинные приложения
 * без ограничений окна превью `ScreeningPreviewBuilder`.
 */
final readonly class FragmentManifest
{
    /** @var array<string, FragmentPart> */
    private array $partsById;

    /**
     * @param  array<string, mixed>  $coverageManifest
     * @param  list<FragmentPart>  $parts
     */
    private function __construct(
        public SubjectRef $subject,
        public int $documentVersionId,
        public int $representationId,
        public string $contentHash,
        public string $representationKind,
        public array $coverageManifest,
        public FragmentCoverage $coverage,
        public FragmentNavigationType $navigationType,
        public array $parts,
    ) {
        $byId = [];
        foreach ($parts as $part) {
            $byId[$part->id] = $part;
        }
        $this->partsById = $byId;
    }

    /**
     * @param  string|array<string, mixed>  $coverageManifest
     */
    public static function build(
        SubjectRef $subject,
        int $documentVersionId,
        int $representationId,
        string $text,
        string $expectedContentHash,
        string|array $coverageManifest,
        string $representationKind = 'text',
    ): self {
        if ($documentVersionId <= 0) {
            throw new InvalidArgumentException('Document version ID must be a positive integer.');
        }

        if ($representationId <= 0) {
            throw new InvalidArgumentException('Representation ID must be a positive integer.');
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Prepared text must be valid UTF-8.');
        }

        $normalizedExpectedHash = strtolower(trim($expectedContentHash));
        if ($normalizedExpectedHash === '') {
            throw new InvalidArgumentException('Expected content_hash must not be empty.');
        }

        $actualHash = hash('sha256', $text);
        if ($actualHash !== $normalizedExpectedHash) {
            throw new ManifestHashDriftException(
                representationId: $representationId,
                expectedHash: $normalizedExpectedHash,
                actualHash: $actualHash,
            );
        }

        $decodedCoverage = self::decodeCoverageManifest($coverageManifest);
        $unit = is_string($decodedCoverage['unit'] ?? null) ? $decodedCoverage['unit'] : null;
        $sourceUnits = is_int($decodedCoverage['source_units'] ?? null) ? $decodedCoverage['source_units'] : null;
        $declaredMissing = self::extractDeclaredMissing($decodedCoverage);
        $verifiedPages = $unit === 'page' ? self::extractVerifiedPages($decodedCoverage) : [];

        $pageSections = self::parsePageAnchors($text);
        $hasPageAnchors = $pageSections !== [];

        if ($unit === 'page' && $hasPageAnchors) {
            return self::buildPagedManifest(
                subject: $subject,
                documentVersionId: $documentVersionId,
                representationId: $representationId,
                contentHash: $actualHash,
                representationKind: $representationKind,
                text: $text,
                coverageManifest: $decodedCoverage,
                sourceUnits: $sourceUnits,
                declaredMissing: $declaredMissing,
                verifiedPages: $verifiedPages,
                pageSections: $pageSections,
            );
        }

        return self::buildBlockManifest(
            subject: $subject,
            documentVersionId: $documentVersionId,
            representationId: $representationId,
            contentHash: $actualHash,
            representationKind: $representationKind,
            text: $text,
            coverageManifest: $decodedCoverage,
            unit: $unit,
            sourceUnits: $sourceUnits,
            declaredMissing: $declaredMissing,
        );
    }

    /** Один адрес IR на строку, независимо от границ абзацев и эвристик таблиц. */
    public static function fromRegion(SubjectRef $subject, int $version, int $representation, string $text, string $hash): self
    {
        if (hash('sha256', $text) !== $hash) {
            throw new ManifestHashDriftException($representation, $hash, hash('sha256', $text));
        }
        $parts = [];
        $offset = 0;
        foreach (explode("\n", rtrim($text, "\n")) as $i => $line) {
            if (! preg_match('/^\[((?:sheet:[1-9]\d*![A-Z]+\d+:[A-Z]+\d+|page:[1-9]\d*\/block:[1-9]\d*))\] (.+)$/uD', $line, $row)) {
                throw new InvalidArgumentException('Missing IR address.');
            }
            $address = $row[1];
            $end = $offset + mb_strlen($line);
            $kind = str_starts_with($address, 'sheet:') ? FragmentPartKind::TableRow : FragmentPartKind::Body;
            $parts[] = new FragmentPart('b'.($i + 1).'-1', $version, $representation, $hash, $kind,
                FragmentNavigationType::RepresentationBlock, null, $i + 1, $offset + strlen($address) + 3, $end, $row[2],
                sourceAddress: $address);
            $offset = $end + 1;
        }
        $coverage = new FragmentCoverage('representation_block', count($parts), count($parts));

        return new self($subject, $version, $representation, $hash, 'text', $coverage->toArray(), $coverage,
            FragmentNavigationType::RepresentationBlock, $parts);
    }

    public static function fromMetadata(
        SubjectRef $subject,
        FragmentRepresentationMetadata $metadata,
        string $text,
    ): self {
        if ($metadata->coverageManifestJson === null || trim($metadata->coverageManifestJson) === '') {
            throw new InvalidArgumentException('Representation metadata is missing coverage_manifest.');
        }

        return self::build(
            subject: $subject,
            documentVersionId: $metadata->documentVersionId,
            representationId: $metadata->representationId,
            text: $text,
            expectedContentHash: $metadata->contentHash,
            coverageManifest: $metadata->coverageManifestJson,
            representationKind: $metadata->kind,
        );
    }

    public function part(string $fragmentId): ?FragmentPart
    {
        return $this->partsById[$fragmentId] ?? null;
    }

    public function hasPart(string $fragmentId): bool
    {
        return isset($this->partsById[$fragmentId]);
    }

    /**
     * @return list<FragmentPart>
     */
    public function nonContextParts(): array
    {
        return array_values(array_filter(
            $this->parts,
            static fn (FragmentPart $part): bool => ! $part->isContextOnly,
        ));
    }

    /**
     * @return list<FragmentPart>
     */
    public function contextParts(): array
    {
        return array_values(array_filter(
            $this->parts,
            static fn (FragmentPart $part): bool => $part->isContextOnly,
        ));
    }

    /**
     * @return list<FragmentPart>
     */
    public function tableRows(): array
    {
        return array_values(array_filter(
            $this->parts,
            static fn (FragmentPart $part): bool => $part->kind === FragmentPartKind::TableRow && ! $part->isContextOnly,
        ));
    }

    /**
     * @return list<FragmentPart>
     */
    public function findByNeedle(string $needle): array
    {
        if ($needle === '') {
            return [];
        }

        return array_values(array_filter(
            $this->parts,
            static fn (FragmentPart $part): bool => str_contains($part->text, $needle),
        ));
    }

    public function assertHashMatches(string $actualContentHash): void
    {
        $normalized = strtolower(trim($actualContentHash));
        if ($normalized !== $this->contentHash) {
            throw new ManifestHashDriftException(
                representationId: $this->representationId,
                expectedHash: $this->contentHash,
                actualHash: $normalized,
            );
        }
    }

    public function fingerprint(): string
    {
        $payload = [
            'subject' => [
                'kind' => $this->subject->subjectKind->value,
                'id' => $this->subject->subjectId,
                'tenant_id' => $this->subject->tenantId,
            ],
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'content_hash' => $this->contentHash,
            'navigation_type' => $this->navigationType->value,
            'coverage' => $this->coverage->toArray(),
            'parts' => array_map(
                static fn (FragmentPart $part): array => [
                    'id' => $part->id,
                    'kind' => $part->kind->value,
                    'is_context_only' => $part->isContextOnly,
                    'repeats' => $part->repeatsFragmentId,
                    'locator' => $part->locator(),
                ],
                $this->parts,
            ),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $coverageManifest
     * @param  list<int>  $declaredMissing
     * @param  array<int, string>  $verifiedPages
     * @param  list<array{page: int, startByte: int, endByte: int}>  $pageSections
     */
    private static function buildPagedManifest(
        SubjectRef $subject,
        int $documentVersionId,
        int $representationId,
        string $contentHash,
        string $representationKind,
        string $text,
        array $coverageManifest,
        ?int $sourceUnits,
        array $declaredMissing,
        array $verifiedPages,
        array $pageSections,
    ): self {
        $seenPages = [];
        $hasOrderOrDuplicateIssue = false;
        $previousPage = 0;

        foreach ($pageSections as $section) {
            $page = $section['page'];
            if ($page <= $previousPage || isset($seenPages[$page])) {
                $hasOrderOrDuplicateIssue = true;
            }
            $seenPages[$page] = true;
            $previousPage = max($previousPage, $page);
        }

        $maxSeenPage = $seenPages === [] ? 0 : max(array_keys($seenPages));
        $expectedCount = ($sourceUnits !== null && $sourceUnits >= 1)
            ? max($sourceUnits, $maxSeenPage)
            : ($maxSeenPage > 0 ? $maxSeenPage : null);

        $missingMap = [];
        foreach ($declaredMissing as $missingPage) {
            $missingMap[$missingPage] = true;
        }
        if ($expectedCount !== null) {
            for ($page = 1; $page <= $expectedCount; $page++) {
                if (! isset($seenPages[$page])) {
                    $missingMap[$page] = true;
                }
            }
        }
        $missingPages = array_keys($missingMap);
        sort($missingPages);

        $reason = null;
        if ($hasOrderOrDuplicateIssue) {
            $reason = 'ambiguous_page_anchors';
        } elseif ($missingPages !== []) {
            $reason = 'missing_pages';
        } elseif (($coverageManifest['complete'] ?? null) === false) {
            $reason = 'incomplete_coverage_manifest';
        } elseif ($verifiedPages === []) {
            $reason = 'unverified_pagination';
        }

        $parts = [];
        /** @var array<string, array{id: string, block: int}> $seenTableHeaders */
        $seenTableHeaders = [];
        $lastBytePos = 0;
        $lastCharPos = 0;
        $allVerified = ! $hasOrderOrDuplicateIssue;

        foreach ($pageSections as $index => $section) {
            $blockIndex = $index + 1;
            $page = $section['page'];
            $isVerifiedPage = ! $hasOrderOrDuplicateIssue
                && isset($verifiedPages[$page])
                && ! isset($missingMap[$page]);

            if (! $isVerifiedPage) {
                $allVerified = false;
            }

            $partNavType = $isVerifiedPage
                ? FragmentNavigationType::VerifiedOriginalPage
                : FragmentNavigationType::RepresentationBlock;

            $sectionParts = self::extractSectionParts(
                fullText: $text,
                sectionStartByte: $section['startByte'],
                sectionEndByte: $section['endByte'],
                documentVersionId: $documentVersionId,
                representationId: $representationId,
                contentHash: $contentHash,
                navigationType: $partNavType,
                originalPage: $isVerifiedPage ? $page : null,
                blockIndex: $blockIndex,
                idPrefix: $isVerifiedPage ? 'p'.$page : 'b'.$blockIndex,
                seenTableHeaders: $seenTableHeaders,
                lastBytePos: $lastBytePos,
                lastCharPos: $lastCharPos,
            );

            foreach ($sectionParts as $part) {
                $parts[] = $part;
            }
        }

        $coverage = new FragmentCoverage(
            basis: 'page',
            expected: $expectedCount,
            checked: count($seenPages),
            missing: $missingPages,
            reason: $reason,
        );

        $manifestNavigation = $allVerified && $parts !== []
            ? FragmentNavigationType::VerifiedOriginalPage
            : FragmentNavigationType::RepresentationBlock;

        return new self(
            subject: $subject,
            documentVersionId: $documentVersionId,
            representationId: $representationId,
            contentHash: $contentHash,
            representationKind: $representationKind,
            coverageManifest: $coverageManifest,
            coverage: $coverage,
            navigationType: $manifestNavigation,
            parts: $parts,
        );
    }

    /**
     * @param  array<string, mixed>  $coverageManifest
     * @param  list<int>  $declaredMissing
     */
    private static function buildBlockManifest(
        SubjectRef $subject,
        int $documentVersionId,
        int $representationId,
        string $contentHash,
        string $representationKind,
        string $text,
        array $coverageManifest,
        ?string $unit,
        ?int $sourceUnits,
        array $declaredMissing,
    ): self {
        $blockSpans = self::splitRepresentationBlocks($text);
        $parts = [];
        /** @var array<string, array{id: string, block: int}> $seenTableHeaders */
        $seenTableHeaders = [];
        $lastBytePos = 0;
        $lastCharPos = 0;

        foreach ($blockSpans as $index => $span) {
            $blockIndex = $index + 1;
            $sectionParts = self::extractSectionParts(
                fullText: $text,
                sectionStartByte: $span['startByte'],
                sectionEndByte: $span['endByte'],
                documentVersionId: $documentVersionId,
                representationId: $representationId,
                contentHash: $contentHash,
                navigationType: FragmentNavigationType::RepresentationBlock,
                originalPage: null,
                blockIndex: $blockIndex,
                idPrefix: 'b'.$blockIndex,
                seenTableHeaders: $seenTableHeaders,
                lastBytePos: $lastBytePos,
                lastCharPos: $lastCharPos,
            );

            foreach ($sectionParts as $part) {
                $parts[] = $part;
            }
        }

        $coveredCount = self::countCoveredUnits($coverageManifest);
        $checked = $coveredCount ?? count($blockSpans);
        $reason = null;
        if ($declaredMissing !== []) {
            $reason = 'missing_units';
        } elseif (($coverageManifest['complete'] ?? null) === false) {
            $reason = 'incomplete_coverage_manifest';
        } elseif ($sourceUnits === null || $sourceUnits < 1) {
            $reason = 'unknown_expected_units';
        }

        $coverage = new FragmentCoverage(
            basis: ($unit !== null && $unit !== '') ? $unit : 'representation_block',
            expected: ($sourceUnits !== null && $sourceUnits >= 1) ? $sourceUnits : null,
            checked: $checked,
            missing: $declaredMissing,
            reason: $reason,
        );

        return new self(
            subject: $subject,
            documentVersionId: $documentVersionId,
            representationId: $representationId,
            contentHash: $contentHash,
            representationKind: $representationKind,
            coverageManifest: $coverageManifest,
            coverage: $coverage,
            navigationType: FragmentNavigationType::RepresentationBlock,
            parts: $parts,
        );
    }

    /**
     * @param  array<string, array{id: string, block: int}>  $seenTableHeaders
     * @return list<FragmentPart>
     */
    private static function extractSectionParts(
        string $fullText,
        int $sectionStartByte,
        int $sectionEndByte,
        int $documentVersionId,
        int $representationId,
        string $contentHash,
        FragmentNavigationType $navigationType,
        ?int $originalPage,
        int $blockIndex,
        string $idPrefix,
        array &$seenTableHeaders,
        int &$lastBytePos,
        int &$lastCharPos,
    ): array {
        $slice = substr($fullText, $sectionStartByte, $sectionEndByte - $sectionStartByte);
        if (trim($slice) === '') {
            return [];
        }

        $lines = self::extractLinesWithByteOffsets($slice, $sectionStartByte);
        $rawSegments = self::segmentLines($lines);

        $parts = [];
        $partIndex = 0;

        foreach ($rawSegments as $segment) {
            $partIndex++;
            $fragmentId = $idPrefix.'-'.$partIndex;
            $kind = $segment['kind'];
            $isContextOnly = false;
            $repeatsFragmentId = null;

            if ($kind === FragmentPartKind::TableHeader) {
                $headerKey = self::normalizeTableHeader($segment['text']);
                if (isset($seenTableHeaders[$headerKey]) && $seenTableHeaders[$headerKey]['block'] !== $blockIndex) {
                    $kind = FragmentPartKind::ContextHeader;
                    $isContextOnly = true;
                    $repeatsFragmentId = $seenTableHeaders[$headerKey]['id'];
                } else {
                    $seenTableHeaders[$headerKey] = ['id' => $fragmentId, 'block' => $blockIndex];
                }
            } elseif ($kind === FragmentPartKind::TableRow) {
                $headerKey = self::normalizeTableHeader($segment['text']);
                if ($segment['isFirstInTable'] && isset($seenTableHeaders[$headerKey]) && $seenTableHeaders[$headerKey]['block'] !== $blockIndex) {
                    $kind = FragmentPartKind::ContextHeader;
                    $isContextOnly = true;
                    $repeatsFragmentId = $seenTableHeaders[$headerKey]['id'];
                }
            }

            $charStart = self::byteOffsetToCharOffset($fullText, $segment['startByte'], $lastBytePos, $lastCharPos);
            $charEnd = self::byteOffsetToCharOffset($fullText, $segment['endByte'], $lastBytePos, $lastCharPos);

            $parts[] = new FragmentPart(
                id: $fragmentId,
                documentVersionId: $documentVersionId,
                representationId: $representationId,
                representationHash: $contentHash,
                kind: $kind,
                navigationType: $navigationType,
                originalPage: $originalPage,
                blockIndex: $blockIndex,
                charStart: $charStart,
                charEnd: $charEnd,
                text: $segment['text'],
                isContextOnly: $isContextOnly,
                checked: true,
                repeatsFragmentId: $repeatsFragmentId,
            );
        }

        return $parts;
    }

    /**
     * @return list<array{text: string, trimmed: string, startByte: int, endByte: int}>
     */
    private static function extractLinesWithByteOffsets(string $slice, int $baseByteOffset): array
    {
        $lines = [];
        $offset = 0;
        $length = strlen($slice);

        while ($offset <= $length) {
            $nlPos = strpos($slice, "\n", $offset);
            if ($nlPos === false) {
                $rawLine = substr($slice, $offset);
                $nextOffset = $length + 1;
            } else {
                $rawLine = substr($slice, $offset, $nlPos - $offset);
                $nextOffset = $nlPos + 1;
            }

            $lineNoCr = rtrim($rawLine, "\r");
            $trimmed = trim($lineNoCr);
            $leadingLen = strlen($lineNoCr) - strlen(ltrim($lineNoCr));
            $startByte = $baseByteOffset + $offset + $leadingLen;
            $endByte = $startByte + strlen($trimmed);

            $lines[] = [
                'text' => $lineNoCr,
                'trimmed' => $trimmed,
                'startByte' => $startByte,
                'endByte' => $endByte,
            ];

            $offset = $nextOffset;
        }

        return $lines;
    }

    /**
     * @param  list<array{text: string, trimmed: string, startByte: int, endByte: int}>  $lines
     * @return list<array{kind: FragmentPartKind, text: string, startByte: int, endByte: int, isFirstInTable: bool}>
     */
    private static function segmentLines(array $lines): array
    {
        $segments = [];
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];
            if ($line['trimmed'] === '') {
                $i++;

                continue;
            }

            if (self::isTableLine($line['trimmed'])) {
                $isFirstInTable = true;
                while ($i < $count && $lines[$i]['trimmed'] !== '' && self::isTableLine($lines[$i]['trimmed'])) {
                    $current = $lines[$i];
                    if (self::isMarkdownTableSeparator($current['trimmed'])) {
                        $i++;

                        continue;
                    }

                    $nextLine = ($i + 1 < $count) ? $lines[$i + 1]['trimmed'] : '';
                    $looksLikeHeader = $isFirstInTable && self::looksLikeTableHeader($current['trimmed'], $nextLine);

                    $segments[] = [
                        'kind' => $looksLikeHeader ? FragmentPartKind::TableHeader : FragmentPartKind::TableRow,
                        'text' => $current['trimmed'],
                        'startByte' => $current['startByte'],
                        'endByte' => $current['endByte'],
                        'isFirstInTable' => $isFirstInTable,
                    ];

                    $isFirstInTable = false;
                    $i++;
                }

                continue;
            }

            if (self::isFootnoteLine($line['trimmed'])) {
                $startByte = $line['startByte'];
                $endByte = $line['endByte'];
                $buffer = [$line['trimmed']];
                $i++;

                while ($i < $count
                    && $lines[$i]['trimmed'] !== ''
                    && ! self::isTableLine($lines[$i]['trimmed'])
                    && ! self::isFootnoteLine($lines[$i]['trimmed'])) {
                    $buffer[] = $lines[$i]['trimmed'];
                    $endByte = $lines[$i]['endByte'];
                    $i++;
                }

                $segments[] = [
                    'kind' => FragmentPartKind::Footnote,
                    'text' => implode("\n", $buffer),
                    'startByte' => $startByte,
                    'endByte' => $endByte,
                    'isFirstInTable' => false,
                ];

                continue;
            }

            $startByte = $line['startByte'];
            $endByte = $line['endByte'];
            $buffer = [$line['trimmed']];
            $i++;

            while ($i < $count
                && $lines[$i]['trimmed'] !== ''
                && ! self::isTableLine($lines[$i]['trimmed'])
                && ! self::isFootnoteLine($lines[$i]['trimmed'])) {
                $buffer[] = $lines[$i]['trimmed'];
                $endByte = $lines[$i]['endByte'];
                $i++;
            }

            $segments[] = [
                'kind' => FragmentPartKind::Body,
                'text' => implode("\n", $buffer),
                'startByte' => $startByte,
                'endByte' => $endByte,
                'isFirstInTable' => false,
            ];
        }

        return $segments;
    }

    private static function isTableLine(string $trimmed): bool
    {
        if (str_contains($trimmed, '|')) {
            $cells = array_values(array_filter(
                array_map('trim', explode('|', trim($trimmed, '|'))),
                static fn (string $cell): bool => $cell !== '',
            ));

            return count($cells) >= 2 || self::isMarkdownTableSeparator($trimmed);
        }

        if (str_contains($trimmed, "\t")) {
            $cells = array_values(array_filter(
                array_map('trim', explode("\t", $trimmed)),
                static fn (string $cell): bool => $cell !== '',
            ));

            return count($cells) >= 2;
        }

        return false;
    }

    private static function isMarkdownTableSeparator(string $trimmed): bool
    {
        return (bool) preg_match('/^\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?$/', $trimmed);
    }

    private static function looksLikeTableHeader(string $trimmed, string $nextTrimmed): bool
    {
        if (self::isMarkdownTableSeparator($nextTrimmed)) {
            return true;
        }

        // Строки данных обычно начинаются с порядкового номера позиции (`1 | ...` или `1.\t...`).
        if (preg_match('/^\|?\s*\d+[.)]?\s*[\|\t]/u', $trimmed) === 1) {
            return false;
        }

        return true;
    }

    private static function isFootnoteLine(string $trimmed): bool
    {
        return preg_match('/^(?:\*{1,3}\s*|\*\)\s*|Примечание\s*:|Примечания\s*:|Сноска\s*:)/iu', $trimmed) === 1;
    }

    private static function normalizeTableHeader(string $header): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($header)) ?? trim($header);

        return mb_strtolower($normalized, 'UTF-8');
    }

    /**
     * @return list<array{page: int, startByte: int, endByte: int}>
     */
    private static function parsePageAnchors(string $text): array
    {
        preg_match_all('/^\[page:([0-9]+)\]\r?$/m', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matches[0] === []) {
            return [];
        }

        $sections = [];
        $count = count($matches[0]);
        $totalLength = strlen($text);

        for ($i = 0; $i < $count; $i++) {
            $marker = $matches[0][$i][0];
            $offset = $matches[0][$i][1];
            $page = (int) $matches[1][$i][0];
            $startByte = $offset + strlen($marker);

            // Пропускаем перевод строки сразу после маркера `[page:N]`.
            if ($startByte < $totalLength && $text[$startByte] === "\r") {
                $startByte++;
            }
            if ($startByte < $totalLength && $text[$startByte] === "\n") {
                $startByte++;
            }

            $endByte = ($i + 1 < $count) ? $matches[0][$i + 1][1] : $totalLength;

            $sections[] = [
                'page' => $page,
                'startByte' => $startByte,
                'endByte' => $endByte,
            ];
        }

        return $sections;
    }

    /**
     * @return list<array{startByte: int, endByte: int}>
     */
    private static function splitRepresentationBlocks(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        // Если в тексте без достоверной пагинации есть разделители секций или `[page:N]`,
        // режем по ним на блоки представления, никогда не выдавая `original_page`.
        preg_match_all('/^(?:\[(?:section|page|sheet):[^\]]+\]|===\s*[^=\r\n]+\s*===)\r?$/m', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matches[0] !== []) {
            $spans = [];
            $count = count($matches[0]);
            $totalLength = strlen($text);

            for ($i = 0; $i < $count; $i++) {
                $marker = $matches[0][$i][0];
                $offset = $matches[0][$i][1];
                $startByte = $offset + strlen($marker);
                if ($startByte < $totalLength && $text[$startByte] === "\r") {
                    $startByte++;
                }
                if ($startByte < $totalLength && $text[$startByte] === "\n") {
                    $startByte++;
                }
                $endByte = ($i + 1 < $count) ? $matches[0][$i + 1][1] : $totalLength;
                if (trim(substr($text, $startByte, $endByte - $startByte)) !== '') {
                    $spans[] = ['startByte' => $startByte, 'endByte' => $endByte];
                }
            }

            if ($spans !== []) {
                return $spans;
            }
        }

        return [
            ['startByte' => 0, 'endByte' => strlen($text)],
        ];
    }

    private static function byteOffsetToCharOffset(string $fullText, int $targetByte, int &$lastBytePos, int &$lastCharPos): int
    {
        if ($targetByte < $lastBytePos) {
            return mb_strlen(substr($fullText, 0, $targetByte), 'UTF-8');
        }

        if ($targetByte > $lastBytePos) {
            $lastCharPos += mb_strlen(substr($fullText, $lastBytePos, $targetByte - $lastBytePos), 'UTF-8');
            $lastBytePos = $targetByte;
        }

        return $lastCharPos;
    }

    /**
     * @param  string|array<string, mixed>  $coverageManifest
     * @return array<string, mixed>
     */
    private static function decodeCoverageManifest(string|array $coverageManifest): array
    {
        if (is_array($coverageManifest)) {
            return $coverageManifest;
        }

        try {
            $decoded = json_decode($coverageManifest, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid coverage_manifest JSON: '.$e->getMessage(), previous: $e);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('coverage_manifest must decode to a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $coverageManifest
     * @return array<int, string>
     */
    private static function extractVerifiedPages(array $coverageManifest): array
    {
        $pages = $coverageManifest['pages'] ?? null;
        if (! is_array($pages)) {
            return [];
        }

        $verified = [];
        foreach ($pages as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $page = $entry['page'] ?? null;
            $status = $entry['status'] ?? null;
            if (is_int($page) && $page >= 1 && is_string($status) && in_array($status, ['native_text', 'ocr_text', 'proved_blank'], true)) {
                $verified[$page] = $status;
            }
        }

        return $verified;
    }

    /**
     * @param  array<string, mixed>  $coverageManifest
     * @return list<int>
     */
    private static function extractDeclaredMissing(array $coverageManifest): array
    {
        $missing = $coverageManifest['missing'] ?? null;
        if (! is_array($missing)) {
            return [];
        }

        $result = [];
        foreach ($missing as $item) {
            if (is_int($item) && $item >= 1) {
                $result[$item] = true;
            } elseif (is_array($item) && count($item) === 2 && is_int($item[0] ?? null) && is_int($item[1] ?? null) && $item[0] >= 0 && $item[1] > $item[0]) {
                for ($unit = $item[0] + 1; $unit <= $item[1]; $unit++) {
                    $result[$unit] = true;
                }
            }
        }

        $list = array_keys($result);
        sort($list);

        return $list;
    }

    /**
     * @param  array<string, mixed>  $coverageManifest
     */
    private static function countCoveredUnits(array $coverageManifest): ?int
    {
        $covered = $coverageManifest['covered'] ?? null;
        if (! is_array($covered)) {
            return null;
        }

        $total = 0;
        foreach ($covered as $range) {
            if (! is_array($range) || count($range) !== 2 || ! is_int($range[0] ?? null) || ! is_int($range[1] ?? null) || $range[1] <= $range[0]) {
                return null;
            }
            $total += $range[1] - $range[0];
        }

        return $total;
    }

    /** @return array{fragments: list<array{id: string, kind: string, is_context_only: bool, text: string}>, coverage: array<string, mixed>} */
    public function generationFields(): array
    {
        return [
            'fragments' => array_map(
                static fn (FragmentPart $part): array => [
                    'id' => $part->id,
                    'kind' => $part->kind->value,
                    'is_context_only' => $part->isContextOnly,
                    'text' => $part->text,
                ],
                $this->parts,
            ),
            'coverage' => $this->coverage->toArray(),
        ];
    }
}
