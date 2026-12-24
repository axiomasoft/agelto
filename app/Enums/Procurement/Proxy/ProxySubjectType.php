<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Proxy;

enum ProxySubjectType: string
{
    case Crawler = 'crawler';
    case Procurement = 'procurement';
    case Registry = 'registry';
    case Platform = 'platform';
    case Provider = 'provider';
    case System = 'system';
}
