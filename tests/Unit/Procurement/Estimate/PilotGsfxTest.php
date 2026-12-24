<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Tracks\Native\GsfxEstimateMapper;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;

test('GSFX сохраняет три отдельные записи труда одной позиции и отделяет машинистов', function (): void {
    $source = 'zip://'.resource_path('corpus/estimates/samples/EST-GSFX-PILOT-001.gsfx').'#';
    $properties = file_get_contents($source.'Properties.txt');
    $xml = file_get_contents($source.'Data.xml');
    assert(is_string($properties) && is_string($xml));

    $document = (new GsfxReader)->parse($properties, $xml);
    [$first, $second] = $document->chapters[0]->positions;

    expect(array_column($first->resources, 'resource_type'))->toBe(['Tzr', 'Tzr', 'Tzr', 'Tzm', 'Mch', 'Mch', 'Mat'])
        ->and($first->resources[4]->tzm2022?->quantity)->toBe('0.125')
        ->and($first->resources[5]->tzm2022?->quantity)->toBe('0.5')
        ->and($first->coefficients)->toBeEmpty()
        ->and(array_column($second->coefficients, 'code'))->toBe(['LOCAL'])
        ->and(array_column($document->coefficients, 'code'))->toBe(['DOC']);

    // Tzr по двум позициям дают 1.375 + 2.625 + 3.875 + 1.125 = 9.
    // Две детализации Tzm2022 вместе дают те же 0.625, что и общий Tzm.
    $estimate = (new GsfxEstimateMapper)->map($document->toArray(), null);
    $rows = $estimate['rows'];
    expect($rows)->toHaveCount(3)
        ->and($rows[1]['source_location'])->toBe('gsfx:chapter:0:pos:0')
        ->and(array_column($rows[1]['resources'], 'code'))->toBe(['A', 'B', 'C', 'D', 'E', null, 'F', null, 'G'])
        ->and(array_column($rows[2]['resources'], 'code'))->toBe(['H'])
        ->and($estimate['passport']['labor_hours_workers'])->toBe('9.000000')
        ->and($estimate['passport']['labor_hours_machinists'])->toBe('0.625000');
});
