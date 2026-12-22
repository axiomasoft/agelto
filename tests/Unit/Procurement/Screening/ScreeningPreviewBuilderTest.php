<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\PageTextStatus;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Screening\EstimateCandidateScanner;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use App\Settings\EstimateParsingSettings;

function makePreviewSettings(
    int $headPages = 4,
    int $tailPages = 2,
    int $excelHeadRows = 30,
    int $excelTailRows = 25,
): EstimateParsingSettings {
    $settings = new EstimateParsingSettings;
    $settings->screening_preview_head_pages = $headPages;
    $settings->screening_preview_tail_pages = $tailPages;
    $settings->screening_excel_preview_head_rows = $excelHeadRows;
    $settings->screening_excel_preview_tail_rows = $excelTailRows;

    return $settings;
}

test('ScreeningPreviewBuilder выбирает head 4 + tail 2 страницы PDF без дублирования и добавляет JSON-шапку метаданных', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());

    $pages = [];
    $coveragePages = [];
    for ($i = 1; $i <= 20; $i++) {
        $pages[] = "[page:{$i}]\nСодержимое страницы {$i}".($i === 20 ? "\nИтого с НДС 22%: 1500000.00" : '');
        $coveragePages[] = ['page' => $i, 'status' => $i <= 3 ? PageTextStatus::NativeText->value : PageTextStatus::OcrText->value];
    }

    $preview = $builder->buildFromRepresentation(
        kind: 'text',
        content: implode("\n", $pages),
        meta: [
            'page_count' => 20,
            'ocr_page_ratio' => 0.85,
            'low_confidence_pages' => 2,
            'proved_blank_pages' => 1,
            'avg_chars_per_page' => 1420,
            'has_vector_text_layer' => false,
        ],
        coverage: ['pages' => $coveragePages],
        filename: 'smeta-20p.pdf',
        fileSizeBytes: 4_128_768,
    );

    expect(mb_strlen($preview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        ->and($preview)->toContain('"filename": "smeta-20p.pdf"')
        ->and($preview)->toContain('"extension": "pdf"')
        ->and($preview)->toContain('"page_count": 20')
        ->and($preview)->toContain('"file_size_bytes": 4128768')
        ->and($preview)->toContain('"ocr_page_ratio": 0.85')
        ->and($preview)->toContain('"low_confidence_pages": 2')
        ->and($preview)->toContain('"proved_blank_pages": 1')
        ->and($preview)->toContain('"avg_chars_per_page": 1420')
        ->and($preview)->toContain('"has_vector_text_layer": false')
        ->and($preview)->toContain('[page:1]', '[page:4]', '[page:19]', '[page:20]')
        ->and($preview)->toContain('Итого с НДС 22%: 1500000.00')
        ->and($preview)->toContain('[... omitted 14 middle pages ...]')
        ->and($preview)->not->toContain('[page:5]')
        ->and($preview)->not->toContain('[page:18]');

    // Короткий документ <= head + tail включается целиком без дублирования страниц
    $shortContent = "[page:1]\nСтр 1\n[page:2]\nСтр 2\n[page:3]\nСтр 3\n[page:4]\nСтр 4";
    $shortPreview = $builder->buildFromRepresentation('text', $shortContent, filename: 'short.docx');
    expect(substr_count($shortPreview, '[page:1]'))->toBe(1)
        ->and(substr_count($shortPreview, '[page:4]'))->toBe(1)
        ->and($shortPreview)->toContain('"extension": "docx"')
        ->and($shortPreview)->not->toContain('omitted');
});

test('ScreeningPreviewBuilder жёстко ограничивает превью в 32768 символов, сохраняя шапку и концовку', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());

    $pages = [];
    for ($i = 1; $i <= 10; $i++) {
        $filler = str_repeat("Позиция {$i} монтаж кабельных трасс и электрооборудования; ", 150);
        $marker = $i === 1 ? 'HEADER_START_MARKER ' : ($i === 10 ? ' FOOTER_VAT_22_MARKER' : '');
        $pages[] = "[page:{$i}]\n{$marker}{$filler}{$marker}";
    }

    $preview = $builder->buildFromRepresentation('text', implode("\n", $pages), filename: 'huge.pdf', pageCount: 200);

    expect(mb_strlen($preview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        ->and($preview)->toContain('### SCREENING_METADATA')
        ->and($preview)->toContain('HEADER_START_MARKER')
        ->and($preview)->toContain('FOOTER_VAT_22_MARKER');
});

