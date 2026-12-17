<?php

declare(strict_types=1);

use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\Extraction\Legacy\StoredDocumentSlices;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * @param  list<array<array-key, mixed>>  $rows
 * @param  list<array<string, mixed>>  $totals
 * @return array{string,string}
 */
function attachedSliceFixture(int $index, array $rows, array $totals = []): array
{
    $plan = ['slice_index' => $index, 'target_start_page' => $index ? 21 : 1, 'target_end_page' => $index ? 21 : 20,
        'slice_start_page' => $index ? 19 : 1, 'slice_end_page' => $index ? 21 : 20, 'context_lead_pages' => $index ? 2 : 0];
    $json = CanonicalJson::encode(['estimates' => [['ordinal' => 1, 'currency' => 'RUB', 'rows' => $rows, 'totals' => $totals]]]);

    return [CanonicalJson::encode($plan), CanonicalJson::encode($plan + [
        'canonical_json' => $json, 'canonical_hash' => hash('sha256', $json), 'source_hash' => 'source',
        'physical_call_id' => 'call'.$index, 'remote_job_id' => 'job'.$index, 'output_hash' => 'result'.$index,
    ])];
}

test('сшивка сохраняет исходную координату, устраняет эквивалентные повторы и не зависит от порядка', function (): void {
    $row = ['row_index' => 1, 'row_type' => 'item', 'source_location' => 'page:20:line:3', 'quantity' => '1.0000001', 'name' => 'A'];
    $total = ['node_id' => 'a', 'parent_id' => null, 'kind' => 'grand_total', 'source_location' => 'page:20:line:4', 'value' => '25.00', 'label' => 'Итого'];
    [$first, $a] = attachedSliceFixture(0, [$row], [$total]);
    [$last, $b] = attachedSliceFixture(1, [['source_location' => 'СТР. 20, строка 03'] + $row], [['node_id' => 'b', 'source_location' => 'Page 20 line 4'] + $total]);
    $merger = new StoredDocumentSlices;
    $result = $merger->restore([$b, $a], [$first, $last], 'source');
    $estimate = CanonicalJson::decodeAssocObject($result['canonical_json']);
    expect($result)->toBe($merger->restore([$a, $b], [$last, $first], 'source'))
        ->and(data_get($estimate, 'estimates.0.rows'))->toHaveCount(1)
        ->and(data_get($estimate, 'estimates.0.rows.0.source_location'))->toBe('page:20:line:3')
        ->and(data_get($estimate, 'estimates.0.totals'))->toHaveCount(1);
});

test('противоречивая строка PDF не проходит как повтор', function (array $replacement): void {
    $row = ['row_index' => 1, 'row_type' => 'item', 'source_location' => 'page:20:line:3', 'quantity' => '1.0000001', 'index_value' => '1.0000001', 'unit_price_curr' => '1.000001', 'name' => 'A'];
    [$first, $a] = attachedSliceFixture(0, [$row]);
    [$last, $b] = attachedSliceFixture(1, [$replacement + $row]);
    expect(fn () => (new StoredDocumentSlices)->restore([$a, $b], [$first, $last], 'source'))->toThrow(PublicationBlocked::class);
})->with([[['quantity' => '1.0000002']], [['index_value' => '1.0000002']], [['unit_price_curr' => '1.000002']],
    [['source_location' => 'page:20:line:2']], [['source_location' => 'sheet:A:row:1']], [['source_location' => 'page:22:line:1']]]);

test('подмена плана, повтор, потеря последнего интервала и подмена результата не закрывают покрытие', function (): void {
    [$first, $a] = attachedSliceFixture(0, [['row_index' => 1, 'name' => 'A', 'row_type' => 'item', 'source_location' => 'page:1:line:2']]);
    [$last, $b] = attachedSliceFixture(1, []);
    $merger = new StoredDocumentSlices;
    expect($merger->restore([$a, $b], [$first, $last], 'source')['slice_receipts'])->toHaveCount(2);
    foreach ([[$a], [$a, $b, $b], [$a, str_replace('"target_end_page":21', '"target_end_page":22', $b)], [str_replace('page:1:', 'page:2:', $a), $b]] as $rows) {
        expect(fn () => $merger->restore($rows, [$first, $last], 'source'))->toThrow(PublicationBlocked::class);
    }
});

