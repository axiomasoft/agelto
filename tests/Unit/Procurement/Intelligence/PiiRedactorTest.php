<?php

declare(strict_types=1);

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Intelligence\Contract\RedactionResult;

test('маскирует телефоны, email, СНИЛС, паспорт, ИНН-12 и ФИО у контактных маркеров', function (
    string $input,
    string $expected,
    string $expectedCategory,
): void {
    $redactor = new PiiRedactor;
    $result = $redactor->redactText($input);

    expect($result->text)->toBe($expected)
        ->and($result->piiState)->toBe(PiiState::Redacted)
        ->and($result->wasRedacted())->toBeTrue()
        ->and($result->redactorVersion)->toBe(PiiRedactor::REDACTOR_VERSION)
        ->and($result->redactedCounts[$expectedCategory] ?? 0)->toBeGreaterThanOrEqual(1);
})->with([
    'телефон +7 со скобками' => [
        'Тел.: +7 (999) 123-45-67 по вопросам поставки',
        'Тел.: [PHONE] по вопросам поставки',
        'phone',
    ],
    'телефон +7 слитно' => [
        'Связь +79991234567 в рабочее время',
        'Связь [PHONE] в рабочее время',
        'phone',
    ],
    'телефон 8 со скобками' => [
        'Факс 8 (495) 123-45-67',
        'Факс [PHONE]',
        'phone',
    ],
    'телефон 8 через дефисы' => [
        'Горячая линия 8-800-555-35-35',
        'Горячая линия [PHONE]',
        'phone',
    ],
    'телефон 8 слитно' => [
        'Моб. 89161234567',
        'Моб. [PHONE]',
        'phone',
    ],
    'email' => [
        'Писать на ivanov.p+zakupki@company-stroy.ru до пятницы',
        'Писать на [EMAIL] до пятницы',
        'email',
    ],
    'СНИЛС с маркером' => [
        'СНИЛС: 123-456-789 01 проверен',
        'СНИЛС: [SNILS] проверен',
        'snils',
    ],
    'СНИЛС на 8 с маркером не путается с телефоном' => [
        'СНИЛС 812-345-678 90',
        'СНИЛС [SNILS]',
        'snils',
    ],
    'СНИЛС без маркера в стандартном формате' => [
        'Номер 112-233-445 95 указан в анкете',
        'Номер [SNILS] указан в анкете',
        'snils',
    ],
    'паспорт с серией и номером' => [
        'Паспорт РФ серия 45 08 № 123456 выдан ОВД',
        'Паспорт РФ [PASSPORT] выдан ОВД',
        'passport',
    ],
    'паспорт сокращённо' => [
        'паспорт: 4508 123456',
        'паспорт: [PASSPORT]',
        'passport',
    ],
    'серия и номер паспорта' => [
        'Документ серия 45 09 номер 654321',
        'Документ серия [PASSPORT]',
        'passport',
    ],
    'ИНН-12 с маркером' => [
        'ИНН 500100732259 (ИП)',
        'ИНН [INN12] (ИП)',
        'inn12',
    ],
    'ИНН-12 синтетический с маркером' => [
        'ИНН: 123456789012',
        'ИНН: [INN12]',
        'inn12',
    ],
    'валидный по ФНС ИНН-12 без маркера' => [
        'Реквизит физлица 500100732259 в приложении',
        'Реквизит физлица [INN12] в приложении',
        'inn12',
    ],
    'ФИО у маркера контактное лицо' => [
        'Контактное лицо: Иванов Иван Иванович.',
        'Контактное лицо: [PERSON].',
        'fio',
    ],
    'ФИО с инициалами у маркера исполнитель' => [
        'Исполнитель: Петров А.С.',
        'Исполнитель: [PERSON]',
        'fio',
    ],
    'инициалы перед фамилией у маркера подписал' => [
        'Подписал: И.И. Сидоров',
        'Подписал: [PERSON]',
        'fio',
    ],
    'ФИО без двоеточия у маркера контактное лицо' => [
        'Контактное лицо Соколова-Миронова Анна Сергеевна',
        'Контактное лицо [PERSON]',
        'fio',
    ],
    'ФИО у маркера Ф.И.О.' => [
        'Ф.И.О.: Смирнов Д.А.',
        'Ф.И.О.: [PERSON]',
        'fio',
    ],
]);

