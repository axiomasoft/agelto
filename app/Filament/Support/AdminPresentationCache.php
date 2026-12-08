<?php

declare(strict_types=1);

namespace App\Filament\Support;

use WeakMap;

/**
 * Request-scoped in-memory label cache for {@see AdminPresentation}.
 */
final class AdminPresentationCache
{
    /** @var array<int, string> */
    public array $users = [];

    /** @var array<int|string, string> */
    public array $platforms = [];

    /** @var WeakMap<object, true> */
    public WeakMap $preloadedScopeRecordSets;

    public function __construct()
    {
        $this->preloadedScopeRecordSets = new WeakMap;
    }
}
