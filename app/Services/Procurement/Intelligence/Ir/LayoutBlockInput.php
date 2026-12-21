<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use InvalidArgumentException;

/**
 * Входной DTO для OCR/визуальных/встроенных блоков страницы `parts[kind="layout"]` (IR0.1, S12 §2).
 *
 * Отдельный image-extractor из DOCX/XLSX не входит в IR0.1; вызывающий код передаёт уже
 * распознанные блоки (например, из OCR/VLM-стадии Prepare или тестов).
 */
final readonly class LayoutBlockInput
{
    /** @var list<array<string, mixed>> */
    public array $blocks;

    /**
     * @param  list<array{type: string, bbox?: array{0: float|int, 1: float|int, 2: float|int, 3: float|int}, text?: string, cells?: list<list<string>>, ocr_conf?: float|null}>  $blocks
     */
    public function __construct(
        public int $page,
        array $blocks,
        public ?int $width = null,
        public ?int $height = null,
        public int $rotationDeg = 0,
        public ?string $title = null,
    ) {
        if ($page < 1) {
            throw new InvalidArgumentException('Номер страницы layout-блока должен быть >= 1.');
        }

        $normalized = [];
        foreach ($blocks as $block) {
            $type = trim($block['type']);
            if (! in_array($type, ['text', 'table', 'image_card'], true)) {
                throw new InvalidArgumentException("Недопустимый тип layout-блока: '{$type}'. Ожидается text|table|image_card.");
            }

            $entry = ['type' => $type];
            if (isset($block['bbox'])) {
                $entry['bbox'] = [
                    $block['bbox'][0],
                    $block['bbox'][1],
                    $block['bbox'][2],
                    $block['bbox'][3],
                ];
            }
            if (array_key_exists('text', $block)) {
                $entry['text'] = $block['text'];
            }
            if (array_key_exists('cells', $block)) {
                $entry['cells'] = $block['cells'];
            }
            if (array_key_exists('ocr_conf', $block)) {
                $entry['ocr_conf'] = $block['ocr_conf'];
            }

            $normalized[] = $entry;
        }

        $this->blocks = $normalized;
    }
}
