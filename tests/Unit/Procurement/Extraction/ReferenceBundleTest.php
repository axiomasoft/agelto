<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Orchestration\ReferenceBundle;

test('смешанный PDF сохраняет цифровые строки и добавляет только запрошенные страницы OCR', function (): void {
    $native = "# COORDINATE_DUMP_TSV\n# PDF_TEXT_LAYER_MISSING_OR_SCAN\n# OCR_PAGES 1,3\n# PAGE 2\n2:1\tЦифровая\n";
    $ocr = "[page:1]\nСкан 1\n[page:2]\nДубликат\n[page:3]\nСкан 3\n";
    $result = ReferenceBundle::assemble($native, $ocr, 1024);
    expect($result->content)->toStartWith($native)->toContain('Скан 1', 'Скан 3')->not->toContain('Дубликат')
        ->and($result->ocrTruncated)->toBeFalse();
});

test('выборочные номера OCR абсолютны и ограничены запрошенным диапазоном', function (string $ocr): void {
    $native = "# COORDINATE_DUMP_TSV\n# PDF_TEXT_LAYER_MISSING_OR_SCAN\n# OCR_PAGES 1,3,5\n";
    $result = ReferenceBundle::assemble($native, $ocr, 1024, 2, 5);
    expect($result->content)->toContain('Три', 'Пять')->not->toContain('Один', 'Два', 'Четыре');
})->with([
    "Один\fДва\fТри\fЧетыре\fПять",
    "--- Page 1 ---\nОдин\n--- Page 2 ---\nДва\n--- Page 3 ---\nТри\n--- Page 4 ---\nЧетыре\n--- Page 5 ---\nПять",
]);

test('отсутствие нужной страницы не дописывает весь OCR', function (string $text): void {
    $native = "# COORDINATE_DUMP_TSV\n# PDF_TEXT_LAYER_MISSING_OR_SCAN\n# OCR_PAGES 9\n";
    expect(ReferenceBundle::assemble($native, $text, 1024)->content)->toBe($native);
})->with(["[page:1]\nОдин", 'Без разметки', "Один\fДва"]);

test('лимит учитывает весь OCR с обрамлением, сохраняя исходные строки и UTF-8', function (): void {
    $native = "# COORDINATE_DUMP_TSV\n# PDF_TEXT_LAYER_MISSING_OR_SCAN\n# PAGE 2\n2:1\tЦифровая\n";
    $text = "Первая\n".str_repeat('Я', 100);
    $exact = strlen($native."\n# OCR_REPRESENTATION_TEXT\n".$text."\n");
    expect(ReferenceBundle::assemble($native, $text, $exact)->content)->toEndWith($text."\n");
    $limited = ReferenceBundle::assemble($native, $text, $exact - 1);
    expect($limited->content)->toStartWith($native)->toContain('Первая', '# TRUNCATED_AT_BYTE_LIMIT')->not->toContain('Я')
        ->and(strlen($limited->content))->toBeLessThan($exact)
        ->and($limited->ocrTruncated)->toBeTrue();
    $warning = "\n# TRUNCATED_AT_BYTE_LIMIT\n";
    expect(ReferenceBundle::assemble($native, $text, strlen($native.$warning))->content)->toBe($native.$warning);
    $full = ReferenceBundle::assemble($native, $text, strlen($native));
    expect($full->content)->toBe($native)->and($full->ocrTruncated)->toBeTrue();
});

test('без DocKit ограничение включает заголовок, без места под предупреждение вложение пропускается', function (): void {
    $text = "Строка\n".str_repeat('Я', 200);
    $limited = ReferenceBundle::assemble(null, $text, 220);
    expect($limited->content)->toContain('Строка', '# TRUNCATED_AT_BYTE_LIMIT')
        ->and(strlen($limited->content))->toBeLessThanOrEqual(220)
        ->and(ReferenceBundle::assemble(null, $text, 5)->content)->toBeNull();
});

test('маркер отсечения таблицы сохраняется без добавления OCR', function (): void {
    $native = "# COORDINATE_DUMP_TSV\n# TRUNCATED_AT_ROW_LIMIT {\"last\":\"sheet:Main:row:1\"}\n";
    expect(ReferenceBundle::needsOcr($native))->toBeFalse()
        ->and(ReferenceBundle::assemble($native, 'лишнее', 1024)->content)->toBe($native);
});

test('старый набор и отказ DocKit не раскрывают соседнюю страницу при пропуске диапазона', function (?string $native): void {
    foreach (["[page:1]\nforeign", 'unanchored', "one\ftwo"] as $ocr) {
        expect(ReferenceBundle::assemble($native, $ocr, 4096, 3, 3)->content)->toBe($native);
    }
})->with([null, "# PDF_TEXT_LAYER_MISSING_OR_SCAN\n"]);

test('справка исключает неполное или неоднозначное покрытие выбранных страниц', function (string $ocr): void {
    $native = "# COORDINATE_DUMP_TSV\n# PDF_TEXT_LAYER_MISSING_OR_SCAN\n# OCR_PAGES 1,2,3\n";
    expect(ReferenceBundle::assemble(null, $ocr, 4096, 1, 3)->content)->toBeNull()
        ->and(ReferenceBundle::assemble($native, $ocr, 4096, 1, 3)->content)->toBe($native);
})->with([
    "[page:1]\nА\n[page:3]\nВ",
    "[page:1]\nА\n[page:2]\nБ\n[page:2]\nДубль\n[page:3]\nВ",
    "--- Page 2 ---\nБ\n--- Page 1 ---\nА\n--- Page 3 ---\nВ",
    "А\fБ\f",
]);

test('разные маркеры страниц не раскрывают текст соседней страницы', function (): void {
    $ocr = "[page:1]\nА\n--- Page 2 ---\nБ";
    expect(ReferenceBundle::sliceOcrTextByPageRange($ocr, 1, 1, strict: true))->toBe("[page:1]\nА\n");
});
