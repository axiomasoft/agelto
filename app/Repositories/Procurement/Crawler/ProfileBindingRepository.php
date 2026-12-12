<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Models\Procurement\Crawler\Crawler;

final readonly class ProfileBindingRepository
{
    public function requireProfile(string $identifier): Crawler
    {
        return ctype_digit($identifier) ? Crawler::query()->findOrFail((int) $identifier)
                    : Crawler::query()->where('name', $identifier)->firstOrFail();
    }
}
