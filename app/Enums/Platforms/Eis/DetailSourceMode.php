<?php

declare(strict_types=1);

namespace App\Enums\Platforms\Eis;

enum DetailSourceMode: string
{
    case Html = 'html';
    case XmlWithHtmlFallback = 'xml_with_html_fallback';
    case Xml = 'xml';
}
