<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Enums\Platforms\Eis\EisXmlParseFailure;

/** Общая безопасная загрузка XML-ответов ЕИС: без сети и без вывода предупреждений libxml. */
final class EisXmlLoader
{
    public static function load(string $xml): \DOMDocument|EisXmlParseFailure
    {
        $trimmed = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '' || ! str_starts_with($trimmed, '<')) {
            return EisXmlParseFailure::NotXml;
        }

        $doc = new \DOMDocument;
        $loaded = @$doc->loadXML($trimmed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        if (! $loaded || ! $doc->documentElement instanceof \DOMElement) {
            return EisXmlParseFailure::Malformed;
        }

        return $doc;
    }
}
