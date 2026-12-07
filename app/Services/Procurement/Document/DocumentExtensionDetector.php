<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

/**
 * Определение расширения документа: сначала по имени/URL при регистрации,
 * затем уточнение по сигнатуре байтов и MIME после скачивания.
 */
final class DocumentExtensionDetector
{
    private const array IGNORED_URL_EXTENSIONS = [
        'html', 'htm', 'php', 'asp', 'aspx', 'jsp', 'do', 'action', 'cgi',
    ];

    private const array ZIP_CONTAINER_EXTENSIONS = [
        'docx', 'xlsx', 'pptx', 'odt', 'ods', 'gsfx', 'zip',
    ];

    private const array OLE2_EXTENSIONS = [
        'doc', 'xls', 'ppt',
    ];

    private const array TEXT_EXTENSIONS = [
        'csv', 'txt', 'xml', 'sig', 'json',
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

    public static function fromContent(string $mime, ?string $contentHead = null, ?string $filename = null): ?string
    {
        $normalizedMime = strtolower(trim(explode(';', $mime)[0]));
        $nameExtension = self::fromName($filename);

        if (is_string($contentHead) && $contentHead !== '') {
            $bySignature = self::detectBySignature($contentHead, $normalizedMime, $nameExtension);
            if ($bySignature !== null) {
                return $bySignature;
            }
        }

        return match ($normalizedMime) {
            'application/pdf' => 'pdf',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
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
            'application/xml', 'text/xml' => 'xml',
            'text/csv', 'application/csv' => 'csv',
            'application/json' => 'json',
            'text/plain' => in_array($nameExtension, self::TEXT_EXTENSIONS, true)
                ? $nameExtension
                : 'txt',
            default => $nameExtension,
        };
    }

    private static function detectBySignature(string $contentHead, string $normalizedMime, ?string $nameExtension): ?string
    {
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
            str_starts_with($contentHead, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1") => self::resolveOle2Extension($normalizedMime, $nameExtension),
            str_starts_with($contentHead, 'PK') => self::resolveZipExtension($normalizedMime, $nameExtension),
            default => null,
        };
    }

    private static function resolveOle2Extension(string $normalizedMime, ?string $nameExtension): string
    {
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

    private static function resolveZipExtension(string $normalizedMime, ?string $nameExtension): string
    {
        $byMime = match ($normalizedMime) {
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
            'application/vnd.oasis.opendocument.text' => 'odt',
            default => null,
        };

        if ($byMime !== null) {
            return $byMime;
        }

        return in_array($nameExtension, self::ZIP_CONTAINER_EXTENSIONS, true) ? $nameExtension : 'zip';
    }

    private static function normalize(string $raw): ?string
    {
        $ext = strtolower(trim($raw, " .\t\n\r\0\x0B"));

        return preg_match('/^(?=.*[a-z])[a-z0-9]{1,16}$/', $ext) === 1 ? $ext : null;
    }
}