test('НЕ портит 10-значный ИНН юрлица, ГОСТы, марки насосов, номера ЕИС и характеристики 40 м³/ч', function (string $cleanText): void {
    $redactor = new PiiRedactor;
    $result = $redactor->redactText($cleanText);

    expect($result->text)->toBe($cleanText)
        ->and($result->piiState)->toBe(PiiState::Clean)
        ->and($result->wasRedacted())->toBeFalse()
        ->and($result->totalRedactions())->toBe(0)
        ->and($result->redactorVersion)->toBe(PiiRedactor::REDACTOR_VERSION);
})->with([
    'ИНН-10 юрлица на 7' => ['ИНН 7707083893, КПП 770701001, ПАО Сбербанк'],
    'ИНН-10 юрлица на 8' => ['Заказчик ИНН 8602067092 / КПП 860201001'],
    'ГОСТы и СП' => ['Выполнить по ГОСТ 31356-2007, ГОСТ Р 52289-2019 и СП 48.13330.2019.'],
    'марки насосов и техники' => ['Поставка Grundfos CR 45-2-2, Wilo-CronoLine IL 80/160-11/2, КМ 100-80-160 и VOGELE SUPER 1800-2.'],
    'пример ТЗ 40 м³/ч' => ['Подрядчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч.'],
    'номер закупки ЕИС 19 цифр' => ['Извещение № 0173200001425000123 от 20.12.2026'],
    'обычная фраза с маркером исполнитель' => ['Исполнитель обязуется поставить оборудование в срок 30 дней.'],
    'юрлицо после маркера исполнитель' => ['Исполнитель: ООО «СтройМонтаж»'],
    'пустая строка' => [''],
]);

test('redactPayload рекурсивно очищает вложенные строки, сохраняет типы и выставляет Clean или Redacted', function (): void {
    $redactor = new PiiRedactor;

    $dirtyPayload = [
        'schema' => 'tech-spec-review/2',
        'count' => 4,
        'ratio' => 0.5,
        'verified' => false,
        'null_reason' => null,
        'fragments' => [
            [
                'id' => 'p4-7',
                'quote' => 'Контактное лицо: Иванов Иван Иванович, тел. +7 (999) 123-45-67, email ivanov@example.ru. ИНН 7707083893. Подача не менее 40 м³/ч.',
            ],
        ],
    ];

    $redactedResult = $redactor->redactPayload($dirtyPayload);

    expect($redactedResult->piiState)->toBe(PiiState::Redacted)
        ->and($redactedResult->redactorVersion)->toBe(PiiRedactor::REDACTOR_VERSION)
        ->and($redactedResult->text)->toBeNull()
        ->and($redactedResult->payload['count'])->toBe(4)
        ->and($redactedResult->payload['ratio'])->toBe(0.5)
        ->and($redactedResult->payload['verified'])->toBeFalse()
        ->and($redactedResult->payload['null_reason'])->toBeNull()
        ->and($redactedResult->payload['fragments'][0]['quote'])
        ->toBe('Контактное лицо: [PERSON], тел. [PHONE], email [EMAIL]. ИНН 7707083893. Подача не менее 40 м³/ч.');

    $cleanPayload = [
        'schema' => 'tech-spec-review/2',
        'claims' => [
            ['id' => 'a1', 'unit_raw' => 'м³/ч', 'value' => '40'],
        ],
    ];

    $cleanResult = $redactor->redactPayload($cleanPayload);
    expect($cleanResult->piiState)->toBe(PiiState::Clean)
        ->and($cleanResult->payload)->toBe($cleanPayload)
        ->and($cleanResult->redactorVersion)->toBe(PiiRedactor::REDACTOR_VERSION);

    expect($redactor->redactPayload([])->piiState)->toBe(PiiState::Clean);
});

test('PiiRedactor строго идемпотентен при повторном вызове на тексте и payload', function (): void {
    $redactor = new PiiRedactor;

    $rawText = 'Контактное лицо: Иванов Иван Иванович; тел. +7 (999) 123-45-67; ivanov@test.ru; СНИЛС 123-456-789 01; паспорт 45 08 123456; ИНН 500100732259; юрлицо ИНН 7707083893; 40 м³/ч.';
    $once = $redactor->redactText($rawText);
    $twice = $redactor->redactText((string) $once->text);

    expect($once->piiState)->toBe(PiiState::Redacted)
        ->and($twice->text)->toBe($once->text)
        ->and($twice->piiState)->toBe(PiiState::Clean)
        ->and($twice->totalRedactions())->toBe(0);

    $payload = ['nested' => ['quote' => $rawText, 'ok' => 'ГОСТ 31356-2007']];
    $payloadOnce = $redactor->redactPayload($payload);
    $payloadTwice = $redactor->redactPayload($payloadOnce->payload);

    expect($payloadOnce->piiState)->toBe(PiiState::Redacted)
        ->and($payloadTwice->payload)->toBe($payloadOnce->payload)
        ->and($payloadTwice->piiState)->toBe(PiiState::Clean);
});

test('RedactionResult запрещает статус PiiState::Unchecked', function (): void {
    expect(static fn (): RedactionResult => new RedactionResult([], PiiState::Unchecked, 1))
        ->toThrow(InvalidArgumentException::class);
});
