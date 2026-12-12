<?php

declare(strict_types=1);

use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Providers\GeminiWireCodec;
use Tests\Support\RefreshTestDatabase;
use Tests\Support\RoutesToTokenDatabase;
use Tests\Support\TestIdentity;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshTestDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

// Integration scenarios commit and start OS processes: under a parallel token they get that worker's database.
pest()->extend(TestCase::class)
    ->use(RoutesToTokenDatabase::class)
    ->in('Integration');

// Keep the original transaction wrapper for the serial pipeline. Shards use their token database.
if (! TestIdentity::fromEnvironment()->isParallel()) {
    pest()->use(RefreshTestDatabase::class)
        ->in('Integration/Procurement/E2e/ProcessPipelineE2eTest.php');
}

pest()->beforeEach(function (): void {
    app(ProviderCodecs::class)->register('fixture-provider', new GeminiWireCodec);
})->in('Feature', 'Unit', 'Integration');

pest()->tia()->locally()->baselined();

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/
