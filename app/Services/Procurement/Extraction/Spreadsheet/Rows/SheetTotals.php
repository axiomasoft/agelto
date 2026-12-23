<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;

final readonly class SheetTotals
{
    public function __construct(private RowClassifier $classifier) {}

    public function consume(EstimateRow $row, SheetState $state): bool
    {
        // В сводном расчёте название отдельной сметы может совпасть
        // с подписью статьи итогов («Временные здания» и др.).
        if ($row->ordinal !== null || ($row->sheet->estimateType === EstimateType::SummaryEstimate
            && ! $row->inTotalsBlock && $row->rawName !== ''
            && preg_match('/^(?:(?:ЛСР|ОСР|ЛС|ОС)\s*№?\s*)?\d+(?:[-.]\d+)+$/iuD', $row->rawCode)
            && ! preg_match('/^(?:итого|всего)\b/iu', $row->rawName))) {
            return false;
        }

        // В акте после прямых затрат той же позиции могут следовать НР, СП и полный итог.
        // Длинные подписи «... по разделу» и «... по акту» закрывают позицию как обычно.
        if ($row->sheet->estimateType === EstimateType::Act && $state->hasActiveItem()
            && ! $row->inTotalsBlock && preg_match('/^(?:всего|итого)\s+прямые\s+затраты\s*:?$/iuD', $row->label)) {
            $item = $state->activeItem();
            $total = $row->number($row->sheet->columns->total_price_curr);
            if ($total === null || $row->hasFormulaError() || isset($item['direct_costs_curr'])) {
                $state->reportAnomaly($row, 'ambiguous_direct_costs');
            } else {
                $item['direct_costs_curr'] = $total;
                $item['cost_elements'][] = [
                    'row' => $row->excelRow, 'source_location' => $row->anchor,
                    'name' => $row->title(), 'amount' => $total, 'rate' => null,
                ];
                $state->updateItem($item);
            }

            return true;
        }

        // Цена самой строки и её печатный итог могут повторяться. Владелец суммы один.
        if ($row->sheet->estimateType === EstimateType::Act && $state->hasActiveItem()
            && ! $row->inTotalsBlock && preg_match('/^(?:всего|итого)\s+по\s+позиции\s*:?$/iuD', $row->label) === 1) {
            $item = $state->activeItem();
            $total = $row->number($row->sheet->columns->total_price_curr);
            if ($total === null || $row->hasFormulaError() ||
                ($item['total_price_curr'] !== null && bccomp($item['total_price_curr'], $total, max(strlen($item['total_price_curr']), strlen($total))) !== 0)) {
                $state->reportAnomaly($row, 'ambiguous_item_total');
            } else {
                $item['total_anchor'] = $row->anchor;
                $item['total_price_curr'] ??= $total;
                $item['amount'] = $item['total_price_curr'];
                $item['is_deductible'] = $item['is_deductible'] || bccomp($total, '0', 2) < 0;
                $state->updateItem($item);
            }
            $state->closeItem();

            return true;
        }

        // Возвратные суммы справочные и не закрывают текущую позицию.
        if ($this->classifier->matchesPatternGroup($row->label, 'returnable_row')) {
            $amount = $row->totalAmount();
            $kind = 'returnable_informational';
            $totalKind = TotalKind::ReturnableInformational;
            $rate = null;
            $chapter = null;
            $sectionSubtotal = false;
        } else {
            if ($row->isSubOrdinal) {
                return false;
            }
            $summary = $row->inTotalsBlock || $this->classifier->matchesPatternGroup($row->label, 'summary');
            if (! $summary && ! $this->classifier->matchesPatternGroup($row->label, 'subtotal')) {
                return false;
            }

            $state->closeItem();
            $classified = $this->classifier->classifyTotalLabel(
                $row->title(), $row->inTotalsBlock, $row->sheet->formVariant, $row->sheet->estimateType,
            );
            $totalKind = $classified['total_kind'];
            $rate = $classified['rate'];
            $amount = $row->totalAmount();

            // Подписи без сумм и признаков итога в конце листа пропускаем.
            if ($row->inTotalsBlock
                && $amount['amount'] === null
                && $amount['formula_error'] === null
                && $totalKind === TotalKind::Other
                && ! $this->classifier->matchesPatternGroup($row->label, 'summary')
                && ! $this->classifier->matchesPatternGroup($row->label, 'subtotal')) {
                return true;
            }

            $isSubtotal = ! $summary || $classified['is_section_subtotal'];
            $chapter = $this->extractTotalChapterNumber($row->title(), $isSubtotal ? $state->currentChapterNumber : null);
            $kind = $isSubtotal ? 'subtotal' : 'summary';
            $sectionSubtotal = $classified['is_section_subtotal']
                || (! $summary && str_contains(mb_strtolower($row->label, 'UTF-8'), 'раздел'))
                || (! $summary && str_contains(mb_strtolower($row->label, 'UTF-8'), 'глав'));
        }

        if ($row->sheet->rim && ($sectionSubtotal || $totalKind === TotalKind::GrandTotal)) {
            $state->rimSummary = true;
        }
        $state->totals[] = [
            'sheet' => $row->sheet->sheetName,
            'row' => $row->excelRow,
            'source_location' => $row->anchor,
            'kind' => $kind,
            'total_kind' => $totalKind->value,
            'rate' => $rate,
            'name' => $row->title(),
            'amount' => $amount['amount'],
            'formula_error' => $amount['formula_error'],
            'section_index' => $state->currentSection,
            'chapter_number' => $chapter,
            'ks3_amounts' => $row->ks3RowAmounts,
            'is_section_subtotal' => $sectionSubtotal,
        ];

        return true;
    }

    public function section(EstimateRow $row, SheetState $state): bool
    {
        // Subsection header
        if ($row->ordinal === null && ! $row->isSubOrdinal && ($this->classifier->matchesPatternGroup($row->label, 'subsection')
            || ($row->sheet->estimateType === EstimateType::Act && $state->currentSection !== null
                && ! $row->hasNumericData() && preg_match('/^(?:демонтажные|монтажные|строительные)\s+работы$/iuD', $row->rawPosNo) === 1))) {
            $state->currentSubsection = count($state->subsections);
            $state->closeItem();
            $state->subsections[] = [
                'sheet' => $row->sheet->sheetName,
                'row' => $row->excelRow,
                'source_location' => $row->anchor,
                'parent_section_index' => $state->currentSection,
                'name' => $row->title(),
            ];

            return true;
        }

        // Section / Chapter header (dictionary-driven, checked BEFORE name continuation)
        if ($row->ordinal === null && ! $row->isSubOrdinal && $this->classifier->matchesPatternGroup($row->label, 'section')) {
            $state->currentSection = count($state->sections);
            $state->currentSubsection = null;
            $state->closeItem();
            $sectionName = $row->title();
            $chapterNum = $this->extractChapterHeaderNumber($sectionName) ?? $this->extractChapterHeaderNumber($row->label);
            $state->currentChapterNumber = $chapterNum;
            $state->sections[] = [
                'sheet' => $row->sheet->sheetName,
                'row' => $row->excelRow,
                'source_location' => $row->anchor,
                'name' => $sectionName,
                'chapter_number' => $chapterNum,
            ];

            return true;
        }

        return false;
    }

    private function extractChapterHeaderNumber(string $text): ?int
    {
        if (preg_match('/^\s*глава\s+(\d+)\b/iu', trim($text), $m) === 1) {
            $n = (int) $m[1];

            return $n >= 1 && $n <= 32_767 ? $n : null;
        }

        return null;
    }

    private function extractTotalChapterNumber(string $text, ?int $fallbackChapterNumber): ?int
    {
        if (preg_match('/\bглав[еы]?\s+(\d+)\b/iu', $text, $m) === 1) {
            $n = (int) $m[1];

            return $n >= 1 && $n <= 32_767 ? $n : null;
        }

        return $fallbackChapterNumber;
    }
}
