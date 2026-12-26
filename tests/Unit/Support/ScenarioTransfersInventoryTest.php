<?php

declare(strict_types=1);

use Tests\Support\ProcessCore\DeclaredPestTests;

/**
 * Regression keeps every original scenario through itself, its transfer replacements or its
 * retirement (docker/tests/process-core/rig.py). A replacement that names a deleted or renamed
 * test silently voids its transfer, so the inventory is checked statically on every run.
 *
 * @return array{format: string, before_cases_sha256: string, transfers: list<array{source: array{file: string, name: string}, replacements: list<array{file: string, name: string}>, reason: string, contract: string}>, retirements: list<array{source: array{file: string, name: string}, reason: string, contract: string}>}
 */
function scenarioTransfers(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/ProcessCore/scenario-transfers.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array<string, true> original case identities "file::name" after the platforms move map */
function originalScenarioCases(): array
{
    $original = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/ProcessCore/original-executed-scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
    $moves = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/ProcessCore/platforms-move-map.json'), true, 512, JSON_THROW_ON_ERROR)['moves'];
    $paths = array_column($moves, 'new', 'old');
    $cases = [];
    foreach ($original['cases'] as $case) {
        $file = explode('::', $case['file'], 2)[0];
        $cases[($paths[$file] ?? $file).'::'.$case['name']] = true;
    }

    return $cases;
}

function declaresScenario(string $file, string $name): bool
{
    return is_file(dirname(__DIR__, 3).'/'.($file)) && in_array(explode(' with data set ', $name, 2)[0], DeclaredPestTests::in(dirname(__DIR__, 3).'/'.($file)), true);
}

test('scenario transfers принадлежат исходному baseline и имеют один источник', function (): void {
    $document = scenarioTransfers();
    $original = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/ProcessCore/original-executed-scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($document['format'])->toBe('process-core-scenario-transfers/v2')
        ->and($document['before_cases_sha256'])->toBe($original['provenance']['cases_sha256']);

    $cases = originalScenarioCases();
    $sources = array_map(
        static fn (array $entry): string => $entry['source']['file'].'::'.$entry['source']['name'],
        [...$document['transfers'], ...$document['retirements']],
    );
    expect(array_diff($sources, array_keys($cases)))->toBe([])
        ->and(array_diff_assoc($sources, array_unique($sources)))->toBe([]);
    foreach ([...$document['transfers'], ...$document['retirements']] as $entry) {
        expect(trim($entry['reason']))->not->toBe('')
            ->and(trim($entry['contract']))->not->toBe('');
    }
});

test('каждая замена scenario transfer объявлена в существующем тестовом файле', function (): void {
    $dangling = [];
    foreach (scenarioTransfers()['transfers'] as $transfer) {
        expect($transfer['replacements'])->not->toBe([]);
        foreach ($transfer['replacements'] as $replacement) {
            if (! str_starts_with($replacement['file'], 'tests/') || str_contains($replacement['file'], '..')
                || ! declaresScenario($replacement['file'], $replacement['name'])) {
                $dangling[] = $replacement['file'].'::'.$replacement['name'];
            }
        }
    }

    expect(array_values(array_unique($dangling)))->toBe([]);
});

test('retired scenario больше не объявлен ни в одном тестовом файле', function (): void {
    $alive = [];
    foreach (scenarioTransfers()['retirements'] as $retirement) {
        if (declaresScenario($retirement['source']['file'], $retirement['source']['name'])) {
            $alive[] = $retirement['source']['file'].'::'.$retirement['source']['name'];
        }
    }

    expect($alive)->toBe([]);
});

test('чтение объявленных Pest тестов видит test() и it() и игнорирует методы', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'pest-names');
    file_put_contents($path, <<<'PHP'
        <?php
        test('первый \'кавычки\'', fn () => null)->with(['a']);
        it("второй", fn () => null);
        $suite->test('не тест');
        function test(): void {}
        PHP);
    try {
        expect(DeclaredPestTests::in($path))->toBe(["первый 'кавычки'", 'второй']);
    } finally {
        unlink($path);
    }
});