test('ScreeningPreviewBuilder строит Excel/ODS превью с workbook_manifest, hidden Smeta.ru листами и head 30 + tail 25 строками', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());

    $lines = [];
    for ($sheet = 1; $sheet <= 4; $sheet++) {
        $lines[] = "## SHEET: Смета {$sheet}";
        $rowTotal = $sheet === 1 ? 80 : 10;
        for ($r = 1; $r <= $rowTotal; $r++) {
            $lines[] = "[sheet:{$sheet}:row:{$r}]";
            $lines[] = "{$r}\tКод-{$r}\tРабота {$r}\tшт\t10\t100.00";
        }
    }

    $preview = $builder->buildFromRepresentation(
        kind: 'text_grid',
        content: implode("\n", $lines),
        meta: [
            'sheets' => 4,
            'rows' => 110,
            'hidden_structured_sheets' => ['Source', 'SmtRes'],
            'has_smeta_ru_source_sheets' => true,
            'workbook_manifest' => [
                'visible_sheets' => [
                    ['name' => 'Смета 1', 'rows' => 80, 'cols' => 6, 'sheet_state' => 'visible'],
                    ['name' => 'Смета 2', 'rows' => 10, 'cols' => 6, 'sheet_state' => 'visible'],
                    ['name' => 'Смета 3', 'rows' => 10, 'cols' => 6, 'sheet_state' => 'visible'],
                    ['name' => 'Смета 4', 'rows' => 10, 'cols' => 6, 'sheet_state' => 'visible'],
                ],
                'hidden_structured_sheets' => ['Source', 'SmtRes'],
                'filtered_service_sheets' => ['Титул'],
                'has_smeta_ru_source_sheets' => true,
                'preserved_smeta_ru_fallback' => false,
            ],
        ],
        filename: 'smeta.xlsx',
        fileSizeBytes: 95_000,
    );

    expect(mb_strlen($preview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        ->and($preview)->toContain('"has_smeta_ru_source_sheets": true')
        ->and($preview)->toContain('"Source"')
        ->and($preview)->toContain('"SmtRes"')
        ->and($preview)->toContain('"Титул"')
        ->and($preview)->toContain('## SHEET: Смета 1 (rows=80)')
        ->and($preview)->toContain("1\tКод-1\tРабота 1")
        ->and($preview)->toContain("30\tКод-30\tРабота 30")
        ->and($preview)->toContain('[... omitted 25 middle rows ...]')
        ->and($preview)->toContain("56\tКод-56\tРабота 56")
        ->and($preview)->toContain("80\tКод-80\tРабота 80")
        ->and($preview)->not->toContain("35\tКод-35")
        ->and($preview)->toContain('## SHEET: Смета 3 (rows=10)')
        ->and($preview)->toContain('[... 1 more visible sheets listed in workbook_manifest ...]')
        ->and($preview)->not->toContain('## SHEET: Смета 4');
});

test('ScreeningPreviewBuilder сохраняет заголовки разделов, оглавление и итоги со стр. 100 из 200 внутри бюджета 32768 символов', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());

    $pages = [];
    for ($i = 1; $i <= 200; $i++) {
        if ($i <= 4) {
            $filler = str_repeat("Титульная строка {$i} строительные работы; ", 90);
            $pages[] = "[page:{$i}]\nТитульный лист {$i}\n{$filler}";
        } elseif ($i === 100) {
            $pages[] = "[page:100]\nРаздел 5. Кровля и гидроизоляция\nОглавление сметы ............. 100\nИтого по смете с НДС 22%: 9876543.21";
        } elseif ($i >= 199) {
            $filler = str_repeat("Заключительная строка {$i} примечания; ", 90);
            $pages[] = "[page:{$i}]\n{$filler}\nПодпись составителя";
        } else {
            $pages[] = "[page:{$i}]\nПозиция {$i}\tРазработка грунта экскаватором\tм3\t10\t120.00";
        }
    }

    $preview = $builder->buildFromRepresentation(
        kind: 'text',
        content: implode("\n", $pages),
        filename: 'smeta-200p.pdf',
        pageCount: 200,
    );

    expect(mb_strlen($preview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        ->and($preview)->toContain('[page:100] Раздел 5. Кровля и гидроизоляция')
        ->and($preview)->toContain('[page:100] Оглавление сметы ............. 100')
        ->and($preview)->toContain('[page:100] Итого по смете с НДС 22%: 9876543.21');
});

