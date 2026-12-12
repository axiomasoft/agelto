<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Services\Procurement\Extraction\Orchestration\AssembledRepairGuard;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Publication\AssembledRepairPlanner;
use App\Services\Procurement\Extraction\Publication\PublicationStageCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use ControLlm\Application\Schema\CanonicalJson;

test('ключ отдельной работы зависит от покрытия, версии и цели, первичные входы неизменны', function (): void {
    $run = ProcessUuid::derived('assembly');
    $recipe = ContentHash::of('recipe');
    $base = new PublicationCompleted($run, $recipe, 1, ContentHash::of('all fragments'));
    $payload = ['attempt' => 1, 'targets' => [(new SectionRepairTarget('a', '1', ['2'], '100', '90', '10'))->toArray()]];
    $plan = AssembledRepairRepository::proposal($base, 'slice:0', 1, $payload);
    $key = ContentHash::of($plan);
    $updated = new PublicationCompleted($run, $recipe, 1, ContentHash::of('changed fragment'));
    expect($plan)->toBe(AssembledRepairRepository::proposal($base, 'slice:0', 1, $payload))
        ->not->toBe(AssembledRepairRepository::proposal($updated, 'slice:0', 1, $payload))
        ->not->toBe(AssembledRepairRepository::proposal($base, 'slice:1', 1, $payload));
    $codec = new ProcessPayloadCodec;
    $stage = new PublicationStageCodec;
    $review = new PublicationCompleted($run, $recipe, 1, $base->digest, $plan);
    expect($stage->encodeResult($base)->schemaVersion)->toBe(1)
        ->and($stage->decodeResult($stage->encodeResult($review)))->toEqual($review);
    foreach ([
        [new PublicationInput($run, $recipe, 1), new PublicationInput($run, $recipe, 1, $key)],
        [new ExtractionWindowInput($run, 'pages:0', $recipe), new ExtractionWindowInput($run, 'pages:0', $recipe, $key)],
        [new DocumentExtractionInput($run, $recipe, 0, 1, 20, 1, 20, 0), new DocumentExtractionInput($run, $recipe, 0, 1, 20, 1, 20, 0, repairKey: $key)],
    ] as [$primary, $repair]) {
        $encoded = $codec->encodeInput($repair);
        expect($codec->encodeInput($primary)->json)->not->toContain('repair_key')
            ->and($codec->decodeInput($encoded))->toEqual($repair)
            ->and((new WorkIdentity($repair))->key())->not->toEqual((new WorkIdentity($primary))->key())
            ->and((new WorkIdentity($codec->decodeInput($encoded)))->key())->toEqual((new WorkIdentity($repair))->key());
    }
});

test('выбор учитывает все цели и не разрешает неоднозначный фрагмент', function (): void {
    expect(AssembledRepairPlanner::singleOwner([['slice:0'], ['slice:0']], 2))->toBe('slice:0')
        ->and(AssembledRepairPlanner::singleOwner([['slice:0'], ['slice:1']], 2))->toBeNull()
        ->and(AssembledRepairPlanner::singleOwner([['slice:0', 'slice:1']], 1))->toBeNull()
        ->and(AssembledRepairPlanner::singleOwner([[]], 1))->toBeNull()
        ->and(AssembledRepairPlanner::singleOwner([['slice:0']], 2))->toBeNull();
});

test('ремонт меняет только заявленную страницу без изменения остального документа и итогов', function (): void {
    $payload = ['targets' => [['page_range' => '20']]];
    $source = ['rows' => [
        ['source_location' => 'page:19:line:3', 'value' => '1.0000001'],
        ['source_location' => 'page:20:line:3', 'value' => '2.00'],
    ], 'totals' => [['source_location' => 'page:21:line:5', 'value' => '3.00']]];
    $base = CanonicalJson::encode($source);
    $source['rows'][1]['value'] = '2.01';
    expect(AssembledRepairGuard::preservesOutsidePages($base, CanonicalJson::encode($source), $payload))->toBeTrue();
    $source['rows'][0]['value'] = '1.0000002';
    expect(AssembledRepairGuard::preservesOutsidePages($base, CanonicalJson::encode($source), $payload))->toBeFalse();
    $source['rows'][0]['value'] = '1.0000001';
    $source['totals'] = [];
    expect(AssembledRepairGuard::preservesOutsidePages($base, CanonicalJson::encode($source), $payload))->toBeFalse();
});

test('строковое окно не разрешает правки соседних индексов', function (): void {
    $payload = ['targets' => [['anomalous_row_indexes' => [0]]]];
    $json = static fn (int $a, int $b): string => CanonicalJson::encode([
        'rows' => [['row' => ['row_index' => 0, 'value' => $a]], ['row' => ['row_index' => 1, 'value' => $b]]],
        'totals' => [],
    ]);
    expect(AssembledRepairGuard::preservesOutsidePages($json(1, 2), $json(3, 2), $payload, byRow: true))->toBeTrue()
        ->and(AssembledRepairGuard::preservesOutsidePages($json(1, 2), $json(3, 4), $payload, byRow: true))->toBeFalse();
});

test('изменение лимита допускает первичный результат, неизвестный исход требует сверки', function (): void {
    $codec = new ExtractionStageCodec;
    $key = ContentHash::of('repair');
    $denied = new RepairDeclined($key, 'budget_cap_exceeded');
    expect($codec->decodeResult($codec->encodeResult($denied)))->toEqual($denied)
        ->and(fn () => new RepairDeclined($key, 'provider_result_unknown'))->toThrow(InvalidArgumentException::class);
});
