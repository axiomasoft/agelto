<?php

declare(strict_types=1);

use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Fixture\FixtureManifestReader;

test('скрытая копия 158 подписей не удваивает смету, а встречные поправки НДС остаются на своих адресах', function (): void {
    $code = 'EST-XLSX-COM-002';
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $entry = array_column($entries, null, 'code')[$code];
    $source = CorpusSource::open(config('ai.fixtures.source_dir'), $entry['source_path'], $entry['size_bytes'], $entry['sha256']);
    $gold = json_decode(file_get_contents(base_path($entry['gold_path'])), true, flags: JSON_THROW_ON_ERROR)['estimates'][0];
    $profile = json_decode(file_get_contents(config('ai.fixtures.gold_dir')."/{$code}.profile.json"), true, flags: JSON_THROW_ON_ERROR)['estimates'][0];

    $doc = new DOMDocument;
    $doc->loadXML(file_get_contents("zip://{$source->path}#xl/worksheets/sheet1.xml"), LIBXML_NONET);
    $xml = new DOMXPath($doc);
    $xml->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $values = $formulas = [];
    foreach ($xml->query('//s:c') as $cell) {
        $at = $cell->getAttribute('r');
        $values[$at] = $xml->evaluate('string(s:v | s:is/s:t)', $cell);
        if ($cell->getElementsByTagName('f')->length > 0) {
            $formulas[$at] = $xml->evaluate('string(s:f)', $cell);
        }
    }

    expect($entry['gold_source'])->toBe('synthetic')
        ->and($entry['quirks'])->toContain('PILOT_DERIVED')
        ->and($xml->evaluate('count(//s:col[@min="10" and @max="32" and @hidden="1"])'))->toBe(1.0)
        ->and($gold['rows'])->toHaveCount(158)
        ->and($gold['totals']['footer'])->toHaveCount(15)
        ->and($formulas)->toHaveCount(8)->toMatchArray([
            'H181' => 'G181', 'H193' => 'ROUND(H192*0.2,2)', 'H194' => 'H192+H193',
            'H195' => 'H46+H84+H147+H192', 'H196' => 'ROUND(H195*0.2,2)', 'H197' => 'H195+H196',
        ]);
    foreach ($profile['header_cells'] as $quotes) {
        foreach ($quotes as $quote) {
            expect($values[$quote['cell']])->toBe($quote['text']);
        }
    }

    // Интервалы размечены по исходному листу независимо от генератора книги.
    $groups = [
        [[14, 36], [38, 45]],
        [[51, 61], [63, 83]],
        [[89, 95], [97, 123], [125, 146]],
        [[152, 183], [185, 191]],
    ];
    $index = 0;
    $net = $tax = '0';
    foreach ($groups as $section => $intervals) {
        $sum = '0';
        foreach ($intervals as [$first, $last]) {
            foreach (range($first, $last) as $line) {
                $work = $gold['rows'][$index++];
                expect($values['A'.$line])->toBe((string) $index)
                    ->and($values['U'.$line])->toBe($values['B'.$line])
                    ->and($work['section_title'])->toBe($values['A'.[12, 49, 87, 150][$section]])
                    ->and(bcmul($values['F'.$line], $values['G'.$line], 2))->toBe(bcadd($values['H'.$line], '0', 2));
                foreach ($profile['columns'] as $field => $column) {
                    expect($values[$column.$line])->toBe($work[$field], $column.$line);
                }
                $sum = bcadd($sum, $values['H'.$line], 2);
            }
        }
        $total = [46, 84, 147, 192][$section];
        $vat = $values['H'.($total + 1)];
        expect($sum)->toBe(bcadd($values['H'.$total], '0', 2))
            ->and(bcsub($vat, bcmul($sum, '0.20', 2), 2))->toBe(['0.00', '-0.01', '0.01', '0.00'][$section])
            ->and(bcadd($sum, $vat, 2))->toBe(bcadd($values['H'.($total + 2)], '0', 2));
        $net = bcadd($net, $sum, 2);
        $tax = bcadd($tax, $vat, 2);
    }
    expect($index)->toBe(158)
        ->and($net)->toBe(bcadd($values['H195'], '0', 2))
        ->and($tax)->toBe(bcadd($values['H196'], '0', 2))
        ->and(bcadd($net, $tax, 2))->toBe(bcadd($values['H197'], '0', 2));

    foreach ([46, 84, 147, 192, 195] as $group => $start) {
        for ($offset = 0; $offset < 3; $offset++) {
            $line = $start + $offset;
            expect($gold['totals']['footer'][$group * 3 + $offset])->toBe([
                'label' => $values['B'.$line], 'value' => $values['H'.$line],
            ]);
        }
    }
});
