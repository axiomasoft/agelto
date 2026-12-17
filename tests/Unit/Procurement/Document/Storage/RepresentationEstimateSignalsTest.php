<?php

declare(strict_types=1);

use App\Services\Procurement\Document\Retention\RepresentationEstimateSignals;

test('текстовые признаки сметы учитывают каждую границу байтов UTF-8', function (string $title): void {
    for ($i = 1; $i < strlen($title); $i++) {
        $signals = new RepresentationEstimateSignals;
        $signals->observe(substr($title, 0, $i));
        $signals->observe(substr($title, $i));
        expect($signals->allowsRemoval(false))->toBeFalse()
            ->and($signals->allowsRemoval(true))->toBeTrue();
    }
})->with(['СМЕТА', 'ЛСР_01', 'КС-2', 'ССРСС', 'Локальный     расчёт', 'ГЭСН', 'Сметная прибыль']);

test('пустая выгрузка со служебными метками и испорченная кодировка не разрешают очистку', function (string $text): void {
    $signals = new RepresentationEstimateSignals;
    foreach (str_split($text) as $byte) {
        $signals->observe($byte);
    }
    expect($signals->allowsRemoval(false))->toBeFalse()
        ->and($signals->allowsRemoval(true))->toBeFalse();
})->with([
    'page markers' => ["[page:1]\n[page:2]"],
    'sheet name' => ['[sheet:Документы]'],
    'bad byte' => [fn () => "[page:1]\xFF"],
    'incomplete UTF-8' => [fn () => "Протокол\xD0"],
    'NUL' => [fn () => "Протокол\0"],
]);

test('явное отрицание в протоколе не скрывает самостоятельный признак сметы', function (): void {
    $text = 'Смета отсутствует.';
    for ($i = 1; $i < strlen($text); $i++) {
        $signals = new RepresentationEstimateSignals;
        $signals->observe(str_repeat('Протокол ', 30).substr($text, 0, $i));
        $signals->observe(substr($text, $i));
        expect($signals->allowsRemoval(false))->toBeTrue();
        $signals->observe(' Приложение ЛСР-1');
        expect($signals->allowsRemoval(false))->toBeFalse();
    }
});
