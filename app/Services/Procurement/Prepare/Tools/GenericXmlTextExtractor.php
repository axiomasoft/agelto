<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use RuntimeException;
use XMLReader;

/**
 * XXE-hardened deterministic extractor that converts non-estimate XML documents
 * (EIS notices, OOZ, protocols, contracts) into safe flat `text/plain`.
 */
final readonly class GenericXmlTextExtractor
{
    public const int DEFAULT_MAX_BYTES = 16 * 1024 * 1024;

    public const int DEFAULT_MAX_TEXT_BYTES = 8 * 1024 * 1024;

    /**
     * @return array{
     *     text: string,
     *     root_tag: string,
     *     sections: int,
     *     truncated: bool
     * }
     */
    public function extract(
        string $filePath,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $maxTextBytes = self::DEFAULT_MAX_TEXT_BYTES,
    ): array {
        if (str_contains($filePath, '://') || ($realPath = realpath($filePath)) === false || ! is_file($realPath)) {
            throw new RuntimeException('XML-документ должен быть локальным файлом.');
        }

        $size = @filesize($realPath);
        if (! is_int($size) || $size === 0) {
            throw new RuntimeException('XML-документ пуст или недоступен для чтения.');
        }
        if ($size > $maxBytes) {
            throw new RuntimeException('XML-документ превышает допустимый размер.');
        }

        $raw = @file_get_contents($realPath);
        if ($raw === false || $raw === '') {
            throw new RuntimeException('Не удалось прочитать XML-документ.');
        }

        $utf8 = $this->normalizeToUtf8($raw);
        $this->assertNoXxeConstructs($utf8);

        $reader = new XMLReader;
        $previousInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $lines = [];
        $textBytes = 0;
        $truncated = false;
        $rootTag = '';
        $sections = 0;
        $path = [];
        $hasDirectText = [];
        $textBuffers = [];

        try {
            $opened = $reader->XML(
                $utf8,
                'UTF-8',
                LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS,
            );
            if (! $opened) {
                throw new RuntimeException('Не удалось инициализировать разбор XML.');
            }

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF) {
                    throw new RuntimeException('XML содержит запрещённые конструкции DOCTYPE/ENTITY.');
                }

                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $localName = $reader->localName !== '' ? $reader->localName : $reader->name;
                    $depth = count($path);
                    $isSelfClosing = $reader->isEmptyElement;

                    if ($depth === 0) {
                        $rootTag = $localName;
                    } elseif ($depth === 1) {
                        $sections++;
                    }

                    $attrs = [];
                    if ($reader->hasAttributes && $reader->moveToFirstAttribute()) {
                        do {
                            $attrName = $reader->localName !== '' ? $reader->localName : $reader->name;
                            if ($attrName === 'xmlns' || str_starts_with($reader->name, 'xmlns:')) {
                                continue;
                            }
                            $attrValue = $this->normalizeWhitespace($reader->value);
                            if ($attrValue !== '') {
                                $attrs[] = $attrName.'='.$attrValue;
                            }
                        } while ($reader->moveToNextAttribute());
                        $reader->moveToElement();
                    }
                    sort($attrs);

                    $path[] = $localName;
                    $hasDirectText[$depth] = false;
                    $textBuffers[$depth] = '';

                    if ($attrs !== []) {
                        $header = implode(' / ', $path).' ['.implode(', ', $attrs).']';
                        $this->appendLine($lines, $textBytes, $maxTextBytes, $truncated, $header);
                    }

                    if ($isSelfClosing) {
                        array_pop($path);
                        unset($hasDirectText[$depth], $textBuffers[$depth]);
                    }
                } elseif (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                    $depth = count($path) - 1;
                    if ($depth >= 0) {
                        $textBuffers[$depth] = ($textBuffers[$depth] ?? '').$reader->value;
                        $hasDirectText[$depth] = true;
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    $depth = count($path) - 1;
                    if ($depth >= 0) {
                        $value = $this->normalizeWhitespace($textBuffers[$depth] ?? '');
                        if ($value !== '' && ($hasDirectText[$depth] ?? false)) {
                            $line = implode(' / ', $path).': '.$value;
                            $this->appendLine($lines, $textBytes, $maxTextBytes, $truncated, $line);
                        }
                        array_pop($path);
                        unset($hasDirectText[$depth], $textBuffers[$depth]);
                    }
                }

                if ($truncated) {
                    break;
                }
            }

            if (! $truncated) {
                $errors = libxml_get_errors();
                if ($errors !== []) {
                    $first = $errors[0];

                    throw new RuntimeException('Некорректный или усечённый XML: '.trim($first->message));
                }
            }
        } finally {
            @$reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousInternalErrors);
        }

        if ($rootTag === '') {
            throw new RuntimeException('XML-документ не содержит корневого элемента.');
        }

        return [
            'text' => implode("\n", $lines),
            'root_tag' => $rootTag,
            'sections' => max(1, $sections),
            'truncated' => $truncated,
        ];
    }

    private function normalizeToUtf8(string $raw): string
    {
        if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "<\x00?\x00") || str_starts_with($raw, "<\x00")) {
            $decoded = mb_convert_encoding(str_starts_with($raw, "\xFF\xFE") ? substr($raw, 2) : $raw, 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF") || str_starts_with($raw, "\x00<\x00?") || str_starts_with($raw, "\x00<")) {
            $decoded = mb_convert_encoding(str_starts_with($raw, "\xFE\xFF") ? substr($raw, 2) : $raw, 'UTF-8', 'UTF-16BE');
        } else {
            $decoded = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        }

        if (str_starts_with((string) $decoded, "\xEF\xBB\xBF")) {
            $decoded = substr((string) $decoded, 3);
        }

        $utf8 = (string) $decoded;
        if (preg_match('/^\s*<\?xml\b[^>]*\bencoding\s*=\s*(["\'])(windows-1251|cp1251)\1/i', $utf8) === 1
            || ! mb_check_encoding($utf8, 'UTF-8')) {
            $converted = mb_convert_encoding($utf8, 'UTF-8', 'Windows-1251');
            $utf8 = is_string($converted) ? $converted : $utf8;
        }

        $normalizedDecl = preg_replace(
            '/^(\s*<\?xml\b[^>]*\bencoding\s*=\s*)(["\'])[^"\']+\2/i',
            '$1"UTF-8"',
            $utf8,
            1,
        );

        return is_string($normalizedDecl) ? $normalizedDecl : $utf8;
    }

    private function assertNoXxeConstructs(string $xml): void
    {
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new RuntimeException('XML содержит запрещённые конструкции DOCTYPE/ENTITY.');
        }
    }

    private function normalizeWhitespace(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return is_string($collapsed) ? $collapsed : trim($value);
    }

    /** @param list<string> $lines */
    private function appendLine(array &$lines, int &$textBytes, int $maxTextBytes, bool &$truncated, string $line): void
    {
        $addition = ($lines === [] ? 0 : 1) + strlen($line);
        if ($textBytes + $addition > $maxTextBytes) {
            $remaining = $maxTextBytes - $textBytes - ($lines === [] ? 0 : 1);
            if ($remaining > 0) {
                $slice = mb_strcut($line, 0, $remaining, 'UTF-8');
                if ($slice !== '') {
                    $lines[] = $slice;
                    $textBytes += ($lines === [$slice] ? 0 : 1) + strlen($slice);
                }
            }
            $truncated = true;

            return;
        }

        $lines[] = $line;
        $textBytes += $addition;
    }
}
