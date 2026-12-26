<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

function platformExtensionSourceLiteralViolations(array $paths): array
{
    return array_values(array_filter($paths, static function (string $path): bool {
        if (preg_match('/\\b(?:Eis|eis|fz44|fz223)\\b/', (string) file_get_contents($path)) !== 1) {
            return false;
        }

        return ! platformExtensionSourceLiteralIsAllowed(path: $path);
    }));
}

function platformExtensionSourceLiteralIsAllowed(string $path): bool
{
    $allowedRoots = [dirname(__DIR__, 3).'/database/seeders/Platforms'];

    foreach (Finder::create()->directories()->in(dirname(__DIR__, 3).'/app')->depth('== 0') as $layer) {
        $platforms = $layer->getPathname().'/Platforms';

        if (is_dir($platforms)) {
            $allowedRoots[] = $platforms;
        }
    }
    $allowedPaths = [
        dirname(__DIR__, 3).'/app/Console/Commands/Procurement/HealthCheckCommand.php',
        dirname(__DIR__, 3).'/app/Console/Commands/Procurement/SyncOkpd2Nodes.php',
        dirname(__DIR__, 3).'/app/Console/Commands/Procurement/VerifyDocumentUid.php',
        dirname(__DIR__, 3).'/app/Console/Commands/Procurement/VerifyFreshBoundary.php',
        dirname(__DIR__, 3).'/app/Dto/Procurement/Crawler/Contracts/RequiresScope.php',
        dirname(__DIR__, 3).'/app/Enums/Procurement/ProcurementStatus.php',
        dirname(__DIR__, 3).'/app/Models/Procurement/Platform/Registry.php',
        dirname(__DIR__, 3).'/app/Providers/AppServiceProvider.php',
        dirname(__DIR__, 3).'/app/Repositories/Procurement/ProcurementDetailStoreRepository.php',
        dirname(__DIR__, 3).'/app/Repositories/Health/ReleaseStateRepository.php',
        dirname(__DIR__, 3).'/app/Services/Procurement/ArchiveWindowScanner.php',
        dirname(__DIR__, 3).'/app/Services/Procurement/Detail/CommonInfoProcessor.php',
        dirname(__DIR__, 3).'/app/Services/Procurement/Health/PlatformHealthChecker.php',
        dirname(__DIR__, 3).'/app/Services/Procurement/Modes/DetailAnalysisProcessor.php',
        dirname(__DIR__, 3).'/app/Services/Procurement/Modes/FreshRunProcessor.php',
        dirname(__DIR__, 3).'/database/seeders/BrowseHubProfilesSeeder.php',
        dirname(__DIR__, 3).'/database/seeders/StatusMappingSeeder.php',
        dirname(__DIR__, 3).'/database/seeders/BaseSeeder.php',
        dirname(__DIR__, 3).'/database/seeders/Procurement/CrawlerProfileSeeder.php',
        dirname(__DIR__, 3).'/database/seeders/Procurement/Okpd2NodeSeeder.php',
    ];

    return in_array($path, $allowedPaths, strict: true)
        || array_any($allowedRoots, static fn (string $root): bool => str_starts_with($path, $root.DIRECTORY_SEPARATOR));
}

function platformExtensionPhpSources(): array
{
    $paths = [];

    foreach ([dirname(__DIR__, 3).'/app', dirname(__DIR__, 3).'/database/seeders'] as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
    }

    return $paths;
}

test('source-specific literals разрешены только в exact adapter, descriptor, config и seed boundary', function (): void {
    expect(platformExtensionSourceLiteralViolations(paths: platformExtensionPhpSources()))->toBe([]);
});

test('forbidden-core fixture не проходит exact source-literal allowlist', function (): void {
    $fixture = tempnam(sys_get_temp_dir(), 'platform-extension-forbidden-');

    expect($fixture)->not->toBeFalse();

    try {
        file_put_contents($fixture, '<?php if ($platform === "eis") { return "fz44"; }');

        expect(platformExtensionSourceLiteralViolations(paths: [$fixture]))->toBe([$fixture]);
    } finally {
        @unlink($fixture);
    }
});
