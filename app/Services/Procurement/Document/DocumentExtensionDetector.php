<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Support\Files\PipelineTemporaryFile;
use ZipArchive;

/**
 * Определение расширения документа: сначала по имени/URL при регистрации,
 * затем уточнение по сигнатуре байтов, структуре контейнера и MIME после скачивания.
 */
final class DocumentExtensionDetector
{
    private const int MAX_STREAM_INSPECTION_BYTES = 16 * 1024 * 1024;

    private const array IGNORED_URL_EXTENSIONS = [
        'html', 'htm', 'php', 'asp', 'aspx', 'jsp', 'do', 'action', 'cgi',
    ];

    private const array ZIP_CONTAINER_EXTENSIONS = [
        'docx', 'xlsx', 'xlsb', 'pptx', 'odt', 'ods', 'gsfx', 'zip',
    ];

    private const array OLE2_EXTENSIONS = [
        'doc', 'xls', 'ppt',
    ];

    private const array TEXT_EXTENSIONS = [
        'csv', 'txt', 'xml', 'gge', 'arps', 'sig', 'p7s', 'json',
    ];

    public static function fromName(?string $name, ?string $url = null): ?string
    {
        if (is_string($name)) {
            $trimmed = trim($name);
            if ($trimmed !== '') {
                $ext = self::normalize(pathinfo($trimmed, PATHINFO_EXTENSION));
                if ($ext !== null) {
                    return $ext;
                }
            }
        }

        if (is_string($url) && $url !== '') {
            $path = parse_url($url, PHP_URL_PATH);
            if (is_string($path) && $path !== '') {
                $ext = self::normalize(pathinfo($path, PATHINFO_EXTENSION));
                if ($ext !== null && ! in_array($ext, self::IGNORED_URL_EXTENSIONS, true)) {
                    return $ext;
                }
            }
        }

        return null;
    }

    /** @param resource|null $stream */
    public static function fromContent(
        string $mime,
        ?string $contentHead = null,
        ?string $filename = null,
        ?string $localPath = null,
        mixed $stream = null,
    ): ?string {
        $normalizedMime = strtolower(trim(explode(';', $mime)[0]));
        $nameExtension = self::fromName($filename);
        $tempPath = null;

        try {
            if ($localPath === null && is_resource($stream)) {
                $meta = stream_get_meta_data($stream);
                $uri = $meta['uri'] ?? null;
                if (is_string($uri) && $uri !== '' && is_file($uri)) {
                    $localPath = $uri;
                }
            }

            if ((! is_string($contentHead) || $contentHead === '') && is_resource($stream)) {
                $meta = stream_get_meta_data($stream);
                if ($meta['seekable'] === true && @rewind($stream)) {
                    $read = @fread($stream, 8192);
                    if (is_string($read) && $read !== '') {
                        $contentHead = $read;
                    }
                }
            }

            if ($localPath === null && is_resource($stream) && is_string($contentHead) && $contentHead !== ''
                && (self::hasZipSignature($contentHead) || str_starts_with($contentHead, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"))) {
                $meta = stream_get_meta_data($stream);
                if ($meta['seekable'] === true && @rewind($stream)) {
                    $candidate = PipelineTemporaryFile::create(prefix: 'ext-det-', extension: 'bin');
                    $dest = @fopen($candidate, 'wb');
                    if (is_resource($dest)) {
                        $copied = @stream_copy_to_stream($stream, $dest, self::MAX_STREAM_INSPECTION_BYTES + 1);
                        fclose($dest);
                        if (is_int($copied) && $copied <= self::MAX_STREAM_INSPECTION_BYTES) {
                            $tempPath = $candidate;
                            $localPath = $candidate;
                        } else {
                            @unlink($candidate);
                        }
                    } else {
                        @unlink($candidate);
                    }
                }
            }

            if (is_string($contentHead) && $contentHead !== '') {
                $bySignature = self::detectBySignature($contentHead, $normalizedMime, $nameExtension, $localPath);
                if ($bySignature !== null) {
                    return $bySignature;
                }
            } elseif ($localPath !== null && is_file($localPath)) {
                $head = @file_get_contents($localPath, length: 8192);
                if (is_string($head) && $head !== '') {
                    $bySignature = self::detectBySignature($head, $normalizedMime, $nameExtension, $localPath);
                    if ($bySignature !== null) {
                        return $bySignature;
                    }
                }
            }
        } finally {
            if ($tempPath !== null) {
                @unlink($tempPath);
            }
        }

        return match ($normalizedMime) {
            'application/pdf' => 'pdf',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-excel.sheet.binary.macroenabled.12' => 'xlsb',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
            'application/vnd.oasis.opendocument.text' => 'odt',
            'application/vnd.ms-excel' => 'xls',
            'application/msword' => 'doc',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/rtf', 'text/rtf' => 'rtf',
            'application/x-7z-compressed' => '7z',
            'application/vnd.rar', 'application/x-rar-compressed', 'application/x-rar' => 'rar',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/tiff' => 'tiff',
            'image/bmp', 'image/x-ms-bmp' => 'bmp',
            'image/webp' => 'webp',
            'application/zip', 'application/x-zip-compressed' => in_array($nameExtension, self::ZIP_CONTAINER_EXTENSIONS, true)
                ? $nameExtension
                : 'zip',
            'application/xml', 'text/xml' => $nameExtension === 'gge' ? 'gge' : 'xml',
            'text/csv', 'application/csv' => 'csv',
            'application/json' => 'json',
            'application/pkcs7-signature', 'application/x-pkcs7-signature' => $nameExtension === 'p7s' ? 'p7s' : 'sig',
            'text/plain' => in_array($nameExtension, self::TEXT_EXTENSIONS, true)
                ? $nameExtension
                : 'txt',
            default => $nameExtension,
        };
    }

    public static function looksLikeArps(string $contentHead): bool
    {
        $clean = str_starts_with($contentHead, "\xEF\xBB\xBF") ? substr($contentHead, 3) : $contentHead;
        $signatures = [
            '1#АРПС 1.10#',
            mb_convert_encoding('1#АРПС 1.10#', 'Windows-1251', 'UTF-8'),
            mb_convert_encoding('1#АРПС 1.10#', 'CP866', 'UTF-8'),
        ];

        $lines = preg_split('/\r\n|\r|\n/', $clean);
        if ($lines === false) {
            return false;
        }

        $checked = 0;
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '') {
                continue;
            }
            foreach ($signatures as $sig) {
                if (str_starts_with($trimmed, $sig)) {
                    return true;
                }
            }
            if (str_starts_with($trimmed, '0#') && $checked < 20) {
                $checked++;

                continue;
            }

            return false;
        }

        return false;
    }

