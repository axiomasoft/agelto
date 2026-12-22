<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;

/** Store only separators between IR values. Never store omitted text or undo redaction. */
final class PreparedIrBytes
{
    /** @param list<array<string,mixed>> $parts
     * @return list<string>|null
     */
    public static function separators(string $bytes, array $parts): ?array
    {
        $offset = 0;
        $gaps = [];
        foreach (self::values($parts) as $value) {
            if ($value === '' || ($next = strpos($bytes, $value, $offset)) === false) {
                return null;
            }
            $gap = substr($bytes, $offset, $next - $offset);
            if (! self::delimiter($gap)) {
                return null;
            }
            $gaps[] = $gap;
            $offset = $next + strlen($value);
        }
        $tail = substr($bytes, $offset);

        return $gaps !== [] && self::delimiter($tail) ? [...$gaps, $tail] : null;
    }

    private static function delimiter(string $gap): bool
    {
        return preg_match('/\A(?:[\s|]++|\[page:[1-9][0-9]{0,4}\]|## SHEET:)++\z/D', $gap) === 1 || $gap === '';
    }

    public static function restore(DocumentIrEnvelope $ir, string $preparedHash): ?string
    {
        $gaps = $ir->meta['separators'] ?? null;
        if ($ir->piiState !== PiiState::Clean || $ir->redactorVersion !== PiiRedactor::REDACTOR_VERSION
            || $ir->builderVersion !== DocumentIrEnvelope::BUILDER_VERSION
            || ($ir->meta['builder_version'] ?? null) !== $ir->builderVersion
            || ($ir->meta['pii_state'] ?? null) !== $ir->piiState->value
            || $ir->ocrQuality === DocumentIrEnvelope::OCR_LOW
            || ($ir->meta['ocr_quality'] ?? null) !== DocumentIrEnvelope::ocrQualityLabel($ir->ocrQuality)
            || ! is_array($gaps) || ! array_is_list($gaps)
            || $ir->kindFlags !== DocumentIrEnvelope::computeKindFlags($ir->parts)
            || count($ir->outline) !== count($ir->parts)) {
            return null;
        }
        if ($ir->ocrQuality === DocumentIrEnvelope::OCR_HIGH && count($ir->parts) !== ($ir->meta['page_count'] ?? null)) {
            return null;
        }
        foreach ($ir->parts as $index => $part) {
            // A digest of the surviving text alone cannot establish that all scan pages survived.
            if ($ir->ocrQuality === DocumentIrEnvelope::OCR_HIGH && ($part['kind'] !== 'flow'
                || ($part['page'] ?? null) !== $index + 1 || empty($part['blocks']))) {
                return null;
            }
            if (($ir->outline[$index]['part_index'] ?? null) !== $index
                || ($ir->outline[$index]['kind'] ?? null) !== ($part['kind'] ?? null)) {
                return null;
            }
        }
        $bytes = '';
        $i = 0;
        foreach (self::values($ir->parts) as $value) {
            if ($value === '' || ! is_string($gaps[$i] ?? null) || ! self::delimiter($gaps[$i])) {
                return null;
            }
            $bytes .= $gaps[$i].$value;
            $i++;
        }
        if ($i === 0 || count($gaps) !== $i + 1 || ! is_string($gaps[$i]) || ! self::delimiter($gaps[$i])) {
            return null;
        }
        $bytes .= $gaps[$i];

        return hash_equals($preparedHash, hash('sha256', $bytes)) ? $bytes : null;
    }

    /** @param list<array<string,mixed>> $parts
     * @return \Generator<int,string>
     */
    private static function values(array $parts): \Generator
    {
        foreach ($parts as $part) {
            if ($part['kind'] === 'flow' && is_array($part['blocks'] ?? null)) {
                foreach ($part['blocks'] as $block) {
                    yield is_array($block) && is_string($block['text'] ?? null) ? $block['text'] : '';
                }
            } elseif ($part['kind'] === 'grid' && is_array($part['rows'] ?? null)) {
                if (($part['explicit_sheet'] ?? false) === true) {
                    yield is_string($part['sheet']) ? $part['sheet'] : '';
                }
                foreach ($part['rows'] as $row) {
                    if (! is_array($row)) {
                        yield '';

                        return;
                    }
                    foreach ($row as $cell) {
                        yield is_array($cell) && is_string($cell[1] ?? null) ? $cell[1] : '';
                    }
                }
            } elseif ($part['kind'] === 'xml_tree' && is_array($part['tree'] ?? null) && is_string($part['tree']['raw'] ?? null)) {
                yield $part['tree']['raw'];
            } else {
                yield '';
            }
        }
    }
}
