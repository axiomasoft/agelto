<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/** Проверяет пути, namespaces и допустимые подобласти доменов по текущему дереву. */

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
            // подобласть `Network` — typed network authority/transport enums (structure#s01).
            // Platform — neutral adapter assessment/completeness enums (structure#s01).
            // Errors — единый контракт классифицированных отказов конвейера (FailureNode, FailureRecovery).
            // Prepare — отказы инструментов подготовки (DocKitFailure), зеркалит Dto/Exceptions/Services\Procurement\Prepare.
            'subareas' => ['Ai', 'Analyzers', 'Crawler', 'Document', 'Errors', 'Estimate', 'Health', 'Network', 'Parsing', 'Platform', 'Prepare', 'Process', 'Proxy'],
        ],
        // , Completion Notes: `OperationFailed` (базовый, кросс) + `UnknownReportFormat` (кросс).
        // `InvalidEvalDiffPayload` обслуживает корневой estimate CLI-контур, а не отдельную подобласть.
        // подобласть `Crawler` заведена первым файлом (`CrawlerRunAlreadyActive`).
        // Prepare: OperationBudgetExceeded зеркалит существующие Services/Dto\Procurement\Prepare.
        // Process — typed control exits handler (LeaseLost/SliceExhausted/DependencyUnavailable).
        // Extraction — NativeParseException зеркалит существующую Services\Procurement\Extraction.
        'App\Exceptions\Procurement' => [
            'root' => ['OperationFailed', 'UnknownReportFormat', 'InvalidEvalDiffPayload'],
            // Network — typed outbound control exits, без переключения legacy callers.
            // Document — typed head/storage dependency failures.
            // Extraction — typed deterministic Track 1/Track 2a parse fallback exceptions.
            'subareas' => ['Ai', 'Crawler', 'Document', 'Extraction', 'Health', 'Network', 'Parsing', 'Platform', 'Prepare', 'Process', 'Proxy'],
        ],
        // , Completion Notes: три файла ядра закупки остаются в корне.
        'App\Dto\Procurement' => [
            'root' => ['ProcurementSnapshotData', 'StatusResolution'],
            // `Network` — outbound plan/result/owner DTO; `Platform` — нейтральные части Definition
            // (RequestProfile, CanonicalOrigin, SourceTargetDefinitions) без кода конкретной площадки.
            // Acquisition — neutral fetch results; Document — immutable references (structure#s01).
            'subareas' => ['Acquisition', 'Ai', 'Analyzers', 'Bench', 'Crawler', 'Details', 'Document', 'Fixture', 'Gold', 'Health', 'History', 'Network', 'Parsing', 'Platform', 'Prepare', 'Process', 'Proxy'],
        ],
        // , Completion Notes: три ядровых репозитория закупки остаются в корне.
        // (2026.08.06-CRAWL-HARDEN): подобласть `Platform` заведена первым файлом
        // (`Okpd2NodeReadRepository`) — зеркалит уже существующую подобласть `App\Models\Procurement\Platform`.
        // Crawler: RunStoreRepository зеркалит существующую Models\Procurement\Crawler.
        // подобласть `Process` — writers Process ledger (structure#s01).
        // подобласть `Network` — единственный writer network authority rows.
        'App\Repositories\Procurement' => [
            'root' => ['ProcurementDetailStoreRepository', 'ProcurementReadRepository', 'ProcurementStoreRepository'],
            'subareas' => ['Ai', 'Analyzers', 'BrowseHub', 'Crawler', 'Document', 'Estimate', 'Health', 'History', 'Network', 'Parsing', 'Platform', 'Process', 'Proxy'],
        ],
    ];
}

function domainLayoutLayerDirectory(string $namespace): string
{
    return app_path(str_replace('\\', '/', substr($namespace, strlen('App\\'))));
}

test('в корне выровненных слоёв раскладки нет файлов сверх реестра root-legal классов', function (): void {
    $violations = [];

    foreach (alignedDomainLayoutLayers() as $namespace => $layer) {
        $directory = domainLayoutLayerDirectory($namespace);

        foreach (Finder::create()->files()->in($directory)->depth('== 0')->name('*.php') as $file) {
            $class = $file->getBasename('.php');

            if (! in_array($class, $layer['root'], strict: true)) {
                $violations[] = sprintf(
                    '%s\%s.php лежит в корне слоя %s, но не входит в реестр root-legal классов '.
                    '(research/04-domain-layout.md §2.1/§6): либо файл принадлежит подобласти и '.
                    'должен переехать в подкаталог, либо реестр устарел.',
                    $namespace,
                    $class,
                    $namespace
                );
            }
        }
    }

    expect($violations)->toBe([]);
});

test('namespace каждого файла выровненных слоёв совпадает с его путём', function (): void {
    $violations = [];

    foreach (alignedDomainLayoutLayers() as $namespace => $layer) {
        $directory = domainLayoutLayerDirectory($namespace);

        foreach (Finder::create()->files()->in($directory)->name('*.php') as $file) {
            $relativeDirectory = $file->getRelativePath();
            $expectedNamespace = $relativeDirectory === ''
                ? $namespace
                : $namespace.'\\'.str_replace('/', '\\', $relativeDirectory);

            $source = (string) file_get_contents($file->getRealPath());

            if (! preg_match('/^namespace\s+([^;]+);/m', $source, $matches)) {
                $violations[] = sprintf('%s не объявляет namespace.', $file->getRealPath());

                continue;
            }

            if ($matches[1] !== $expectedNamespace) {
                $violations[] = sprintf(
                    '%s объявляет namespace %s, а по пути обязан быть %s.',
                    $file->getRealPath(),
                    $matches[1],
                    $expectedNamespace
                );
            }
        }
    }

    expect($violations)->toBe([]);
});

test('подкаталоги выровненных слоёв принадлежат утверждённому множеству подобластей', function (): void {
    $violations = [];

    foreach (alignedDomainLayoutLayers() as $namespace => $layer) {
        $directory = domainLayoutLayerDirectory($namespace);

        foreach (Finder::create()->directories()->in($directory)->depth('== 0') as $subdirectory) {
            $name = $subdirectory->getFilename();

            if (! in_array($name, $layer['subareas'], strict: true)) {
                $violations[] = sprintf(
                    'Подкаталог %s\%s не входит в утверждённое множество подобластей слоя %s '.
                    '(research/04-domain-layout.md §2.1/§6): либо это новая подобласть, требующая '.
                    'записи в реестре, либо ошибочно заведённый каталог.',
                    $namespace,
                    $name,
                    $namespace
                );
            }
        }
    }

    expect($violations)->toBe([]);
});

test('controllm-core не знает про AgentHub, а мост AgentHub живёт на стороне хоста в ControLlm/AgentHub', function (): void {
    $packageFiles = Finder::create()->files()->in(base_path('vendor/axiomasoft/controllm-core/src'))->name('*.php');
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

    $hostBridgeFiles = Finder::create()->files()->in(app_path('Services/Procurement/ControLlm/AgentHub'))->name('*.php');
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
