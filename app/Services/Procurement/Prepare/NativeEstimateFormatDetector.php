<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Services\Procurement\Prepare\Gge\GgeXmlParser;
use RuntimeException;

final class NativeEstimateFormatDetector
{
    public function detect(string $filePath): ?string
    {
        if (str_contains($filePath, '://') || ($realPath = realpath($filePath)) === false || ! is_file($realPath)) {
            throw new RuntimeException('Native estimate must be a local file.');
        }

        $handle = fopen($realPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read native estimate.');
        }
        try {
            $prefix = fread($handle, 4096);
        } finally {
            fclose($handle);
        }
        if ($prefix === false) {
            throw new RuntimeException('Cannot read native estimate.');
        }

        $rawLength = strlen($prefix);

        $arps = '1#АРПС 1.10#';
        if (str_contains($prefix, $arps)
            || str_contains($prefix, mb_convert_encoding($arps, 'Windows-1251', 'UTF-8'))
            || str_contains($prefix, mb_convert_encoding($arps, 'CP866', 'UTF-8'))) {
            return 'arps_1_10';
        }

        if (str_starts_with($prefix, "\xFF\xFE") || str_starts_with($prefix, "<\x00?\x00")) {
            $prefix = mb_convert_encoding(str_starts_with($prefix, "\xFF\xFE") ? substr($prefix, 2) : $prefix, 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($prefix, "\xFE\xFF") || str_starts_with($prefix, "\x00<\x00?")) {
            $prefix = mb_convert_encoding(str_starts_with($prefix, "\xFE\xFF") ? substr($prefix, 2) : $prefix, 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($prefix, "\xEF\xBB\xBF")) {
            $prefix = substr($prefix, 3);
        }

        if (str_starts_with((string) $prefix, "\xEF\xBB\xBF")) {
            $prefix = substr((string) $prefix, 3);
        }

        $candidate = $rawLength === 4096
            ? $this->trimIncompleteTrailingUtf8((string) $prefix)
            : (string) $prefix;

        if (preg_match('/^\s*<\?xml\b[^>]*\bencoding\s*=\s*(["\'])(windows-1251|cp1251)\1/i', (string) $prefix) === 1
            || ! mb_check_encoding($candidate, 'UTF-8')) {
            $prefix = mb_convert_encoding((string) $prefix, 'UTF-8', 'Windows-1251');
        } else {
            $prefix = $candidate;
        }

        $withoutComments = preg_replace('/<!--.*?-->/s', '', (string) $prefix);
        if ($withoutComments === null) {
            return null;
        }
        $withoutComments = GgeXmlParser::normalizeTagHomoglyphs($withoutComments);
        if (preg_match('/^\s*(?:<\?xml\b[^>]*\?>\s*)?(?:(?:<\?[A-Za-z_][A-Za-z0-9_.-]*\b[^>]*\?>|<!--.*?-->)\s*)*<(Construction|ExplanatoryNote|Document)\b[^>]*>/is', $withoutComments, $root) !== 1) {
            return null;
        }

        if ($root[1] === 'ExplanatoryNote') {
            return 'gge_explanatory_note';
        }

        if ($root[1] === 'Construction'
            && preg_match('/\b(?:xsi:)?noNamespaceSchemaLocation\s*=\s*(["\'])([^"\']+)\1/is', $root[0], $schema) === 1) {
            $family = GgeXmlParser::schemaFamily($schema[2]);

            return $family === 'gge_unknown' ? null : $family;
        }

        if ($root[1] === 'Document'
            && (preg_match('/\bProgramVersion\s*=\s*(["\'])GRAND[^"\']*\1/i', $root[0]) === 1
                || preg_match('/\sGenerator\s*=\s*(["\'])GrandSmeta\1/i', $root[0]) === 1
                || preg_match('/<Chapters\b|<Chapter\b/i', $withoutComments) === 1)) {
            return 'grand_smeta_xml';
        }

        return null;
    }

    private function trimIncompleteTrailingUtf8(string $bytes): string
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
}
