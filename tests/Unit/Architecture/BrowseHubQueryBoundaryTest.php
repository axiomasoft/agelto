<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\QuerySites;

test('адаптеры BrowseHub и телеметрия используют репозитории для SQL и query builder', function (): void {
    $violations = [];
    foreach (Finder::create()->files()->in(app_path('Services/Procurement/BrowseHub'))->name('*.php') as $file) {
        foreach (QuerySites::in($file->getContents()) as $site) {
            $violations[] = $file->getRelativePathname().':'.$site['line'].' '.$site['method'];
        }
    }
    foreach ([
        'Console/Commands/Procurement/Ai/SelectHardEstimatesBenchmarkCommand.php',
        'Http/Controllers/Procurement/LegacyDesktopV1CompatibilityController.php',
        'Services/Procurement/Estimate/EstimatePipelineTelemetryService.php',
        'Services/Procurement/Extraction/AnalysisReuseService.php',
    ] as $path) {
        foreach (QuerySites::in(file_get_contents(app_path($path))) as $site) {
            $violations[] = $path.':'.$site['line'].' '.$site['method'];
        }
    }

    expect($violations)->toBe([]);
});

test('инвентаризация SQL пропускает строки, комментарии и управление транзакциями', function (): void {
    $sites = QuerySites::in(<<<'EXAMPLE'
<?php
// DB::select("ignored");
DB::transaction(function () {
    $text = "DB::table('ignored')";
    $query = \Illuminate\Support\Facades\DB::table('jobs')->whereRaw('id > ?', [1]);
    LedgerRow::one('SELECT 1');
    DB::update('UPDATE jobs SET status = ?', ['pending']);
});
EXAMPLE);
    expect(array_column($sites, 'category'))->toBe(['builder', 'raw', 'rows', 'sql'])
        ->and(array_column($sites, 'line'))->toBe([5, 5, 6, 7]);
});

test('инвентаризация SQL распознаёт алиасы и групповые импорты фасада DB', function (): void {
    $sites = QuerySites::in(<<<'EXAMPLE'
<?php
use Illuminate\Support\Facades\DB as DatabaseAlias;
use Illuminate\Support\Facades\{DB as GroupedDb};

DatabaseAlias::select('SELECT 1');
GroupedDb::table('jobs')->whereRaw('1 = 1');
EXAMPLE);

    expect(array_column($sites, 'category'))->toBe(['sql', 'builder', 'raw'])
        ->and(array_column($sites, 'method'))->toBe(['select', 'table', 'whereRaw'])
        ->and(array_column($sites, 'line'))->toBe([5, 6, 6]);
});