test('одинаковая координата итога не допускает расхождение в копейку', function (): void {
    $total = ['node_id' => 'g', 'parent_id' => null, 'kind' => 'grand_total', 'source_location' => 'page:20:line:4', 'value' => '25.00', 'label' => 'Итого'];
    [$first, $a] = attachedSliceFixture(0, [], [$total]);
    [$last, $b] = attachedSliceFixture(1, [], [['value' => '25.01', 'source_location' => 'стр. 20, строка 4'] + $total]);
    expect(fn () => (new StoredDocumentSlices)->restore([$a, $b], [$first, $last], 'source'))->toThrow(PublicationBlocked::class);
});

test('прежний формат части без отдельного хеша канонического JSON сохраняет проверку плана', function (): void {
    [$first, $a] = attachedSliceFixture(0, [['row_index' => 1, 'name' => 'A', 'row_type' => 'item', 'source_location' => 'page:1:line:2']]);
    $old = CanonicalJson::decodeAssocObject($a);
    unset($old['canonical_hash']);
    $merger = new StoredDocumentSlices;
    expect($merger->restore([CanonicalJson::encode($old)], [$first], 'source')['slice_receipts'])->toHaveCount(1);
    $old['target_end_page'] = 19;
    expect(fn () => $merger->restore([CanonicalJson::encode($old)], [$first], 'source'))->toThrow(PublicationBlocked::class);
});

test('сборка по 20 страниц покрывает границу и хвост при обратном порядке частей', function (int $pages): void {
    $plan = $slices = [];
    for ($index = 0, $first = 1; $first <= $pages; $index++, $first += 20) {
        $last = min($pages, $first + 19);
        $lead = $index === 0 ? 0 : 2;
        $part = ['slice_index' => $index, 'target_start_page' => $first, 'target_end_page' => $last,
            'slice_start_page' => $first - $lead, 'slice_end_page' => $last, 'context_lead_pages' => $lead];
        $rows = [];
        for ($page = $first; $page <= $last; $page++) {
            $rows[] = ['row_index' => count($rows) + 1, 'row_type' => 'item', 'source_location' => "page:{$page}:line:1", 'name' => 'A'];
        }
        $json = CanonicalJson::encode(['estimates' => [['ordinal' => 1, 'currency' => 'RUB', 'rows' => $rows, 'totals' => []]]]);
        $plan[] = CanonicalJson::encode($part);
        $slices[] = CanonicalJson::encode($part + [
            'canonical_json' => $json, 'canonical_hash' => hash('sha256', $json), 'source_hash' => 'source',
            'physical_call_id' => 'call'.$index, 'remote_job_id' => 'job'.$index, 'output_hash' => 'result'.$index,
        ]);
    }

    $merger = new StoredDocumentSlices;
    $result = $merger->restore(array_reverse($slices), $plan, 'source');
    $locations = data_get(CanonicalJson::decodeAssocObject($result['canonical_json']), 'estimates.0.rows.*.source_location');
    expect($result)->toBe($merger->restore($slices, $plan, 'source'))
        ->and($locations)->toBe(array_map(static fn (int $n): string => "page:{$n}:line:1", range(1, $pages)));
})->with([19, 20, 21, 41]);

test('пустой PDF-фрагмент сохраняет квитанцию, но все пустые фрагменты не образуют смету', function (): void {
    [$first, $a] = attachedSliceFixture(0, [['row_index' => 1, 'name' => 'A', 'row_type' => 'item', 'source_location' => 'page:1:line:2']]);
    [$last, $b] = attachedSliceFixture(1, []);
    $empty = CanonicalJson::decodeAssocObject($b);
    $empty['canonical_json'] = '{"estimates":[]}';
    $empty['canonical_hash'] = hash('sha256', $empty['canonical_json']);
    $payload = CanonicalJson::encode($empty);
    $merger = new StoredDocumentSlices;
    $merged = $merger->restore([$a, $payload], [$first, $last], 'source');

    expect(array_column($merged['slice_receipts'], 'slice_index'))->toBe([0, 1])
        ->and($merged['canonical_json'])->toBe($merger->restore([$a], [$first], 'source')['canonical_json'])
        ->and(fn () => $merger->restore([$payload], [$last], 'source'))->toThrow(PublicationBlocked::class);
});
