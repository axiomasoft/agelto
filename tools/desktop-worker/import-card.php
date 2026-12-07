<?php

declare(strict_types=1);

use Dom\HTMLDocument;

// Only parse a saved document. The HTML parser never loads its subresources.
try {
    $file = realpath($argv[1] ?? '');
    if ($file === false || ! is_file($file)) {
        throw new RuntimeException('Укажите локальный HTML-файл карточки.');
    }

    $limit = 8 * 1024 * 1024;
    $html = file_get_contents($file, length: $limit + 1);
    if ($html === false || $html === '' || strlen($html) > $limit) {
        throw new RuntimeException('Нужен непустой HTML-файл размером до 8 МиБ.');
    }

    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, mb_check_encoding($html, 'UTF-8') ? 'UTF-8' : null);
    $numbers = $document->querySelectorAll('.cardMainInfo__purchaseLink');
    if ($numbers->length !== 1 || ! preg_match('/^\s*№?\s*(\d{19})\s*$/uD', $numbers->item(0)->textContent, $match)) {
        throw new RuntimeException('В сохранённой странице отсутствует однозначный номер закупки.');
    }

    $fields = [];
    foreach ($document->querySelectorAll('section.blockInfo__section') as $section) {
        $label = '';
        $value = '';
        foreach ($section->childNodes as $child) {
            if (! $child instanceof Dom\Element) {
                continue;
            }
            $classes = preg_split('/\s+/', trim($child->getAttribute('class') ?? ''));
            if (in_array('section__title', $classes, true)) {
                $label = trim($child->textContent);
            } elseif (in_array('section__info', $classes, true)) {
                $value = trim($child->textContent);
            }
        }
        if ($label !== '' && $value !== '') {
            $fields[] = ['label' => $label, 'value' => $value];
        }
    }

    echo json_encode(['schema' => 'eis.common_info_fields.v1', 'regNumber' => $match[1], 'fields' => $fields], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
