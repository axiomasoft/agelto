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

// Only explicitly reviewed in-memory tests use Pest's plain PHPUnit base.
// Keep the application and its fixture registrations for every new Unit file.
$standalone = [
    __DIR__.'/Unit/Health/PlatformCheckVerdictTest.php',
    __DIR__.'/Unit/Llm/Accounting/CostMathAndPricingSnapshotTest.php',
    __DIR__.'/Unit/Llm/AgentHub/AgentHubReceiptPolicyTest.php',
    __DIR__.'/Unit/Procurement/BrowseHub/DesktopTaskErrorTest.php',
    __DIR__.'/Unit/Procurement/Document/Archive/ArchiveEntryValidatorUnitTest.php',
    __DIR__.'/Unit/Procurement/Document/Storage/BlobRetentionPolicyTest.php',
    __DIR__.'/Unit/Procurement/Document/Storage/RepresentationEstimateSignalsTest.php',
    __DIR__.'/Unit/Procurement/Extraction/ReferenceBundleTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/CanonicalUnitTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/PiiRedactorTest.php',
    __DIR__.'/Unit/Procurement/Network/Proxyma/ProviderAdmissionPolicyTest.php',
];
$applicationUnits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/Unit')) as $file) {
    if ($file->isFile() && $file->getExtension() === 'php' && ! in_array($file->getPathname(), $standalone, true)) {
        $applicationUnits[] = $file->getPathname();
    }
}
pest()->extend(TestCase::class)->in(...$applicationUnits);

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
})->in('Feature', 'Integration', ...$applicationUnits);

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
