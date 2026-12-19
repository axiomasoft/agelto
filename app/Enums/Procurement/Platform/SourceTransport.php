<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Platform;

enum SourceTransport: string
{
    case Http = 'http';
    case DesktopBrowser = 'desktop_browser';
}
