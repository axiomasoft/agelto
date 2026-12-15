<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Enums\Platforms\Eis\EisXmlParseFailure;

/** Общая безопасная загрузка XML-ответов ЕИС: без сети и без вывода предупреждений libxml. */
final class EisXmlLoader
{
    public static function load(string $xml): \DOMDocument|EisXmlParseFailure
    {
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        $trimmed = ltrim($xml, " \t\r\n");
        if ($trimmed === '' || ! str_starts_with($trimmed, '<') || stripos($trimmed, '<!DOCTYPE html') === 0) {
            return EisXmlParseFailure::NotXml;
        }

        // Входной XML уже декодирован в UTF-8 на уровне транспорта; исходный encoding="windows-1251"
        // в прологе заставил бы libxml повторно интерпретировать UTF-8 байты как CP1251.
        if (str_starts_with($trimmed, '<?xml')) {
            $trimmed = preg_replace(
                '/^(<\?xml\b[^>]*?\bencoding\s*=\s*)(["\'])[^"\']+\2/i',
                '$1$2UTF-8$2',
                $trimmed,
                1,
            ) ?? $trimmed;
        }

        $doc = new \DOMDocument;
        $loaded = @$doc->loadXML($trimmed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        if (! $loaded || ! $doc->documentElement instanceof \DOMElement) {
            return EisXmlParseFailure::Malformed;
        }
        if (strtolower((string) $doc->documentElement->localName) === 'html') {
            return EisXmlParseFailure::NotXml;
        }

        return $doc;
    }
}
