<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisPolicy;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Exceptions\Procurement\Crawler\SourceResponseLimitExceeded;
use App\Services\Platforms\Eis\Csv\EisCsvParser;
use App\Services\Platforms\Eis\EisListingSource;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Config\Repository;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\Platforms\Contract\AdapterContractKit;
use Tests\Support\Platforms\Contract\ContractCase;
use Tests\Support\Platforms\Contract\ContractManifest;
use Tests\Support\Platforms\Contract\ContractRegistry;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Contract\FixtureCorpus;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\Platforms\Contract\SemanticObservation;
use Tests\Support\Platforms\Eis\EisContractManifest;
use Tests\Support\Platforms\JsonProcurement\JsonProcurementDefinition;
use Tests\Support\ProcessCore\ContractFixtures;

pest()->group('adapter-contract-results');

/** Static inventory proof; the rig separately requires every exact replacement to execute and pass. */
function assertPreservedParserScenario(string $file, string $scenario, array $before, array $transfers, array $moves): void
{
    $paths = array_column($moves, 'new', 'old');
    $path = static fn (string $name): string => $paths[explode('::', $name, 2)[0]] ?? explode('::', $name, 2)[0];
    $source = file_get_contents(base_path($file));
    if (str_contains($source, $scenario)) {
        return;
    }
    $cases = array_values(array_filter($before, static fn (array $case): bool => $path($case['file']) === $file
        && ($case['name'] === $scenario || str_starts_with($case['name'], $scenario.' with data set '))));
    Assert::assertNotEmpty($cases, 'Missing original parser scenario: '.$file.'::'.$scenario);
    foreach ($cases as $case) {
        $mapped = array_values(array_filter($transfers, static fn (array $transfer): bool => $path($transfer['source']['file']) === $file && $transfer['source']['name'] === $case['name']));
        Assert::assertCount(1, $mapped, 'Missing exact parser transfer: '.$case['name']);
        Assert::assertNotEmpty($mapped[0]['reason']);
        Assert::assertNotEmpty($mapped[0]['contract']);
        Assert::assertNotEmpty($mapped[0]['replacements']);
        foreach ($mapped[0]['replacements'] as $target) {
            Assert::assertTrue(str_starts_with($target['file'], 'tests/') && ! str_contains($target['file'], '..'));
            Assert::assertFileExists(base_path($target['file']));
            $name = explode(' with data set ', $target['name'], 2)[0];
            Assert::assertStringContainsString($name, file_get_contents(base_path($target['file'])));
        }
    }
}

test('registered capability manifests исполняют golden semantics обеих площадок', function (): void {
    $manifests = ContractRegistry::manifests();
    $config = new Repository(config()->all());
    $config->set('platforms.definitions.json', JsonProcurementDefinition::class);
    $definitions = (new PlatformRegistry($config))->all();
    (new AdapterContractKit)->verifyRegistry($definitions, $manifests);
    foreach ($manifests as $code => $manifest) {
        expect($manifest->definition->code->value)->toBe($code);
        $executed = array_map(fn (ContractCase $case): string => $case->key(), $manifest->cases);
        expect($executed)->toContain('listing.empty', 'listing.truncated', 'listing.overflow', 'listing.loop', 'detail.required_sections');
    }
    unset($manifests['eis']);
    expect(fn () => (new AdapterContractKit)->verifyRegistry($definitions, $manifests))
        ->toThrow(LogicException::class, 'Missing capability manifest: eis');
});

test('удаление каждого required semantic check или fixture обнаруживается', function (): void {
    $kit = new AdapterContractKit;
    foreach (ContractRegistry::manifests() as $manifest) {
        foreach ($manifest->cases as $index => $case) {
            $remaining = $manifest->cases;
            unset($remaining[$index]);
            expect(fn () => $kit->verify(new ContractManifest($manifest->definition, array_values($remaining), $manifest->additionalRequired)))
                ->toThrow(LogicException::class, 'Missing semantic check: '.$case->key());
            $missing = $manifest->cases;
            $missing[$index] = new ContractCase($case->capability, $case->scenario, [], $case->expected, $case->observe);
            expect(fn () => $kit->verify(new ContractManifest($manifest->definition, $missing, $manifest->additionalRequired)))
                ->toThrow(LogicException::class, 'Missing fixture: '.$case->key());
        }
    }
    expect(fn () => FixtureCorpus::read('tests/Fixtures/Platforms/Eis/Csv/missing.csv'))
        ->toThrow(LogicException::class, 'Unregistered contract fixture');
});

