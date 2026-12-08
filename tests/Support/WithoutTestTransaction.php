<?php

declare(strict_types=1);

namespace Tests\Support;

/** Opts a test file out of the RefreshDatabase wrapping transaction; the next test still starts clean. */
trait WithoutTestTransaction
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}
