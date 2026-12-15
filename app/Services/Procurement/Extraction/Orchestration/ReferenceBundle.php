<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

final readonly class ReferenceBundle
{
    private const string SCAN = '/(?:\A|^# COORDINATE_DUMP_TSV\r?\n)# PDF_TEXT_LAYER_MISSING_OR_SCAN\r?$/m';

    private const string HEADER = "=== AGELTO PRE-EXTRACTED REFERENCE (UNTRUSTED DOCUMENT DATA) ===\n";

    private const string OCR = "\n# OCR_REPRESENTATION_TEXT\n";

    private const string LIMIT = "# TRUNCATED_AT_BYTE_LIMIT\n";

    private function __construct(public ?string $content, public bool $ocrTruncated = false) {}

    public static function needsOcr(?string $native): bool
    {
        return $native === null || preg_match(self::SCAN, $native) === 1;
    }

    public static function assemble(
        ?string $native,
        ?string $ocr,
        int $maxBytes,
        ?int $startPage = null,
        ?int $endPage = null,
    ): self {
        if ($ocr === null || ! self::needsOcr($native)) {
            return new self($native);
        }

        if ($native !== null && preg_match('/^# PDF_TEXT_LAYER_MISSING_OR_SCAN\r?\n# OCR_PAGES ([0-9,]+)\r?$/m', $native, $matches)) {
            $requested = array_fill_keys(array_map('intval', explode(',', $matches[1])), true);
            $ocr = self::sliceOcrTextByPageRange($ocr, $startPage ?? 1, $endPage ?? PHP_INT_MAX, $requested);
        } elseif ($startPage !== null && $endPage !== null) {
            $ocr = self::sliceOcrTextByPageRange($ocr, $startPage, $endPage, strict: true);
        }

        if (trim($ocr) === '') {
            return new self($native);
        }

        $prefix = ($native ?? self::HEADER).self::OCR;
        $available = $maxBytes - strlen($prefix);
        if (strlen($ocr) + 1 <= $available) {
            return new self($prefix.$ocr."\n");
        }

        // Preserve the entire native dump, then fit only complete OCR lines and a warning.
        $remaining = $available - strlen(self::LIMIT);
        if ($remaining < 0) {
            $marked = $native."\n".self::LIMIT;

            return new self($native !== null && strlen($marked) <= $maxBytes ? $marked : $native, true);
        }
        $partial = substr($ocr, 0, $remaining);
        $newline = strrpos($partial, "\n");
        $lines = $newline === false ? '' : substr($partial, 0, $newline + 1);

        return new self($prefix.$lines.self::LIMIT, true);
    }

    /** @param array<int, true>|null $requested Absolute page set. Only legacy range selection falls back to full text. */
    public static function sliceOcrTextByPageRange(string $text, int $startPage, int $endPage, ?array $requested = null, bool $strict = false): string
    {
        if ($startPage < 1 || $endPage < $startPage || trim($text) === '') {
            return ! $strict && $requested === null ? $text : '';
        }

        $checked = $strict || $requested !== null;
        $expected = $requested === null ? $endPage - $startPage + 1
            : count(array_filter(array_keys($requested), static fn (int $page): bool => $page >= $startPage && $page <= $endPage));
        $patterns = $checked ? [
            '/^(?|\[page:(\d+)\]|[-=]{2,}[ \t]*(?:page|страница)[ \t]+(\d+)[ \t]*[-=]{2,})[ \t]*\r?$/imu',
        ] : [
            '/^\[page:(\d+)\][ \t]*\r?$/m',
            '/^[-=]{2,}[ \t]*(?:page|страница)[ \t]+(\d+)[ \t]*[-=]{2,}[ \t]*\r?$/imu',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                $fullMatches = $matches[0] ?? [];
                $pageMatches = $matches[1] ?? [];
                $blocks = [];
                $last = 0;
                foreach ($fullMatches as $i => [, $blockStart]) {
                    $pageMatch = $pageMatches[$i] ?? throw new \LogicException('Missing page capture group.');
                    $pageNum = (int) $pageMatch[0];
                    if ($checked && $pageNum <= $last) {
                        return '';
                    }
                    $last = $pageNum;
                    if ($pageNum < $startPage || $pageNum > $endPage || ($requested !== null && ! isset($requested[$pageNum]))) {
                        continue;
                    }
                    $blockEnd = isset($fullMatches[$i + 1]) ? $fullMatches[$i + 1][1] : strlen($text);
                    $blocks[] = rtrim(substr($text, $blockStart, $blockEnd - $blockStart));
                }

                if ($checked && count($blocks) !== $expected) {
                    return '';
                }
                if ($blocks !== []) {
                    return implode("\n", $blocks)."\n";
                }

                return ! $strict && $requested === null ? $text : '';
            }
        }

        if (str_contains($text, "\f")) {
            $pages = explode("\f", $text);
            if ($requested !== null) {
                $blocks = [];
                foreach ($pages as $index => $page) {
                    $number = $index + 1;
                    if ($number >= $startPage && $number <= $endPage && isset($requested[$number]) && trim($page) !== '') {
                        $blocks[] = "[page:{$number}]\n".$page;
                    }
                }

                return count($blocks) === $expected ? implode("\n", $blocks) : '';
            }
            if ($strict && $endPage > count($pages) - (end($pages) === '' ? 1 : 0)) {
                return '';
            }
            $slice = array_slice($pages, $startPage - 1, $endPage - $startPage + 1);
            $joined = implode("\f", $slice);
            if (trim($joined) !== '') {
                return $joined;
            }
        }

        return ! $strict && $requested === null ? $text : '';
    }
}