test('настоящая parser mutation без overflow guard нарушает общий golden contract', function (): void {
    $path = (new ReflectionClass(EisListingSource::class))->getFileName();
    $source = file_get_contents($path);
    $mutant = str_replace('final readonly class EisListingSource', 'final readonly class ContractOverflowMutant', $source, $renames);
    $mutant = str_replace('if ($count > $this->policy->blockSize)', 'if (false)', $mutant, $mutations);
    expect([$renames, $mutations])->toBe([1, 1]);
    $tempFile = tempnam(sys_get_temp_dir(), 'eis_overflow_mutant_');
    expect($tempFile)->toBeString();
    $mutantPath = $tempFile.'.php';
    expect(rename($tempFile, $mutantPath))->toBeTrue();
    try {
        expect(file_put_contents($mutantPath, $mutant))->not->toBeFalse();
        require_once $mutantPath;
    } finally {
        @unlink($mutantPath);
    }
    $class = 'App\\Services\\Platforms\\Eis\\ContractOverflowMutant';
    $adapter = new $class(new EisPolicy(config()), new RecordingOutbound, ContractFixtures::id());
    $case = array_values(array_filter(EisContractManifest::manifest()->cases, fn (ContractCase $case): bool => $case->key() === 'listing.overflow'))[0];
    $mutation = new ContractCase($case->capability, $case->scenario, $case->fixtures, $case->expected,
        fn (): SemanticObservation => SemanticObservation::listing($adapter->parse(EisContractManifest::request(),
            ContractRuntime::response(FixtureCorpus::read($case->fixtures[0]), 'text/csv'))));
    expect(fn () => (new AdapterContractKit)->verifyCase($mutation))->toThrow(ExpectationFailedException::class, 'Semantic contract mismatch');
    expect($case->expected->reason)->toBe(AssessmentReason::Overflow);
});

test('прежние parser guards и datasets сохранены без удаления сценариев', function (): void {
    $inventory = json_decode(file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/parser-scenarios.json')), true, 512, JSON_THROW_ON_ERROR);
    $before = json_decode(file_get_contents(base_path('tests/Fixtures/ProcessCore/original-executed-scenarios.json')), true, 512, JSON_THROW_ON_ERROR)['cases'];
    $transfers = json_decode(file_get_contents(base_path('tests/Fixtures/ProcessCore/scenario-transfers.json')), true, 512, JSON_THROW_ON_ERROR)['transfers'];
    $moves = json_decode(file_get_contents(base_path('tests/Fixtures/ProcessCore/platforms-move-map.json')), true, 512, JSON_THROW_ON_ERROR)['moves'];
    $count = 0;
    foreach ($inventory['files'] as $entry) {
        expect(is_file(base_path($entry['path'])))->toBeTrue();
        expect(hash_file('sha256', base_path($entry['path'])))->toBe($entry['sha256']);
        foreach ($entry['scenarios'] as $scenario) {
            assertPreservedParserScenario($entry['path'], $scenario, $before, $transfers, $moves);
            $count++;
        }
    }
    expect($count)->toBe(133);
});

test('inventory rejects a missing dataset transfer and a replacement with no real assertions', function (): void {
    $before = json_decode(file_get_contents(base_path('tests/Fixtures/ProcessCore/original-executed-scenarios.json')), true, 512, JSON_THROW_ON_ERROR)['cases'];
    $transfers = json_decode(file_get_contents(base_path('tests/Fixtures/ProcessCore/scenario-transfers.json')), true, 512, JSON_THROW_ON_ERROR)['transfers'];
    $file = 'tests/Feature/Crawler/CardCollectDetailsTest.php';
    $scenario = 'таймаут карточки сохраняет числовые фазы транспорта без URL и credentials';
    $index = array_key_first(array_filter($transfers, static fn (array $t): bool => $t['source']['file'] === $file && str_starts_with($t['source']['name'], $scenario)));
    expect($index)->not->toBeNull();
    $missing = $transfers;
    unset($missing[$index]);
    expect(fn () => assertPreservedParserScenario($file, $scenario, $before, array_values($missing), []))
        ->toThrow(ExpectationFailedException::class, 'Missing exact parser transfer');
    $invalid = $transfers;
    $invalid[$index]['replacements'][0]['name'] = 'nonexistent parser assertion';
    expect(fn () => assertPreservedParserScenario($file, $scenario, $before, $invalid, []))->toThrow(ExpectationFailedException::class);
});

test('сохранены точные CSV resource bounds и UTF8 BOM', function (): void {
    $parser = new EisCsvParser;
    $header = FixtureCorpus::read(EisContractManifest::CSV.'neutral-empty.csv');
    $valid = FixtureCorpus::read(EisContractManifest::CSV.'neutral-valid.csv');
    expect($parser->parse("\xEF\xBB\xBF".$valid))->toBe($parser->parse($valid));
    $row = "00042;Работы;Подача заявок;31.10.2026;31.10.2026;1;RUB\n";
    expect($parser->parseBatch($header.str_repeat($row, 1000))['records'])->toBe(1000);
    expect(fn () => $parser->parseBatch($header.str_repeat($row, 1001)))
        ->toThrow(SourceResponseLimitExceeded::class);
    expect($parser->parseBatch("field\n".str_repeat('x', 262144))['records'])->toBe(1);
    expect(fn () => $parser->parseBatch("field\n".str_repeat('x', 262145)))
        ->toThrow(SourceResponseLimitExceeded::class);
    $columns = implode(';', array_map(fn (int $i): string => 'c'.$i, range(1, 256)));
    expect($parser->parseBatch($columns)['header'])->toHaveCount(256);
    expect(fn () => $parser->parseBatch($columns.';extra'))
        ->toThrow(SourceResponseLimitExceeded::class);
    expect(fn () => $parser->parseBatch(str_repeat(';', 128001)))
        ->toThrow(SourceResponseLimitExceeded::class, 'separator count');
});