test('ScreeningPreviewBuilder дедуплицирует повторяющиеся подсказки, изолирует бюджеты TOC/section/totals и использует свободный запас head/tail', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());

    $pages = [];
    for ($i = 1; $i <= 200; $i++) {
        if ($i <= 4) {
            $pages[] = "[page:{$i}]\nКороткий титул {$i}";
        } elseif ($i === 100) {
            $pages[] = "[page:100]\nОглавление сметы ............. 100\nРаздел 50. Специальный раздел со стр. 100";
        } elseif ($i >= 199) {
            $pages[] = "[page:{$i}]\nКороткая концовка {$i}";
        } else {
            // Recurring identical line across 190+ pages + 150 distinct totals lines trying to crowd out page 100 TOC!
            $pages[] = "[page:{$i}]\nИтого по странице: повторяющийся колонтитул\nИтого по локальной смете №{$i} с длинным описанием строительных и монтажных работ по объекту №{$i}: {$i}000.00";
        }
    }

    $preview = $builder->buildFromRepresentation(
        kind: 'text',
        content: implode("\n", $pages),
        filename: 'crowded-totals-200p.pdf',
        pageCount: 200,
    );

    expect(mb_strlen($preview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        // Recurring line must appear once (deduplicated across pages), NOT 190 times
        ->and(substr_count($preview, 'Итого по странице: повторяющийся колонтитул'))->toBe(1)
        // Unique TOC & section on page 100 must NOT be crowded out by repeated/many totals
        ->and($preview)->toContain('[page:100] Оглавление сметы ............. 100')
        ->and($preview)->toContain('[page:100] Раздел 50. Специальный раздел со стр. 100')
        // Spare head/tail capacity must expand middle evidence beyond the old 8,192 cap
        ->and(mb_strlen($preview, 'UTF-8'))->toBeGreaterThan(12_000);

    // Also verify category budget isolation when distinct totals exceed the entire 32,768 preview budget!
    $overflowPages = [];
    for ($i = 1; $i <= 350; $i++) {
        if ($i <= 4) {
            $overflowPages[] = "[page:{$i}]\n".str_repeat("Титульная строка {$i} строительные работы; ", 80);
        } elseif ($i === 180) {
            $overflowPages[] = "[page:180]\nОглавление сметы ............. 180\nРаздел 99. Изолированный раздел";
        } elseif ($i >= 349) {
            $overflowPages[] = "[page:{$i}]\n".str_repeat("Заключительная строка {$i} примечания; ", 80);
        } else {
            $overflowPages[] = "[page:{$i}]\nИтого по локальной смете №{$i} строительно-монтажные и пусконаладочные работы по объекту №{$i}: {$i}000.00";
        }
    }
    $overflowPreview = $builder->buildFromRepresentation('text', implode("\n", $overflowPages), filename: 'overflow-totals.pdf', pageCount: 350);
    expect(mb_strlen($overflowPreview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        ->and($overflowPreview)->toContain('[page:180] Оглавление сметы ............. 180')
        ->and($overflowPreview)->toContain('[page:180] Раздел 99. Изолированный раздел');
});

test('превью сохраняет признак единственной сметы на четвёртом листе и в середине PDF', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());
    $content = '';
    for ($i = 1; $i <= 3; $i++) {
        $content .= "## SHEET: Лист {$i}\n".str_repeat("Строка справочника\t1234\n", 800);
    }
    $content .= "## SHEET: Работы\nОписание\n12\tГЭСН01-01-001\tЗемляные работы\n";
    $sheet = $builder->buildFromRepresentation(kind: 'text_grid', content: $content, filename: 'book.xlsx');
    expect($sheet)->toContain('[sheet Работы]', 'ГЭСН01-01-001')
        ->and(mb_strlen($sheet))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS);

    $pages = '';
    foreach (range(1, 10) as $page) {
        $pages .= "[page:{$page}]\n".($page === 7 ? 'ФЕР01-01-001 Земляные работы' : 'Пояснения')."\n";
    }
    expect($builder->buildFromRepresentation(kind: 'text', content: $pages, filename: 'book.pdf', pageCount: 10))
        ->toContain('[page:7] ФЕР01-01-001 Земляные работы');
});