    public static function looksLikeXml(string $contentHead): bool
    {
        $sample = self::decodeXmlHead($contentHead);
        if ($sample === '') {
            return false;
        }

        return preg_match('/^\s*(?:<\?xml\b[^>]*\?>\s*)?(?:(?:<!--.*?-->|<\?[A-Za-z_][A-Za-z0-9_.-]*\b[^>]*\?>)\s*)*<[A-Za-zА-Яа-яЁё_]/us', $sample) === 1;
    }

    private static function decodeXmlHead(string $contentHead): string
    {
        if ($contentHead === '') {
            return '';
        }
        $sample = $contentHead;
        if (str_starts_with($sample, "\xFF\xFE") || str_starts_with($sample, "<\x00?\x00") || str_starts_with($sample, "<\x00")) {
            $sample = mb_convert_encoding(str_starts_with($sample, "\xFF\xFE") ? substr($sample, 2) : $sample, 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($sample, "\xFE\xFF") || str_starts_with($sample, "\x00<\x00?") || str_starts_with($sample, "\x00<")) {
            $sample = mb_convert_encoding(str_starts_with($sample, "\xFE\xFF") ? substr($sample, 2) : $sample, 'UTF-8', 'UTF-16BE');
        }

        if (str_starts_with((string) $sample, "\xEF\xBB\xBF")) {
            $sample = substr((string) $sample, 3);
        }

        $utf8Candidate = strlen($contentHead) >= 8192
            ? self::trimIncompleteTrailingUtf8((string) $sample)
            : (string) $sample;

        if (preg_match('/^\s*<\?xml\b[^>]*\bencoding\s*=\s*(["\'])(windows-1251|cp1251)\1/i', (string) $sample) === 1
            || ! mb_check_encoding($utf8Candidate, 'UTF-8')) {
            $sample = mb_convert_encoding((string) $sample, 'UTF-8', 'Windows-1251');
        } else {
            $sample = $utf8Candidate;
        }

        return (string) $sample;
    }

    private static function trimIncompleteTrailingUtf8(string $bytes): string
    {
        $len = strlen($bytes);
        if ($len === 0) {
            return '';
        }

        $i = $len - 1;
        $contBytes = 0;
        while ($i >= 0 && $contBytes < 3 && (ord($bytes[$i]) & 0xC0) === 0x80) {
            $i--;
            $contBytes++;
        }

        if ($i >= 0 && (ord($bytes[$i]) & 0x80) !== 0) {
            $lead = ord($bytes[$i]);
            $expectedLen = match (true) {
                ($lead & 0xE0) === 0xC0 => 2,
                ($lead & 0xF0) === 0xE0 => 3,
                ($lead & 0xF8) === 0xF0 => 4,
                default => 1,
            };
            if ($expectedLen > 1 && ($len - $i) < $expectedLen) {
                return substr($bytes, 0, $i);
            }
        }

        return $bytes;
    }

    private static function detectBySignature(
        string $contentHead,
        string $normalizedMime,
        ?string $nameExtension,
        ?string $localPath = null,
    ): ?string {
        return match (true) {
            str_starts_with($contentHead, '%PDF-') => 'pdf',
            str_starts_with($contentHead, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($contentHead, "\xff\xd8\xff") => 'jpg',
            str_starts_with($contentHead, 'BM') => 'bmp',
            str_starts_with($contentHead, "II*\0"), str_starts_with($contentHead, "MM\0*") => 'tiff',
            substr($contentHead, 0, 4) === 'RIFF' && substr($contentHead, 8, 4) === 'WEBP' => 'webp',
            str_starts_with(ltrim($contentHead), '{\\rtf') => 'rtf',
            str_starts_with($contentHead, "7z\xbc\xaf'\x1c") => '7z',
            str_starts_with($contentHead, "Rar!\x1a\x07\0"), str_starts_with($contentHead, "Rar!\x1a\x07\x01\0") => 'rar',
            str_starts_with($contentHead, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1") => self::resolveOle2Extension($contentHead, $normalizedMime, $nameExtension, $localPath),
            self::hasZipSignature($contentHead) => self::resolveZipExtension($contentHead, $normalizedMime, $nameExtension, $localPath),
            default => self::detectStructuredTextOrCms($contentHead, $nameExtension),
        };
    }

    private static function resolveXmlExtension(string $contentHead, ?string $nameExtension): string
    {
        if ($nameExtension === 'gge' || $nameExtension === 'xml') {
            return $nameExtension;
        }

        $sample = self::decodeXmlHead($contentHead);
        $stripped = self::stripXmlProlog($sample);
        if (preg_match('/^<(?:LocalEstimate|QuantityTakeoff|ObjectEstimate|SummaryEstimate|ExplanatoryNote|Construction)\b/i', $stripped) === 1
            || preg_match('/<Construction\b[^>]*noNamespaceSchemaLocation\s*=/is', $sample) === 1
            || preg_match('/<(?:ExplanatoryNote|Construction)\b/is', $sample) === 1) {
            return 'gge';
        }

        return 'xml';
    }

    private static function resolveOle2Extension(string $contentHead, string $normalizedMime, ?string $nameExtension, ?string $localPath = null): string
    {
        $byStream = OleDirectory::extension($contentHead, $localPath, $nameExtension);
        if ($byStream !== null) {
            return $byStream;
        }
        $byMime = match ($normalizedMime) {
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/msword' => 'doc',
            default => null,
        };

        if ($byMime !== null) {
            return $byMime;
        }

        return in_array($nameExtension, self::OLE2_EXTENSIONS, true) ? $nameExtension : 'doc';
    }

    private static function resolveZipExtension(string $contentHead, string $normalizedMime, ?string $nameExtension, ?string $localPath = null): string
    {
        if ($localPath !== null && is_file($localPath)) {
            $byZip = self::inspectLocalZipContainer($localPath, $nameExtension);
            if ($byZip !== null) {
                return $byZip;
            }
        }

        $byHeader = self::inspectZipHeaderEntries($contentHead, $nameExtension);
        if ($byHeader !== null) {
            return $byHeader;
        }

        $byMime = match ($normalizedMime) {
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-excel.sheet.binary.macroenabled.12' => 'xlsb',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
            'application/vnd.oasis.opendocument.text' => 'odt',
            default => null,
        };

        if ($byMime !== null) {
            return $byMime;
        }

        $byHead = self::detectZipContainerFromHead($contentHead, $nameExtension);
        if ($byHead !== null) {
            return $byHead;
        }

        return in_array($nameExtension, self::ZIP_CONTAINER_EXTENSIONS, true) ? $nameExtension : 'zip';
    }

    private static function inspectLocalZipContainer(string $localPath, ?string $nameExtension): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }

        $zip = new ZipArchive;
        if ($zip->open($localPath, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $hasDataXml = false;
            $hasPropertiesTxt = false;
            $limit = min($zip->numFiles, 50000);
            for ($i = 0; $i < $limit; $i++) {
                $name = $zip->getNameIndex($i);
                if (! is_string($name)) {
                    continue;
                }
                $normalized = ltrim(strtolower(str_replace('\\', '/', $name)), '/');
                if ($normalized === 'xl/workbook.xml' || (str_starts_with($normalized, 'xl/worksheets/') && str_ends_with($normalized, '.xml'))) {
                    return 'xlsx';
                }
                if ($normalized === 'xl/workbook.bin' || (str_starts_with($normalized, 'xl/worksheets/') && str_ends_with($normalized, '.bin'))) {
                    return 'xlsb';
                }
                if ($normalized === 'word/document.xml') {
                    return 'docx';
                }
                if ($normalized === 'ppt/presentation.xml') {
                    return 'pptx';
                }
                if ($normalized === 'mimetype') {
                    $odfMime = trim((string) $zip->getFromIndex($i, 128));
                    if ($odfMime === 'application/vnd.oasis.opendocument.spreadsheet') {
                        return 'ods';
                    }
                    if ($odfMime === 'application/vnd.oasis.opendocument.text') {
                        return 'odt';
                    }
                }
                if ($normalized === 'data.xml') {
                    $hasDataXml = true;
                } elseif ($normalized === 'properties.txt') {
                    $hasPropertiesTxt = true;
                }
            }

            if ($hasDataXml && ($hasPropertiesTxt || $nameExtension === 'gsfx')) {
                return 'gsfx';
            }

            return 'zip';
        } finally {
            $zip->close();
        }
    }

    private static function inspectZipHeaderEntries(string $contentHead, ?string $nameExtension): ?string
    {
        $entries = self::extractZipHeaderEntryNames($contentHead);
        $mimetypePayload = null;
        if (str_contains($contentHead, 'mimetypeapplication/vnd.oasis.opendocument.spreadsheet')) {
            $mimetypePayload = 'application/vnd.oasis.opendocument.spreadsheet';
        } elseif (str_contains($contentHead, 'mimetypeapplication/vnd.oasis.opendocument.text')) {
            $mimetypePayload = 'application/vnd.oasis.opendocument.text';
        }

        if ($mimetypePayload === 'application/vnd.oasis.opendocument.spreadsheet') {
            return 'ods';
        }
        if ($mimetypePayload === 'application/vnd.oasis.opendocument.text') {
            return 'odt';
        }

        $entrySet = array_fill_keys($entries, true);

        return match (true) {
            isset($entrySet['xl/workbook.xml']) => 'xlsx',
            isset($entrySet['xl/workbook.bin']) => 'xlsb',
            isset($entrySet['word/document.xml']) => 'docx',
            isset($entrySet['ppt/presentation.xml']) => 'pptx',
            isset($entrySet['data.xml']) && (isset($entrySet['properties.txt']) || $nameExtension === 'gsfx') => 'gsfx',
            default => null,
        };
    }

    private static function detectZipContainerFromHead(string $contentHead, ?string $nameExtension): ?string
    {
        if (str_contains($contentHead, 'application/vnd.oasis.opendocument.spreadsheet')) {
            return 'ods';
        }
        if (str_contains($contentHead, 'application/vnd.oasis.opendocument.text')) {
            return 'odt';
        }
        if (str_contains($contentHead, 'xl/workbook.bin')) {
            return 'xlsb';
        }
        if (str_contains($contentHead, 'xl/workbook.xml')
            || str_contains($contentHead, 'xl/worksheets/')
            || str_contains($contentHead, 'xl/_rels/')
            || str_contains($contentHead, 'xl/styles.xml')
            || str_contains($contentHead, 'xl/sharedStrings.xml')) {
            return 'xlsx';
        }
        if (str_contains($contentHead, 'word/document.xml')
            || str_contains($contentHead, 'word/_rels/')
            || str_contains($contentHead, 'word/styles.xml')) {
            return 'docx';
        }
        if (str_contains($contentHead, 'ppt/presentation.xml') || str_contains($contentHead, 'ppt/slides/')) {
            return 'pptx';
        }
        if (stripos($contentHead, 'Data.xml') !== false
            && (stripos($contentHead, 'Properties.txt') !== false || $nameExtension === 'gsfx')) {
            return 'gsfx';
        }

        return null;
    }

    /** @return list<string> */
    private static function extractZipHeaderEntryNames(string $bytes): array
    {
        $names = [];
        $len = strlen($bytes);

        // Local file headers: PK\x03\x04 (filename length @ +26, extra length @ +28, name @ +30)
        $offset = 0;
        while (($pos = strpos($bytes, "PK\x03\x04", $offset)) !== false) {
            if ($pos + 30 > $len) {
                break;
            }
            $unpacked = unpack('vnameLen', substr($bytes, $pos + 26, 2));
            $nameLen = is_array($unpacked) && is_int($unpacked['nameLen'] ?? null) ? $unpacked['nameLen'] : 0;
            if ($nameLen > 0 && $nameLen <= 512 && $pos + 30 + $nameLen <= $len) {
                $names[] = ltrim(strtolower(str_replace('\\', '/', substr($bytes, $pos + 30, $nameLen))), '/');
            }
            $offset = $pos + 4;
        }

        // Central directory headers: PK\x01\x02 (filename length @ +28, name @ +46)
        $offset = 0;
        while (($pos = strpos($bytes, "PK\x01\x02", $offset)) !== false) {
            if ($pos + 46 > $len) {
                break;
            }
            $unpacked = unpack('vnameLen', substr($bytes, $pos + 28, 2));
            $nameLen = is_array($unpacked) && is_int($unpacked['nameLen'] ?? null) ? $unpacked['nameLen'] : 0;
            if ($nameLen > 0 && $nameLen <= 512 && $pos + 46 + $nameLen <= $len) {
                $names[] = ltrim(strtolower(str_replace('\\', '/', substr($bytes, $pos + 46, $nameLen))), '/');
            }
            $offset = $pos + 4;
        }

        return array_values(array_unique($names));
    }

    private static function detectStructuredTextOrCms(string $contentHead, ?string $nameExtension): ?string
    {
        if (str_contains($contentHead, '-----BEGIN CMS-----') || str_contains($contentHead, '-----BEGIN PKCS7-----')) {
            return $nameExtension === 'p7s' ? 'p7s' : 'sig';
        }

        // ASN.1 DER SEQUENCE + PKCS#7 signedData OID 1.2.840.113549.1.7.2
        if (strlen($contentHead) >= 16
            && $contentHead[0] === "\x30"
            && in_array($contentHead[1], ["\x80", "\x81", "\x82", "\x83", "\x84"], true)
            && str_contains($contentHead, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x07\x02")) {
            return $nameExtension === 'p7s' ? 'p7s' : 'sig';
        }

        if (self::looksLikeArps($contentHead)) {
            return 'arps';
        }

        if (self::looksLikeXml($contentHead)) {
            $stripped = self::stripXmlProlog(self::decodeXmlHead($contentHead));
            if (preg_match('/^<(?:!doctype|html|head|body|form)\b/i', $stripped) !== 1) {
                return self::resolveXmlExtension($contentHead, $nameExtension);
            }
        }

        return null;
    }

    private static function stripXmlProlog(string $decoded): string
    {
        $trimmed = ltrim($decoded);
        // Strip XML declarations, processing instructions, comments and DOCTYPE.
        $stripped = preg_replace('/^(?:<\?.*?\?>|<!--.*?-->|<!DOCTYPE[^>]*>|\s)+/is', '', $trimmed);

        return is_string($stripped) ? ltrim($stripped) : $trimmed;
    }

    private static function hasZipSignature(string $bytes): bool
    {
        return str_starts_with($bytes, "PK\x03\x04")
            || str_starts_with($bytes, "PK\x05\x06")
            || str_starts_with($bytes, "PK\x07\x08");
    }

    private static function normalize(string $raw): ?string
    {
        $ext = strtolower(trim($raw, " .\t\n\r\0\x0B"));

        return preg_match('/^(?=.*[a-z])[a-z0-9]{1,16}$/', $ext) === 1 ? $ext : null;
    }
}
