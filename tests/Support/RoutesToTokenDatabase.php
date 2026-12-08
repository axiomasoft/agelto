<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Postgres\TokenDatabase;

/**
 * For test cases that commit (Integration): under a parallel token they run on that worker's database at
 * the migrated baseline, and leave it there. Laravel calls the setUp/tearDown hooks named after the trait.
 */
trait RoutesToTokenDatabase
{
    protected function setUpRoutesToTokenDatabase(): void
    {
        TokenDatabase::prepare($this->app);
    }

    protected function tearDownRoutesToTokenDatabase(): void
    {
        TokenDatabase::restore();
    }
}
