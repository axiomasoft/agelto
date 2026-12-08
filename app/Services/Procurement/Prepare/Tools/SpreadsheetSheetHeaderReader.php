<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use XMLReader;
use ZipArchive;

/**
 * Читает заголовки листов (имя и состояние видимости) из контейнеров `.xlsx`, `.ods` и `.xlsb`
 * (включая разбор BIFF12 `workbook.bin`) без загрузки содержимого ячеек.
 */
final readonly class SpreadsheetSheetHeaderReader
{
    public function __construct(
        private XlsxResourceGuard $guard,
    ) {}

    /**
     * @return list<array{name: string, state: string}>|null
     */
    public function listXlsxSheetHeaders(string $path, int $maxDecodedBytes = 0, bool $checkXmlEntities = true): ?array
    {
        $realPath = $this->guard->resolveSafeLocalPath($path);
        if ($realPath === null) {
            return null;
        }

        $zip = new ZipArchive;
        if (@$zip->open($realPath, ZipArchive::CHECKCONS) !== true) {
            return null;
        }

        $maxDecoded = $this->guard->resolveMaxDecodedBytes($maxDecodedBytes);

        try {
            $workbook = $this->guard->resolveWorkbookEntry($zip, $maxDecoded, $checkXmlEntities);
            if (! $workbook['valid'] || $workbook['path'] === null) {
                return null;
            }

            $sheets = [];
            $ok = $this->guard->withSanitizedXmlReader($zip, $workbook['path'], $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$sheets): bool {
                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::DOC_TYPE) {
                        return false;
                    }

                    if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'sheet') {
                        continue;
                    }

                    $name = $reader->getAttribute('name');
                    if (! is_string($name) || $name === '') {
                        continue;
                    }

                    $state = $reader->getAttribute('state');
                    $sheets[] = [
                        'name' => $name,
                        'state' => is_string($state) && $state !== '' ? $state : 'visible',
                    ];
                }

                return true;
            });

            return $ok ? $sheets : null;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<array{name: string, state: string}>|null
     */
    public function listOdsSheetHeaders(string $path, int $maxDecodedBytes = 0, bool $checkXmlEntities = true): ?array
    {
        $realPath = $this->guard->resolveSafeLocalPath($path);
        if ($realPath === null) {
            return null;
        }

        $zip = new ZipArchive;
        if (@$zip->open($realPath, ZipArchive::CHECKCONS) !== true) {
            return null;
        }

        $maxDecoded = $this->guard->resolveMaxDecodedBytes($maxDecodedBytes);

        try {
            if ($zip->locateName('content.xml') === false) {
                return null;
            }

            $hiddenStyles = [];
            $collectStyles = static function (XMLReader $reader) use (&$hiddenStyles): bool {
                $currentStyle = null;
                $styleNs = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';
                $tableNs = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';

                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::DOC_TYPE) {
                        return false;
                    }

                    if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'style') {
                        $currentStyle = null;

                        continue;
                    }

                    if ($reader->nodeType !== XMLReader::ELEMENT) {
                        continue;
                    }

                    if ($reader->localName === 'style') {
                        $family = $reader->getAttribute('style:family') ?? $reader->getAttributeNs('family', $styleNs);
                        $styleName = $reader->getAttribute('style:name') ?? $reader->getAttributeNs('name', $styleNs);
                        $currentStyle = ($family === 'table' && is_string($styleName) && $styleName !== '' && ! $reader->isEmptyElement)
                            ? $styleName
                            : null;

                        continue;
                    }

                    if ($currentStyle !== null && $reader->localName === 'table-properties') {
                        $display = $reader->getAttribute('table:display') ?? $reader->getAttributeNs('display', $tableNs);
                        if ($display === 'false') {
                            $hiddenStyles[$currentStyle] = true;
                        }
                    }
                }

                return true;
            };

            if ($zip->locateName('styles.xml') !== false
                && ! $this->guard->withSanitizedXmlReader($zip, 'styles.xml', $maxDecoded, $checkXmlEntities, $collectStyles)) {
                return null;
            }

            $tables = [];
            $tableNs = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
            $ok = $this->guard->withSanitizedXmlReader($zip, 'content.xml', $maxDecoded, $checkXmlEntities, static function (XMLReader $reader) use (&$tables, &$hiddenStyles, $tableNs): bool {
                $currentStyle = null;
                $styleNs = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';

                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::DOC_TYPE) {
                        return false;
                    }

                    if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'style') {
                        $currentStyle = null;

                        continue;
                    }

                    if ($reader->nodeType !== XMLReader::ELEMENT) {
                        continue;
                    }

                    if ($reader->localName === 'style') {
                        $family = $reader->getAttribute('style:family') ?? $reader->getAttributeNs('family', $styleNs);
                        $styleName = $reader->getAttribute('style:name') ?? $reader->getAttributeNs('name', $styleNs);
                        $currentStyle = ($family === 'table' && is_string($styleName) && $styleName !== '' && ! $reader->isEmptyElement)
                            ? $styleName
                            : null;

                        continue;
                    }

                    if ($currentStyle !== null && $reader->localName === 'table-properties') {
                        $display = $reader->getAttribute('table:display') ?? $reader->getAttributeNs('display', $tableNs);
                        if ($display === 'false') {
                            $hiddenStyles[$currentStyle] = true;
                        }

                        continue;
                    }

                    if ($reader->localName === 'table') {
                        $name = $reader->getAttribute('table:name') ?? $reader->getAttributeNs('name', $tableNs);
                        if (! is_string($name) || $name === '') {
                            continue;
                        }

                        $styleName = $reader->getAttribute('table:style-name') ?? $reader->getAttributeNs('style-name', $tableNs);
                        $isHidden = is_string($styleName) && isset($hiddenStyles[$styleName]);
                        $tables[] = [
                            'name' => $name,
                            'state' => $isHidden ? 'hidden' : 'visible',
                        ];
                    }
                }

                return true;
            });

            return $ok ? $tables : null;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<array{name: string, state: string}>|null
     */
    public function listXlsbSheetHeaders(string $path, int $maxDecodedBytes = 0, bool $checkXmlEntities = true): ?array
    {
        $realPath = $this->guard->resolveSafeLocalPath($path);
        if ($realPath === null) {
            return null;
        }

        $zip = new ZipArchive;
        if (@$zip->open($realPath, ZipArchive::CHECKCONS) !== true) {
            return null;
        }

        $maxDecoded = $this->guard->resolveMaxDecodedBytes($maxDecodedBytes);

        try {
            $workbook = $this->guard->resolveWorkbookEntry($zip, $maxDecoded, $checkXmlEntities, defaultPath: 'xl/workbook.bin');
            if (! $workbook['valid'] || $workbook['path'] === null) {
                return null;
            }

            $binary = '';
            $readOk = $this->guard->scanEntryStream(
                zip: $zip,
                name: $workbook['path'],
                maxBytes: $maxDecoded,
                checkProhibitedXml: false,
                onChunk: static function (string $chunk) use (&$binary): bool {
                    $binary .= $chunk;

                    return true;
                },
            );

            if (! $readOk) {
                return null;
            }

            return $this->parseXlsbWorkbookSheets($binary);
        } finally {
            $zip->close();
        }
    }

    /**
     * Разбирает записи `BrtBundleSh` (`0x009C`) из бинарного потока BIFF12 `workbook.bin`.
     *
     * @return list<array{name: string, state: string}>|null
     */
    public function parseXlsbWorkbookSheets(string $binary): ?array
    {
        $length = strlen($binary);
        $pos = 0;

        $readRecordId = static function () use ($binary, &$pos, $length): ?int {
            if ($pos >= $length) {
                return null;
            }

            $b0 = ord($binary[$pos++]);
            if (($b0 & 0x80) === 0) {
                return $b0;
            }

            if ($pos >= $length) {
                return null;
            }

            $b1 = ord($binary[$pos++]);

            return ($b0 & 0x7F) | (($b1 & 0x7F) << 7);
        };

        $readRecordSize = static function () use ($binary, &$pos, $length): ?int {
            $size = 0;
            $shift = 0;

            for ($i = 0; $i < 4; $i++) {
                if ($pos >= $length) {
                    return null;
                }

                $b = ord($binary[$pos++]);
                $size |= ($b & 0x7F) << $shift;
                if (($b & 0x80) === 0) {
                    return $size;
                }

                $shift += 7;
            }

            return null;
        };

        $firstId = $readRecordId();
        $firstSize = $readRecordSize();
        if ($firstId !== 0x0083 || $firstSize === null || $pos + $firstSize > $length) {
            return null;
        }
        $pos += $firstSize;

        $sheets = [];
        while ($pos < $length) {
            $id = $readRecordId();
            $size = $readRecordSize();
            if ($id === null || $size === null || $pos + $size > $length) {
                return null;
            }

            $record = substr($binary, $pos, $size);
            $pos += $size;

            if ($id !== 0x009C) {
                continue;
            }

            if ($size < 16) {
                return null;
            }

            $header = unpack('Vstate/Vtab/VrelLen', substr($record, 0, 12));
            if (! is_array($header) || ! is_int($header['state'] ?? null) || ! is_int($header['relLen'] ?? null)) {
                return null;
            }

            $state = match ($header['state']) {
                0 => 'visible',
                1 => 'hidden',
                2 => 'veryHidden',
                default => null,
            };
            if ($state === null) {
                return null;
            }

            $offset = 12;
            $relChars = $header['relLen'];
            if ($relChars !== 0xFFFFFFFF) {
                if ($relChars > intdiv($size - $offset, 2)) {
                    return null;
                }
                $offset += $relChars * 2;
            }

            if ($offset + 4 > $size) {
                return null;
            }

            $nameHeader = unpack('Vlen', substr($record, $offset, 4));
            if (! is_array($nameHeader) || ! is_int($nameHeader['len'] ?? null)) {
                return null;
            }

            $nameChars = $nameHeader['len'];
            $offset += 4;
            if ($nameChars === 0xFFFFFFFF || $nameChars > intdiv($size - $offset, 2)) {
                return null;
            }

            $rawName = substr($record, $offset, $nameChars * 2);
            $name = $nameChars > 0 ? mb_convert_encoding($rawName, 'UTF-8', 'UTF-16LE') : '';
            if ($name === '') {
                continue;
            }

            $sheets[] = [
                'name' => $name,
                'state' => $state,
            ];
        }

        return $sheets;
    }
}
