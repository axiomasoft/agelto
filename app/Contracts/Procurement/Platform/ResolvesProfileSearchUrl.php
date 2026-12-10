<?php

declare(strict_types=1);

namespace App\Contracts\Procurement\Platform;

use App\Models\Procurement\Crawler\Crawler;

interface ResolvesProfileSearchUrl
{
    public function searchUrl(Crawler $profile): ?string;
}