test('седьмая страница содержит адрес, шапку, строку работ и окружающий текст даже без слова смета', function (string $intro): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());
    $pages = '';
    foreach (range(1, 13) as $page) {
        $body = $page === 7
            ? "{$intro}\n№ | Наименование | Ед. изм. | Количество | Цена\n1 | Укладка плитки | м2 | 17,50 | 1250,00\nУсловия выполнения работ"
            : str_repeat("Текст приложения\n", 640);
        $pages .= "[page:{$page}]\n{$body}\n";
    }

    $preview = $builder->buildFromRepresentation('text', $pages, filename: 'photo.jpg');
    expect($preview)->toContain('[page:7]', $intro, 'Наименование | Ед. изм.', '1 | Укладка плитки | м2 | 17,50 | 1250,00', 'Условия выполнения работ')
        ->and(mb_strlen($preview))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS);
})->with(['Пояснения', 'Локальная смета № 1', 'ГЭСН01-01-001']);

test('строка ведомости без цен в середине пятого листа получает контекст и исходный адрес', function (): void {
    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());
    $grid = '';
    foreach (range(1, 5) as $sheet) {
        $grid .= "## SHEET: Материалы {$sheet}\n";
        foreach (range(1, 100) as $row) {
            $line = match (true) {
                $sheet === 5 && $row === 49 => "№\tНаименование работ\tЕд. изм.\tОбъем",
                $sheet === 5 && $row === 50 => "1\tУкладка плитки\tм²\t17,50",
                default => str_repeat('Справочные данные ', 8),
            };
            $grid .= "[sheet:{$sheet}:row:{$row}]\n{$line}\n";
        }
    }
    $preview = $builder->buildFromRepresentation('text_grid', $grid, filename: 'scan.pdf');
    expect($preview)->toContain('[sheet:5:row:50]', "Наименование работ\tЕд. изм.", "Укладка плитки\tм²\t17,50")
        ->and(mb_strlen($preview))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS);
});

test('локальный обход не ограничен длиной превью и не сохраняет содержание в метаданные', function (): void {
    $scanner = new EstimateCandidateScanner;
    $text = '';
    foreach (range(1, 400) as $page) {
        $text .= "[page:{$page}]\r\n1 | Укладка {$page} | м² | 7,00\r\n";
    }
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $text);
    try {
        $summary = $scanner->summary($stream);
    } finally {
        fclose($stream);
    }
    $candidates = iterator_to_array($scanner->scan($text));
    expect($summary)->toBe($scanner->summary($text))
        ->and($summary['regions'])->toBe(400)
        ->and($summary['examples'])->toHaveCount(8)
        ->and(json_encode($summary, JSON_UNESCAPED_UNICODE))->not->toContain('Укладка')
        ->and($candidates[399]['address'])->toBe('page:400:line:1')
        ->and($candidates[399]['sample'])->toBe('1 | Укладка 400 | м² | 7,00')
        ->and($scanner->summary("Пояснение\nСрок 10 дней\nИтого с НДС 1250,00")['regions'])->toBe(0);

    $builder = new ScreeningPreviewBuilder(new AnalysisRepresentation, makePreviewSettings());
    $first = $builder->buildFromRepresentation('text', $text);
    $second = $builder->buildFromRepresentation('text', $text, secondOpinion: true);
    expect(preg_match('~LOCAL_SIGNALS estimate-signals/1 1-(\d+)/400~', $first, $range))->toBe(1)
        ->and($second)->toContain('LOCAL_SIGNALS estimate-signals/1 '.((int) $range[1] + 1).'-')
        ->and(mb_strlen($second))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS);
});

test('все группы сигналов помещаются в последовательные порции с сохранением позднего листа', function (): void {
    $scanner = new EstimateCandidateScanner;
    $text = '';
    foreach (range(1, 1500) as $n) {
        $text .= "## SHEET: S$n\nЛокальная смета № $n\n";
    }
    $last = 0;
    $anchors = [];
    foreach ($scanner->batches($text) as $batch) {
        preg_match_all('/^\[sheet:(\d+)\]\[line:1\] form$/m', $batch['text'], $matches);
        expect($batch['first'])->toBe($last + 1)
            ->and($batch['last'])->toBe($last + count($matches[1]))
            ->and(mb_strlen($batch['text']))->toBeLessThanOrEqual(6144);
        array_push($anchors, ...$matches[1]);
        $last = $batch['last'];
    }
    expect($anchors)->toBe(array_map('strval', range(1, 1500)))
        ->and(iterator_to_array($scanner->batches('')))->toBe([]);
});
