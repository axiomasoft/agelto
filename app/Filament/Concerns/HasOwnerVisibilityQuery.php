<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Lightweight visibility query for ReadOnly relation owner checks without table-only
 * lateral joins, aggregates, or eager-loaded relations.
 */
interface HasOwnerVisibilityQuery
{
    /** @return Builder<covariant Model> */
    public static function ownerVisibilityQuery(): Builder;
}
