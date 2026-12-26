<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftDeterministicExtractor;
use App\Services\Procurement\Analyzers\ContractDraft\Validation\ContractDraftProposalValidator;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Prepare\DocxStructure;

test('стороны, рублёвая шапка и срок извлекаются из привязанной структуры DOCX', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'contract');
    try {
        file_put_contents($path, gzdecode(file_get_contents(dirname(__DIR__, 5).'/resources/corpus/common/sources/TERM-DOCX-001.docx.gz')));
        $shape = DocxStructure::read($path);
    } finally {
        unlink($path);
    }
    $rendered = <<<'TEXT'
[page:1]
Проект договора. Заказчик — Учебная лаборатория. Подрядчик — Мастерская макетов.
Условие Сумма, руб.
Цена договора 2400
Обеспечение исполнения 240
Срок выполнения работ: 14 календарных дней. Смета приложена отдельным файлом.
TEXT;
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $rendered, 'docx', meta: ['docx_structure' => $shape]);
    $regions = (new RegionPlanner)->plan($ir);
    expect($ir->meta['gaps'])->toBe([])
        ->and(array_column($regions, 'analyzer'))->toBe(['contract_draft']);
    $text = $regions[0]['text'];
    $manifest = FragmentManifest::fromRegion(SubjectRef::procurement(12), 13, 14, $text, hash('sha256', $text));
    $proposal = (new ContractDraftDeterministicExtractor)->extract($manifest);
    $validator = new ContractDraftProposalValidator;
    $result = $validator->validate($proposal, $manifest);
    $rows = json_decode(file_get_contents(dirname(__DIR__, 5).'/resources/corpus/contracts/TERM-DOCX-001.json'), true, flags: JSON_THROW_ON_ERROR)['regions'][0]['rows'];
    expect($result->valid)->toBeTrue()
        ->and(array_column($result->terms, 'category'))->toBe(['customer', 'contractor', 'amount', 'security', 'term']);
    foreach ($rows as $i => $row) {
        $term = $result->terms[$i];
        expect($term['evidence'][0]['locator']['source_address'])->toBe($row['address']);
        if (isset($row['name'])) {
            expect($term['party_name'])->toBe($row['name']);
        } elseif (isset($row['unit_address'])) {
            expect($term['payment_amount'])->toBe((string) $row['amount'])
                ->and($term['currency'])->toBe('RUB')
                ->and($term['evidence'][1]['locator']['source_address'])->toBe($row['unit_address']);
        } else {
            expect($term['duration_value'])->toBe($row['days'])
                ->and($term['calendar_kind'])->toBe('calendar_days');
        }
    }
    $wrong = $proposal;
    $wrong['terms'][3]['obligated_party'] = 'contractor';
    expect($validator->validate($wrong, $manifest)->valid)->toBeFalse();
    $wrong = $proposal;
    $wrong['terms'][2]['payment_amount'] = '240';
    expect($validator->validate($wrong, $manifest)->valid)->toBeFalse();
    $wrong = $proposal;
    $wrong['terms'][3]['evidence'][1]['fragment_id'] = 'b1-1';
    expect($validator->validate($wrong, $manifest)->valid)->toBeFalse();
});

test('рубли не переносятся через разделитель, на процент, тысячи или несвязанную таблицу', function (): void {
    $text = "[page:1/block:1] Проект контракта. Заказчик передаёт эскиз.\n"
        ."[page:1/block:2] Показатель\tРазмер, руб.\n"
        ."[page:1/block:3] Цена контракта\t865,03\n"
        ."[page:1/block:4] Приложение\n"
        ."[page:1/block:5] Обеспечение исполнения контракта\t100\n"
        ."[page:1/block:6] Показатель\tРазмер, тыс. руб.\n"
        ."[page:1/block:7] Цена контракта\t130\n"
        ."[page:1/block:8] Условие\tСумма, руб.\n"
        ."[page:1/block:9] Обеспечение исполнения\t10%\n"
        .'[page:1/block:10] Срок подачи заявок: 12 дней.';
    $manifest = FragmentManifest::fromRegion(SubjectRef::procurement(12), 13, 14, $text, hash('sha256', $text));
    $proposal = (new ContractDraftDeterministicExtractor)->extract($manifest);
    $result = (new ContractDraftProposalValidator)->validate($proposal, $manifest);
    expect($result->valid)->toBeTrue()
        ->and(array_column($result->terms, 'category'))->toBe(['amount'])
        ->and($result->terms[0]['payment_amount'])->toBe('865.03');
});
