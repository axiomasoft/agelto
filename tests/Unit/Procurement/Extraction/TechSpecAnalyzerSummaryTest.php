<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\Analysis;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;

test('сводка ТЗ считает требования и риски из результата-коллекции', function (): void {
    $analysis = new Analysis;
    $analysis->result = collect([
        'key_requirements' => ['Срок поставки', 'Гарантия', 'Сертификаты'],
        'risks' => ['Штрафы'],
    ]);

    $summary = (new TechSpecAnalyzer)->summarize($analysis);

    expect($summary->title)->toBe('ТЗ: 3 треб., 1 рисков')
        ->and($summary->metrics[0]->value)->toBe(3)
        ->and($summary->metrics[1]->value)->toBe(1);
});

test('сводка ТЗ без результата или с нечисловыми разделами даёт нули', function (?array $result): void {
    $analysis = new Analysis;
    $analysis->result = $result === null ? null : collect($result);

    $summary = (new TechSpecAnalyzer)->summarize($analysis);

    expect($summary->title)->toBe('ТЗ: 0 треб., 0 рисков');
})->with([
    'нет результата' => [null],
    'разделы не списки' => [['key_requirements' => 'текст', 'risks' => 5]],
]);
