<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PlatformSourceRules;

/**
 * @return array<string, array{root: list<string>, subareas: list<string>}>
 */
function alignedDomainLayoutLayers(): array
{
    return [
        'App\Enums\Procurement' => [
            'root' => [
                'AwardStatus', 'BidStatus', 'ProcurementEventType',
                'ProcurementStatus', 'ProtocolType', 'StatusMappingApplicability',
                'DetailSnapshotStatus',
            ],
            'subareas' => ['Ai', 'Analyzers', 'BrowseHub', 'Crawler', 'Discovery', 'Document', 'Errors', 'Estimate', 'Health', 'Intelligence', 'Network', 'Parsing', 'Platform', 'Prepare', 'Process', 'Proxy'],
        ],
        'App\Exceptions\Procurement' => [
            'root' => ['OperationFailed', 'UnknownReportFormat', 'InvalidEvalDiffPayload'],
            'subareas' => ['Ai', 'Crawler', 'Document', 'Health', 'Network', 'Parsing', 'Platform', 'Prepare', 'Process'],
        ],
        'App\Dto\Procurement' => [
            'root' => ['ProcurementSnapshotData', 'StatusResolution'],
            'subareas' => ['Acquisition', 'Ai', 'Analyzers', 'Bench', 'Crawler', 'Details', 'Document', 'Fixture', 'Gold', 'Health', 'History', 'Intelligence', 'Network', 'Parsing', 'Platform', 'Prepare', 'Process'],
        ],
        'App\Repositories\Procurement' => [
            'root' => ['ProcurementDetailStoreRepository', 'ProcurementReadRepository', 'ProcurementStoreRepository'],
            'subareas' => ['Ai', 'Analyzers', 'BrowseHub', 'Crawler', 'Document', 'Estimate', 'Health', 'History', 'Intelligence', 'Network', 'Parsing', 'Platform', 'Process', 'Proxy'],
        ],
    ];
}

function domainLayoutLayerDirectory(string $namespace): string
{
    return dirname(__DIR__, 3).'/app/'.str_replace('\\', '/', substr($namespace, strlen('App\\')));
}

test('в корне выровненных слоёв раскладки нет файлов сверх реестра root-legal классов', function (): void {
    foreach (alignedDomainLayoutLayers() as $namespace => $layer) {
        $root = [];
        foreach (Finder::create()->files()->in(domainLayoutLayerDirectory($namespace))->depth('== 0')->name('*.php') as $file) {
            $root[] = $file->getBasename('.php');
        }

        expect($root)->toEqualCanonicalizing($layer['root'], $namespace);
    }
});

test('подкаталоги выровненных слоёв принадлежат утверждённому множеству подобластей', function (): void {
    foreach (alignedDomainLayoutLayers() as $namespace => $layer) {
        $subareas = [];
        foreach (Finder::create()->directories()->in(domainLayoutLayerDirectory($namespace))->depth('== 0') as $directory) {
            $subareas[] = $directory->getFilename();
        }

        expect($subareas)->toEqualCanonicalizing($layer['subareas'], $namespace);
    }
});

test('namespace каждого файла выровненных слоёв совпадает с его путём', function (): void {
    $violations = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php') as $file) {
        $expected = rtrim('App\\'.str_replace('/', '\\', $file->getRelativePath()), '\\');
        $actual = PlatformSourceRules::inspect($file->getContents())['namespace'];
        if ($actual !== $expected) {
            $violations[] = "{$file->getRelativePathname()}: {$actual} вместо {$expected}";
        }
    }

    expect($violations)->toBe([]);
});

test('подготовка документов и обработка смет не зависят от команд и панели', function (): void {
    $violations = [];
    $roots = [dirname(__DIR__, 3).'/app/Services/Procurement/Prepare', dirname(__DIR__, 3).'/app/Services/Procurement/Estimate'];

    foreach (Finder::create()->files()->in($roots)->name('*.php') as $file) {
        $source = PlatformSourceRules::inspect($file->getContents());
        foreach ($source['dependencies'] as $dependency) {
            if (str_starts_with($dependency, 'App\Console\\') || str_starts_with($dependency, 'App\Filament\\')) {
                $violations[] = "{$file->getRelativePathname()} → {$dependency}";
            }
        }
    }

    expect($violations)->toBe([]);
});

test('controllm-core не знает про AgentHub, а мост AgentHub живёт на стороне хоста в ControLlm/AgentHub', function (): void {
    $packageFiles = Finder::create()->files()->in(dirname(__DIR__, 3).'/vendor/axiomasoft/controllm-core/src')->name('*.php');
    $packageAgentHubViolations = [];
    $packageHostViolations = [];
    foreach ($packageFiles as $file) {
        $contents = $file->getContents();
        if (stripos($file->getRelativePathname(), 'agenthub') !== false || stripos($contents, 'agenthub') !== false) {
            $packageAgentHubViolations[] = $file->getRelativePathname();
        }
        if (preg_match('/App\\\\[A-Za-z0-9_\\\\]*Procurement(?:\\\\|;|\\b)/', $contents) === 1) {
            $packageHostViolations[] = $file->getRelativePathname();
        }
    }

    $hostBridgeFiles = Finder::create()->files()->in(dirname(__DIR__, 3).'/app/Services/Procurement/ControLlm/AgentHub')->name('*.php');
    $hostClasses = [];
    foreach ($hostBridgeFiles as $file) {
        $hostClasses[] = 'App\\Services\\Procurement\\ControLlm\\AgentHub\\'.str_replace('/', '\\', substr($file->getRelativePathname(), 0, -4));
    }

    expect($packageAgentHubViolations)->toBe([])
        ->and($packageHostViolations)->toBe([])
        ->and($hostClasses)->toContain(
            'App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient',
            'App\Services\Procurement\ControLlm\AgentHub\ExecutionTargetSnapshot',
            'App\Services\Procurement\ControLlm\AgentHub\AgentHubProviderDriver',
            'App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer',
            'App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec',
            'App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy',
            'App\Services\Procurement\ControLlm\AgentHub\AgentHubWebhookController',
        );
});
