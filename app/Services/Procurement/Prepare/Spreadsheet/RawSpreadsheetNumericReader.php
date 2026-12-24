<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use App\Support\Numbers\DecimalNormalizer;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use XMLReader;
use ZipArchive;

/**
 * Extracts exact source decimal strings from `.xlsx` (`<v>` in `xl/worksheets/sheet*.xml`)
 * and `.ods` (`office:value` in `content.xml`) BEFORE OpenSpout or PhpSpreadsheet coerces
 * numbers through IEEE 754 binary64 float (preserving e.g. `99999999999999.99` identically).
 */
final class RawSpreadsheetNumericReader
{
    private const int MAX_REPEAT_EXPAND = 1_000;

    /** @internal */
    public static function streamCells(string $path, XlsxCellIndex $index): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            throw new \UnexpectedValueException('Invalid workbook.');
        }
        try {
            if ($zip->numFiles > 10000) {
                throw new \UnexpectedValueException('Workbook directory limit.');
            }
            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if (! is_string($entry) || isset($parts[$entry])) {
                    throw new \UnexpectedValueException('Ambiguous workbook part.');
                }
                $parts[$entry] = true;
            }
            $remaining = 1048576;
            $book = self::xmlMember($zip, 'xl/workbook.xml', $remaining);
            $rels = self::xmlMember($zip, 'xl/_rels/workbook.xml.rels', $remaining);
            if ($book === null || $rels === null) {
                throw new \UnexpectedValueException('Missing workbook directory.');
            }
            $links = [];
            foreach (self::directory($rels, 'Relationships')->getElementsByTagNameNS('*', 'Relationship') as $rel) {
                $id = $rel->getAttribute('Id');
                if ($id === '' || isset($links[$id])) {
                    throw new \UnexpectedValueException('Ambiguous workbook link.');
                }
                $links[$id] = $rel;
            }
            $sheets = self::directory($book, 'workbook')->getElementsByTagNameNS('*', 'sheet');
            if ($sheets->length < 1 || $sheets->length > 1024) {
                throw new \UnexpectedValueException('Workbook sheet limit.');
            }
            $seen = [];
            $observations = new XlsxObservations($index);
            $remaining += 63 * 1048576;
            foreach ($sheets as $sheet) {
                $name = $sheet->getAttribute('name');
                $id = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                $link = $links[$id] ?? null;
                if (! $link || $name === '' || isset($seen[$name])
                    || ! str_ends_with($link->getAttribute('Type'), '/worksheet')
                    || ! in_array($link->getAttribute('TargetMode'), ['', 'Internal'], true)) {
                    throw new \UnexpectedValueException('Unsupported workbook link.');
                }
                $seen[$name] = true;
                $target = $link->getAttribute('Target');
                $part = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
                $stat = $zip->statName($part);
                if (! preg_match('~^xl/worksheets/[^/\\\\:?#]+\.xml$~D', $part) || ! isset($parts[$part]) || ! $stat
                    || $stat['size'] > min(25165824, 200 * max(1, $stat['comp_size']))) {
                    throw new \UnexpectedValueException('Unsupported sheet part.');
                }
                unset($parts[$part]);
                if ($stat['size'] < 1 || $stat['size'] > $remaining) {
                    throw new \UnexpectedValueException('Invalid worksheet size.');
                }
                if ($index->beginSheet($stat['crc'], $stat['size'])) {
                    $remaining -= $stat['size'];

                    continue;
                }
                $xml = self::xmlMember($zip, $part, $remaining);
                if ($xml === null) {
                    throw new \UnexpectedValueException('Invalid worksheet.');
                }
                $observations->inspect($name, $xml);
                unset($xml);
                if ($observations->incomplete($name)) {
                    throw new \UnexpectedValueException('Incomplete sheet.');
                }
                $index->endSheet($stat['crc'], $stat['size']);
            }
            foreach ($parts as $part => $_) {
                if (preg_match('~^xl/worksheets/[^/]+\.xml$~D', (string) $part)) {
                    throw new \UnexpectedValueException('Unlinked worksheet.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function directory(string $xml, string $root): \DOMDocument
    {
        $doc = new \DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null || $doc->documentElement?->localName !== $root) {
            throw new \UnexpectedValueException('Invalid workbook XML.');
        }

        return $doc;
    }

    /**
     * The optional Rust renderer exposes compact columns but no physical observations.
     * After its XML preflight, cross-check a bounded amount of source data without
     * materialising a second grid. Missing evidence stays incomplete.
     *
     * @param  array<string,mixed>  $manifest
     */
    public static function supplementManifest(string $path, array &$manifest): void
    {
        if (! is_array($manifest['source_sheets'] ?? null) || str_contains($path, '://')) {
            return;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            return;
        }
        $observations = new XlsxObservations;
        try {
            self::extractFromXlsx($zip, $observations, inventoryOnly: true);
        } finally {
            $zip->close();
        }
        $manifest['sheet_catalog'] = $observations->catalog();
        $visible = is_array($manifest['visible_sheets'] ?? null) ? $manifest['visible_sheets'] : [];
        foreach ($manifest['source_sheets'] as $i => $sheet) {
            if (! is_array($sheet) || ! is_string($sheet['name'] ?? null)) {
                continue;
            }
            $grid = $sheet['grid'] ?? null;
            $rendered = is_int($grid) && $grid > 0 ? ($visible[$grid - 1] ?? null) : null;
            $sheet['row_count'] = is_array($rendered) && is_int($rendered['rows'] ?? null) ? $rendered['rows'] : null;
            $sheet['observations'] = $observations->sheet($sheet['name']);
            $sheet['observations_incomplete'] = $observations->incomplete($sheet['name']);
            $manifest['source_sheets'][$i] = $sheet;
        }
    }

    /**
     * @return array<string, array<int, array<int, string>>> map[sheetName][1-basedRow][1-basedCol] => exact numeric string
     */
    public static function extract(string $filePath, string $extension, ?XlsxObservations $observations = null): array
    {
        $ext = strtolower(trim($extension));
        if (! in_array($ext, ['xlsx', 'ods'], true) || ! is_file($filePath)) {
            return [];
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            return [];
        }

        try {
            return match ($ext) {
                'xlsx' => self::extractFromXlsx($zip, $observations),
                'ods' => self::extractFromOds($zip),
            };
        } catch (\Throwable) {
            return [];
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, array<int, array<int, string>>>
     */
    private static function extractFromXlsx(ZipArchive $zip, ?XlsxObservations $observations, bool $inventoryOnly = false): array
    {
        $remaining = $inventoryOnly ? 4194304 : null;
        $workbookXml = self::xmlMember($zip, 'xl/workbook.xml', $remaining);
        $relsXml = self::xmlMember($zip, 'xl/_rels/workbook.xml.rels', $remaining);
        if (! is_string($workbookXml) || ! is_string($relsXml)) {
            return [];
        }

        $rels = self::parseWorkbookRels($relsXml);
        $sheets = self::parseWorkbookSheets($workbookXml, $rels, $observations);
        if ($sheets === []) {
            return [];
        }

        $result = [];
        foreach ($sheets as $sheetName => $entryPath) {
            $sheetXml = self::xmlMember($zip, $entryPath, $remaining);
            if (! is_string($sheetXml) || $sheetXml === '') {
                continue;
            }

            $observations?->inspect((string) $sheetName, $sheetXml);
            if ($inventoryOnly) {
                continue;
            }
            $rows = self::parseXlsxSheetXml($sheetXml);
            if ($rows !== []) {
                $result[$sheetName] = $rows;
            }
        }

        return $result;
    }

    private static function xmlMember(ZipArchive $zip, string $path, ?int &$remaining): ?string
    {
        $stat = $zip->statName($path);
        if ($stat === false || $stat['size'] < 1 || ($remaining !== null && $stat['size'] > $remaining)) {
            return null;
        }
        if ($remaining !== null) {
            $remaining -= $stat['size'];
        }
        $data = $zip->getFromIndex($stat['index'], $stat['size'] + 1);

        return is_string($data) && strlen($data) === $stat['size'] && crc32($data) === $stat['crc']
            && ! preg_match('/<!DOCTYPE|<!ENTITY/i', $data) ? $data : null;
    }

    /**
     * @return array<string, string> rId => zip entry path
     */
    private static function parseWorkbookRels(string $relsXml): array
    {
        $reader = new XMLReader;
        if (! @$reader->XML($relsXml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $rels = [];
        while (@$reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Relationship') {
                continue;
            }
            $id = $reader->getAttribute('Id');
            $target = $reader->getAttribute('Target');
            if (! is_string($id) || ! is_string($target) || $id === '' || $target === '') {
                continue;
            }
            $normalized = ltrim($target, '/');
            if (! str_starts_with($normalized, 'xl/')) {
                $normalized = 'xl/'.ltrim($normalized, './');
            }
            $rels[$id] = $normalized;
        }
        $reader->close();

        return $rels;
    }

    /**
     * @param  array<string, string>  $rels
     * @return array<string, string> sheetName => zip entry path
     */
    private static function parseWorkbookSheets(string $workbookXml, array $rels, ?XlsxObservations $observations): array
    {
        $reader = new XMLReader;
        if (! @$reader->XML($workbookXml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $sheets = [];
        $fallbackIdx = 1;
        while (@$reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'sheet') {
                continue;
            }
            $name = $reader->getAttribute('name');
            if (! is_string($name) || $name === '') {
                continue;
            }
            $rid = $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')
                ?? $reader->getAttribute('r:id');
            $path = (is_string($rid) && isset($rels[$rid]))
                ? $rels[$rid]
                : "xl/worksheets/sheet{$fallbackIdx}.xml";
            $observations?->declareSheet($name, $reader->getAttribute('state') ?? 'visible',
                is_string($rid) && isset($rels[$rid]) && ! isset($sheets[$name]));
            $sheets[$name] = $path;
            $fallbackIdx++;
        }
        $reader->close();

        return $sheets;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function parseXlsxSheetXml(string $sheetXml): array
    {
        $reader = new XMLReader;
        if (! @$reader->XML($sheetXml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $rows = [];
        $currentRow = 0;
        $currentCol = 0;
        $cellRow = 0;
        $cellCol = 0;
        $inNumericCell = false;
        $readingValue = false;
        $valueBuffer = '';

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $local = $reader->localName;
                if ($local === 'row') {
                    $rAttr = $reader->getAttribute('r');
                    $currentRow = (is_string($rAttr) && ctype_digit($rAttr)) ? (int) $rAttr : ($currentRow + 1);
                    $currentCol = 0;
                } elseif ($local === 'c') {
                    $type = $reader->getAttribute('t');
                    $ref = $reader->getAttribute('r');
                    if (is_string($ref) && $ref !== '') {
                        try {
                            [$colIdx, $rowIdx] = Coordinate::indexesFromString($ref);
                            $cellCol = $colIdx;
                            $cellRow = $rowIdx;
                            $currentCol = $colIdx;
                        } catch (\Throwable) {
                            $currentCol++;
                            $cellCol = $currentCol;
                            $cellRow = $currentRow;
                        }
                    } else {
                        $currentCol++;
                        $cellCol = $currentCol;
                        $cellRow = $currentRow;
                    }
                    $inNumericCell = ($type === null || $type === '' || $type === 'n') && ! $reader->isEmptyElement;
                    $readingValue = false;
                    $valueBuffer = '';
                } elseif ($inNumericCell && $local === 'v' && ! $reader->isEmptyElement) {
                    $readingValue = true;
                    $valueBuffer = '';
                }
            } elseif ($readingValue && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $valueBuffer .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                $local = $reader->localName;
                if ($local === 'v' && $readingValue) {
                    $readingValue = false;
                    $trimmed = trim($valueBuffer);
                    if ($trimmed !== '' && self::isRawNumericLiteral($trimmed)) {
                        $normalized = DecimalNormalizer::normalize($trimmed, allowLeadingDot: true) ?? $trimmed;
                        $rows[$cellRow][$cellCol] = $normalized;
                    }
                } elseif ($local === 'c') {
                    $inNumericCell = false;
                    $readingValue = false;
                    $valueBuffer = '';
                }
            }
        }
        $reader->close();

        return $rows;
    }

    /**
     * @return array<string, array<int, array<int, string>>>
     */
    private static function extractFromOds(ZipArchive $zip): array
    {
        $contentXml = $zip->getFromName('content.xml');
        if (! is_string($contentXml) || $contentXml === '') {
            return [];
        }

        $reader = new XMLReader;
        if (! @$reader->XML($contentXml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $result = [];
        $currentSheet = null;
        $rowIndex = 0;
        $rowRepeat = 1;
        $colIndex = 0;

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $local = $reader->localName;
                if ($local === 'table') {
                    $currentSheet = $reader->isEmptyElement
                        ? null
                        : ($reader->getAttribute('table:name') ?? $reader->getAttribute('name'));
                    $rowIndex = 0;
                    $rowRepeat = 1;
                } elseif ($currentSheet !== null && $local === 'table-row') {
                    $rep = $reader->getAttribute('table:number-rows-repeated') ?? $reader->getAttribute('number-rows-repeated');
                    $rowRepeat = (is_string($rep) && ctype_digit($rep)) ? max(1, (int) $rep) : 1;
                    $rowIndex++;
                    $colIndex = 0;
                    if ($reader->isEmptyElement) {
                        $rowIndex += max(0, $rowRepeat - 1);
                        $rowRepeat = 1;
                    }
                } elseif ($currentSheet !== null && ($local === 'table-cell' || $local === 'covered-table-cell')) {
                    $colRepRaw = $reader->getAttribute('table:number-columns-repeated') ?? $reader->getAttribute('number-columns-repeated');
                    $colRepeat = (is_string($colRepRaw) && ctype_digit($colRepRaw)) ? max(1, (int) $colRepRaw) : 1;
                    $valueType = $reader->getAttribute('office:value-type') ?? $reader->getAttribute('value-type');
                    $rawValue = $reader->getAttribute('office:value') ?? $reader->getAttribute('value');
                    $formula = $reader->getAttribute('table:formula') ?? $reader->getAttribute('formula');

                    if ($local === 'table-cell'
                        && $formula === null
                        && in_array($valueType, ['float', 'currency', 'percentage'], true)
                        && is_string($rawValue)
                        && self::isRawNumericLiteral(trim($rawValue))
                        && $colRepeat <= self::MAX_REPEAT_EXPAND
                        && $rowRepeat <= self::MAX_REPEAT_EXPAND) {
                        $normalized = DecimalNormalizer::normalize(trim($rawValue), allowLeadingDot: true) ?? trim($rawValue);
                        for ($r = 0; $r < $rowRepeat; $r++) {
                            for ($c = 1; $c <= $colRepeat; $c++) {
                                $result[$currentSheet][$rowIndex + $r][$colIndex + $c] = $normalized;
                            }
                        }
                    }

                    $colIndex += $colRepeat;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                $local = $reader->localName;
                if ($local === 'table-row') {
                    $rowIndex += max(0, $rowRepeat - 1);
                    $rowRepeat = 1;
                } elseif ($local === 'table') {
                    $currentSheet = null;
                }
            }
        }
        $reader->close();

        return $result;
    }

    private static function isRawNumericLiteral(string $value): bool
    {
        return preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?$/D', $value) === 1;
    }
}
