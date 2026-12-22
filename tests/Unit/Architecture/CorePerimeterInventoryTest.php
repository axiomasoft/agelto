<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\Support\Architecture\CorePerimeterInventory;

function createCorePerimeterFixtureTree(string $root): void
{
    foreach (CorePerimeterInventory::namespaces() as $namespace) {
        $dir = $root.'/app/'.str_replace('\\', '/', substr($namespace, strlen('App\\')));
        File::ensureDirectoryExists($dir);
    }

    File::put($root.'/app/Services/Procurement/Extraction/SampleService.php', "<?php\n");
    File::put($root.'/app/Repositories/Llm/SampleRepository.php', "<?php\n");
    File::ensureDirectoryExists($root.'/app/Jobs/Procurement/Analyzers/Estimate');
    File::put($root.'/app/Jobs/Procurement/Analyzers/Estimate/IgnoredJob.php', "<?php\n");
}

test('discover исключает Analyzers, не зависит от абсолютного пути и детерминирован', function (): void {
    $rootA = sys_get_temp_dir().'/core_perim_a_'.bin2hex(random_bytes(4));
    $rootB = sys_get_temp_dir().'/core_perim_b_'.bin2hex(random_bytes(4));

    try {
        createCorePerimeterFixtureTree($rootA);
        createCorePerimeterFixtureTree($rootB);

        $discoveredA = CorePerimeterInventory::discover($rootA);
        $discoveredB = CorePerimeterInventory::discover($rootB);

        expect($discoveredA)->toBe($discoveredB)
            ->and(array_column($discoveredA, 'class'))->toBe([
                'App\Repositories\Llm\SampleRepository',
                'App\Services\Procurement\Extraction\SampleService',
            ])
            ->and(array_column($discoveredA, 'path'))->toBe([
                'app/Repositories/Llm/SampleRepository.php',
                'app/Services/Procurement/Extraction/SampleService.php',
            ]);

        $renderedFirst = CorePerimeterInventory::render($discoveredA);
        $renderedSecond = CorePerimeterInventory::render($discoveredB);
        expect($renderedFirst)->toBe($renderedSecond);
    } finally {
        File::deleteDirectory($rootA);
        File::deleteDirectory($rootB);
    }
});

test('diff показывает добавленный класс, замену при прежнем числе и перемещение пути', function (): void {
    $expected = [
        ['class' => 'App\Repositories\Llm\AlphaRepository', 'path' => 'app/Repositories/Llm/AlphaRepository.php'],
        ['class' => 'App\Services\Procurement\Extraction\MovedService', 'path' => 'app/Services/Procurement/Extraction/Old/MovedService.php'],
    ];
    $actual = [
        ['class' => 'App\Repositories\Llm\BetaRepository', 'path' => 'app/Repositories/Llm/BetaRepository.php'],
        ['class' => 'App\Services\Procurement\Extraction\MovedService', 'path' => 'app/Services/Procurement/Extraction/New/MovedService.php'],
    ];

    $diff = CorePerimeterInventory::diff($expected, $actual);

    expect($diff)->toBe([
        'added' => [
            ['class' => 'App\Repositories\Llm\BetaRepository', 'path' => 'app/Repositories/Llm/BetaRepository.php'],
        ],
        'removed' => [
            ['class' => 'App\Repositories\Llm\AlphaRepository', 'path' => 'app/Repositories/Llm/AlphaRepository.php'],
        ],
        'moved' => [
            [
                'class' => 'App\Services\Procurement\Extraction\MovedService',
                'from' => 'app/Services/Procurement/Extraction/Old/MovedService.php',
                'to' => 'app/Services/Procurement/Extraction/New/MovedService.php',
            ],
        ],
    ]);

    $formatted = CorePerimeterInventory::formatDiff($diff);
    expect($formatted)
        ->toContain('+ App\Repositories\Llm\BetaRepository')
        ->toContain('- App\Repositories\Llm\AlphaRepository')
        ->toContain('~ App\Services\Procurement\Extraction\MovedService');
});

test('добавление класса в Extraction попадает в расхождения, а файл в Analyzers игнорируется', function (): void {
    $root = sys_get_temp_dir().'/core_perim_add_'.bin2hex(random_bytes(4));

    try {
        createCorePerimeterFixtureTree($root);
        $baseline = CorePerimeterInventory::discover($root);

        File::put($root.'/app/Services/Procurement/Extraction/ExtraService.php', "<?php\n");
        File::put($root.'/app/Jobs/Procurement/Analyzers/Estimate/AnotherIgnored.php', "<?php\n");

        $diff = CorePerimeterInventory::diff($baseline, CorePerimeterInventory::discover($root));
        expect($diff['added'])->toBe([
            ['class' => 'App\Services\Procurement\Extraction\ExtraService', 'path' => 'app/Services/Procurement/Extraction/ExtraService.php'],
        ])
            ->and($diff['removed'])->toBe([])
            ->and($diff['moved'])->toBe([]);
    } finally {
        File::deleteDirectory($root);
    }
});

test('пустая, повреждённая или отсутствующая фикстура даёт явную ошибку', function (): void {
    $dir = sys_get_temp_dir().'/core_perim_bad_'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir);

    try {
        expect(static fn () => CorePerimeterInventory::loadFixture($dir.'/missing.json'))
            ->toThrow(RuntimeException::class, 'not found');

        File::put($dir.'/empty.json', "  \n");
        expect(static fn () => CorePerimeterInventory::loadFixture($dir.'/empty.json'))
            ->toThrow(RuntimeException::class, 'empty');

        File::put($dir.'/broken.json', '{not-json');
        expect(static fn () => CorePerimeterInventory::loadFixture($dir.'/broken.json'))
            ->toThrow(RuntimeException::class, 'invalid JSON');

        File::put($dir.'/empty-classes.json', json_encode([
            'format' => CorePerimeterInventory::FORMAT,
            'namespaces' => CorePerimeterInventory::namespaces(),
            'classes' => [],
        ], JSON_THROW_ON_ERROR));
        expect(static fn () => CorePerimeterInventory::loadFixture($dir.'/empty-classes.json'))
            ->toThrow(RuntimeException::class, 'missing or empty');
    } finally {
        File::deleteDirectory($dir);
    }
});
