<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum DownloadTransportMode: string
{
    case HttpThenBrowserFallback = 'http_then_browser_fallback';
    case HttpOnly = 'http_only';
    case BrowserOnly = 'browser_only';
}
