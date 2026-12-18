<?php

declare(strict_types=1);

namespace App\Services\Procurement\Estimate;

use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Estimate\EstimateDetailRepository;
use App\Services\Procurement\Estimate\Presentation\EstimateQuality;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class EstimateWorkbook
{
    public function __construct(private EstimateDetailRepository $details = new EstimateDetailRepository) {}

    public function build(Estimate $estimate): Spreadsheet
    {
        $this->details->loadForWorkbook($estimate);
        $book = new Spreadsheet;
        $positions = $book->getActiveSheet()->setTitle('Позиции');
        $this->row($positions, 1, ['№', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Базовая цена', 'Текущая цена', 'Базовая стоимость', 'Текущая стоимость', 'Валюта', 'Обоснование', 'Вид работ', 'Раздел (ID)', 'Код индекса', 'Индекс', 'Базовая единица', 'Множитель единицы', 'Дополнительные данные', 'Замечания', 'Строка', 'Раздел']);
        $sectionNames = $estimate->sections->pluck('title', 'id');
        $resources = null;
        $resourceRow = 1;
        $line = 1;
        foreach ($estimate->items->sortBy('row_index') as $item) {
            $number = $item->source_position_number ?? (string) $item->row_index;
            $this->row($positions, ++$line, [$number, $item->name, $item->unit, $item->quantity, $item->unit_price_base,
                $item->unit_price_curr, $item->total_price_base, $item->total_price_curr, $estimate->currency, $item->code,
                $item->workType?->title, $item->section_id, $item->index_code, $item->index_value, $item->unit_base,
                $item->unit_multiplier, $item->getAttribute('attributes'), implode("\n", EstimateQuality::lines($item)), $item->row_index, $sectionNames->get($item->section_id)], [4, 5, 6, 7, 8, 14, 16]);
            foreach ($item->resources as $resource) {
                if ($resources === null) {
                    $resources = $book->createSheet()->setTitle('Ресурсы');
                    $this->row($resources, 1, ['Строка позиции', '№ позиции', 'Вид ресурса', 'Код', 'Наименование', 'Ед. изм.', 'Количество', 'Базовая цена', 'Текущая цена', 'Код индекса', 'Индекс', 'Доставка', 'Заготовительно-складские расходы', 'Вычитаемый', 'Базовая единица', 'Множитель единицы']);
                }
                $this->row($resources, ++$resourceRow, [$item->row_index, $number, $resource->resource_type->label(), $resource->code,
                    $resource->name, $resource->unit, $resource->quantity, $resource->price_base, $resource->price_curr,
                    $resource->index_code, $resource->index_value, $resource->transport_cost, $resource->zsr_cost,
                    $resource->is_deductible ? 'Да' : 'Нет', $resource->unit_base, $resource->unit_multiplier], [7, 8, 9, 11, 12, 13, 16]);
            }
        }

        if ($estimate->sections->isNotEmpty()) {
            $sheet = $book->createSheet()->setTitle('Разделы');
            $this->row($sheet, 1, ['ID раздела', 'Родительский раздел (ID)', 'Порядок', 'Наименование']);
            foreach ($estimate->sections->sortBy('position')->values() as $index => $section) {
                $this->row($sheet, $index + 2, [$section->id, $section->parent_id, $section->position, $section->title]);
            }
        }
        if ($estimate->totals->isNotEmpty()) {
            $sheet = $book->createSheet()->setTitle('Итоги');
            $this->row($sheet, 1, ['ID', 'Родительский итог (ID)', 'Глава', 'Наименование', 'Сумма', 'Валюта', 'Ставка']);
            foreach ($estimate->totals->sortBy('position')->values() as $index => $total) {
                $this->row($sheet, $index + 2, [$total->id, $total->parent_id, $total->chapter_number, $total->label, $total->amount, $estimate->currency, $total->rate], [5, 7]);
            }
        }

        $sheet = $book->createSheet()->setTitle('Смета');
        $this->row($sheet, 1, ['Показатель', 'Значение']);
        $line = 1;
        foreach (['Смета' => $estimate->title, 'Вариант (ID)' => $estimate->id, 'Лист документа' => $estimate->source_sheet_name,
            'Сметная стоимость' => $estimate->total_amount, 'Валюта' => $estimate->currency, 'Дата документа' => $estimate->document_date?->format('d.m.Y'),
            'Метод расчёта' => $estimate->calc_method?->label(), 'Нормативная база' => $estimate->regulatory_base, 'Уровень цен' => $estimate->price_level,
            'Базовый год' => $estimate->base_year, 'Замечания' => $estimate->validation_notes, ...($estimate->passport?->all() ?? [])] as $label => $value) {
            if ($value !== null) {
                $this->row($sheet, ++$line, [$label, $value], $label === 'Сметная стоимость' ? [2] : []);
            }
        }

        foreach ($book->getAllSheets() as $tab) {
            $last = $tab->getHighestColumn();
            $tab->freezePane('A2');
            $tab->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
            foreach ($tab->getColumnIterator() as $column) {
                $tab->getColumnDimension($column->getColumnIndex())->setAutoSize(true);
            }
            $tab->calculateColumnWidths();
            foreach ($tab->getColumnDimensions() as $dimension) {
                $dimension->setAutoSize(false)->setWidth(min(72, $dimension->getWidth() + 2));
            }
            $tab->getStyle('A1:'.$last.$tab->getHighestRow())->getAlignment()->setWrapText(true);
        }

        return $book;
    }

    /**
     * @param  list<mixed>  $values
     * @param  list<int>  $numericColumns
     */
    private function row(Worksheet $sheet, int $line, array $values, array $numericColumns = []): void
    {
        foreach ($values as $index => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $column = $index + 1;
            $text = match (true) {
                $value instanceof Collection => $value->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                is_scalar($value) => (string) $value,
                default => throw new \UnexpectedValueException('Неизвестный тип значения в смете.'),
            };
            // Числа длиннее точности Excel и идентификаторы сохраняем как текст.
            $numeric = in_array($column, $numericColumns, true) && is_numeric($text) && strlen(ltrim(str_replace('.', '', $text), '-0')) <= 15;
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column).$line, $text, $numeric ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
    }
}
