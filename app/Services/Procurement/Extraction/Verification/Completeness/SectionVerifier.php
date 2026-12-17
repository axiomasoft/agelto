<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Completeness;

use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\Totals\TotalClassifier;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class SectionVerifier
{
    /**
     * Нумерация начинается заново с раздела. Подраздел сохраняет общую сумму раздела.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  VerifierConfig  $cfg
     */
    public static function verify(
        array $rows,
        int $estimateOrdinal,
        array $cfg,
        VerificationAccumulator $out,
    ): void {
        $chapter = null;
        $chapters = new ChapterTotals;
        $section = new SectionBalance('Документ', null, $estimateOrdinal);
        $sectionHadSubtotal = false;
        $subsection = null;
        $gaps = new PositionGapDetector;

        foreach ($rows as $row) {
            if ($row->rowType === RowType::SectionHeader) {
                if (! $sectionHadSubtotal) {
                    $section->reportUnclosedGaps($out);
                }

                $title = trim($row->name) !== '' ? trim($row->name) : "Раздел #{$row->rowIndex}";
                $chapter = preg_match('/^(?:глава|гл\.)\s*№?\s*(\d+)\b/iu', $title, $match) === 1 ? (int) $match[1] : null;
                $section = new SectionBalance($title, $row->rowIndex, $estimateOrdinal);
                $section->includePage($row->pageNumber);
                $sectionHadSubtotal = false;
                $subsection = null;
                $gaps = new PositionGapDetector;

                continue;
            }

            if ($row->rowType === RowType::SubsectionHeader) {
                $title = trim($row->name) !== '' ? trim($row->name) : "Подраздел #{$row->rowIndex}";
                $subsection = new SectionBalance($title, $row->rowIndex, $estimateOrdinal, subsection: true);
                $subsection->includePage($row->pageNumber);
                $section->includePage($row->pageNumber);

                continue;
            }

            if ($row->rowType === RowType::Item) {
                if (TotalClassifier::isReturnableLabel($row->name)) {
                    continue;
                }

                $missing = $gaps->detect($row, $subsection->title ?? $section->title, $out);
                $amount = EstimateBcMath::parse($row->totalPriceCurr);
                $rounded = $amount !== null ? EstimateBcMath::roundMoney($amount) : null;
                $baseOnly = $amount === null && EstimateBcMath::parse($row->totalPriceBase) !== null;

                $section->add($row, $rounded, $baseOnly, $missing);
                $subsection?->add($row, $rounded, $baseOnly, $missing);
                if ($chapter !== null) {
                    $chapters->add($chapter, $rounded, $baseOnly);
                }

                continue;
            }

            if ($row->rowType !== RowType::Subtotal || self::isComponentOrPositionSubtotal($row)) {
                continue;
            }

            $declared = EstimateBcMath::parse($row->totalPriceCurr);
            if ($declared === null) {
                continue;
            }

            // Накопительный итог ССР не закрывает главу и не заменяет её собственный подытог.
            if ($chapters->verifyRange($row, $declared, $cfg, $out)) {
                continue;
            }
            if ($section->headerRowIndex !== null && self::isEstimateLevelSubtotal($row)) {
                continue;
            }

            // Пропускаем повторный подытог. Первый подытог пустого раздела проверяем на потерю строк.
            if ($subsection === null && $sectionHadSubtotal && ! $section->hasItems()) {
                continue;
            }

            $rounded = EstimateBcMath::roundMoney($declared);
            $section->includePage($row->pageNumber);
            $subsection?->includePage($row->pageNumber);

            if ($subsection !== null && self::isSubsectionSubtotal($row, $subsection)) {
                $subsection->verifySubtotal($row, $rounded, $cfg, $out);
                $subsection = null;

                continue;
            }

            $section->verifySubtotal($row, $rounded, $cfg, $out);
            $sectionHadSubtotal = true;
            $section = new SectionBalance($section->title, $section->headerRowIndex, $estimateOrdinal);
            $subsection = null;
        }

        if (! $sectionHadSubtotal) {
            $section->reportUnclosedGaps($out);
        }
    }

    private static function isComponentOrPositionSubtotal(VerifiableRow $row): bool
    {
        $label = mb_strtolower(trim($row->name));
        $code = mb_strtolower(trim($row->code ?? ''));

        if (str_contains($label, 'по позиции') || str_contains($label, 'по расценке')) {
            return true;
        }

        if ($code !== '' && preg_match('/^(?:пр\/)?(?:812|774|мдс)/iu', $code) === 1) {
            return true;
        }

        if (in_array($label, [
            'фот',
            'итого фот',
            'итого прямые затраты',
            'прямые затраты',
            'всего прямые затраты',
            'итого пз',
            'нр',
            'сп',
        ], true)) {
            return true;
        }

        return preg_match('/^(?:итого\s+|всего\s+)?(?:нр|накладные расходы|сп|сметная прибыль|фот|фонд оплаты труда|оплата труда|озп|зпм|отм|эм|эксплуатация машин|материалы|оборудование)(?:\s|$)/iu', $label) === 1;
    }

    /** Строка-итог всей сметы (а не раздела), которую модель оставила среди строк таблицы. */
    private static function isEstimateLevelSubtotal(VerifiableRow $row): bool
    {
        $label = str_replace('ё', 'е', mb_strtolower(trim($row->name)));
        foreach (['по смете', 'по локальной смете', 'по локальному сметному расчету', 'по сметному расчету', 'по лср', 'по акту', 'по разделам', 'по объекту'] as $needle) {
            if (str_contains($label, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function isSubsectionSubtotal(VerifiableRow $row, SectionBalance $subsection): bool
    {
        if ($row->isSubtotalSubsection !== null) {
            return $row->isSubtotalSubsection;
        }

        $label = mb_strtolower($row->name);
        if (str_contains($label, 'подраздел')) {
            return true;
        }
        if (str_contains($label, 'раздел')) {
            return false;
        }

        return $subsection->hasPricedItems();
    }
}
