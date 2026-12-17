<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Completeness;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Support\Numbers\EstimateBcMath;

final readonly class RequiredFieldsVerifier
{
    private const string SEVERE_COMPLETENESS_RATIO = '0.10';

    /** @var array<string, string> */
    private const array REQUIRED_FIELD_LABELS = [
        'source_position_number' => '№ позиции в документе',
        'code' => 'Шифр расценки',
        'name' => 'Наименование',
        'unit' => 'Ед. изм.',
        'quantity' => 'Количество',
    ];

    /** @param  list<VerifiableRow>  $rows */
    public static function verify(
        VerifiablePassport $passport,
        array $rows,
        VerificationContext $ctx,
        VerificationAccumulator $out,
    ): void {
        $isKs3 = $passport->estimateType === EstimateType::SummaryCertificate;
        if ($passport->incompleteArpsResources) {
            $out->record(new VerificationDiagnostic(
                code: 'incomplete_arps_resources',
                level: 1,
                severity: 'info',
                message: 'АРПС 1.10 содержит неполные ресурсные цены (допустимо без переспроса).',
                nonReaskable: true,
            ));
        }

        // Monotonicity of synthetic row_index (for EstimateValidator bridge).
        if ($ctx->checkRowIndexMonotonicity) {
            self::checkRowIndexMonotonicity($rows, $out);
        }

        // Completeness against rows_expected.
        $out->severeCompleteness = self::checkCompleteness($passport->rowsExpected, $rows, $out, $isKs3);

        // Required item fields (validator-origin row quality markings).
        if ($ctx->checkRequiredFields) {
            self::checkRequiredItemFields($rows, $out);
        }

        // Model-origin unreadable field markings MUST prevent a silent Valid verdict.
        self::checkModelQualityMarkings($rows, $out);
    }

    /**
     * @param  list<VerifiableRow>  $rows
     */
    private static function checkRowIndexMonotonicity(
        array $rows,
        VerificationAccumulator $out,
    ): void {
        $previousIndex = null;
        $seen = [];

        foreach ($rows as $row) {
            if (isset($seen[$row->rowIndex])) {
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $note = "дубль row_index={$row->rowIndex} после стичинга (не должен встречаться, defensive-проверка)";
                $out->record(new VerificationDiagnostic(
                    code: 'duplicate_row_index',
                    level: 2,
                    severity: 'warning',
                    message: $note,
                    rowIndex: $row->rowIndex,
                ));
                $out->addRowIssue($row->rowIndex, RowQualityReason::NumberingGap, $note);

                continue;
            }

            $seen[$row->rowIndex] = true;

            if ($previousIndex !== null && $row->rowIndex > $previousIndex + 1) {
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $note = "разрыв нумерации: row_index {$previousIndex} → {$row->rowIndex}";
                $out->record(new VerificationDiagnostic(
                    code: 'numbering_gap',
                    level: 2,
                    severity: 'warning',
                    message: $note,
                    rowIndex: $row->rowIndex,
                ));
                $out->addRowIssue($row->rowIndex, RowQualityReason::NumberingGap, $note);
            }

            $previousIndex = $row->rowIndex;
        }
    }

    /**
     * @param  list<VerifiableRow>  $rows
     */
    private static function checkCompleteness(?int $rowsExpected, array $rows, VerificationAccumulator $out, bool $allowSummaryRows = false): bool
    {
        $extracted = count(array_filter(
            $rows,
            static fn (VerifiableRow $r): bool => $r->rowType === RowType::Item
                || ($allowSummaryRows && $r->rowType === RowType::SummaryRow),
        ));
        if ($extracted === 0) {
            $out->record(new VerificationDiagnostic(
                code: 'no_item_rows',
                level: 2,
                severity: 'error',
                message: 'В смете нет ни одной позиции. Заголовки и итоги не подтверждают полноту.',
                expected: (string) max(1, $rowsExpected ?? 0),
                actual: '0',
            ));

            return true;
        }

        if ($rowsExpected === null || $rowsExpected <= 0) {
            return false;
        }

        $diff = abs($extracted - $rowsExpected);

        if ($diff === 0) {
            return false;
        }

        $ratio = EstimateBcMath::div((string) $diff, (string) $rowsExpected);
        // Потеря даже одной ожидаемой позиции существенна. Окончательный допуск
        // проверяет независимые координаты, поэтому ошибка счётчика модели не блокирует запись.
        $severe = $extracted < $rowsExpected || bccomp($ratio, self::SEVERE_COMPLETENESS_RATIO, 8) > 0;
        $note = "полнота: rows_expected={$rowsExpected}, извлечено позиций={$extracted} (расхождение {$diff})";

        $out->record(new VerificationDiagnostic(
            code: 'completeness_mismatch',
            level: 2,
            severity: $severe ? 'error' : 'warning',
            message: $note,
            expected: (string) $rowsExpected,
            actual: (string) $extracted,
            delta: (string) ($extracted - $rowsExpected),
        ),
        );

        return $severe;
    }

    /**
     * @param  list<VerifiableRow>  $rows
     */
    private static function checkRequiredItemFields(array $rows, VerificationAccumulator $out): void
    {
        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }

            $fields = [
                'source_position_number' => $row->sourcePositionNumber,
                'code' => $row->code,
                'name' => $row->name,
                'unit' => $row->unit,
                'quantity' => $row->quantity,
            ];

            foreach ($fields as $fieldName => $value) {
                if ($value !== null && trim($value) !== '') {
                    continue;
                }
                $label = self::REQUIRED_FIELD_LABELS[$fieldName];
                $out->addRowIssue(
                    $row->rowIndex,
                    RowQualityReason::RequiredFieldMissing,
                    "не заполнено обязательное поле «{$label}»",
                );
            }
        }
    }

    /**
     * Prevents false `Valid` verdicts when a non-VOR document has item rows with zero populated prices.
     *
     * @param  list<VerifiableRow>  $rows
     */
    public static function checkMissingPricesInItems(
        array $rows,
        ?EstimateType $estimateType,
        bool $isKs3,
        bool $checkRequiredFields,
        VerificationAccumulator $out,
    ): void {
        if ($estimateType === EstimateType::BillOfQuantities || $estimateType === EstimateType::DefectList) {
            return;
        }

        if ($estimateType === null && $checkRequiredFields) {
            return;
        }

        $itemRows = [];
        foreach ($rows as $row) {
            if ($row->rowType === RowType::Item) {
                $itemRows[] = $row;
            }
        }

        if ($itemRows === []) {
            return;
        }

        $hasAnyComponentCost = false;
        foreach ($itemRows as $row) {
            if (self::hasNonEmptyPrice($row->unitPriceCurr)
                || self::hasNonEmptyPrice($row->unitPriceBase)
                || self::hasNonEmptyPrice($row->totalPriceCurr)
                || self::hasNonEmptyPrice($row->totalPriceBase)
                || ($isKs3 && (
                    self::hasNonEmptyPrice($row->ks3SinceStart)
                    || self::hasNonEmptyPrice($row->ks3SinceYearStart)
                    || self::hasNonEmptyPrice($row->ks3ReportingPeriod)
                ))
            ) {
                return;
            }

            if ($estimateType === null && (
                self::hasNonEmptyPrice($row->fotCurr)
                || self::hasNonEmptyPrice($row->directCostsCurr)
                || self::hasNonEmptyPrice($row->nrAmount)
                || self::hasNonEmptyPrice($row->spAmount)
                || self::hasNonEmptyPrice($row->ozpCurr)
                || self::hasNonEmptyPrice($row->zpmCurr)
                || self::hasNonEmptyPrice($row->emCurr)
                || self::hasNonEmptyPrice($row->matCurr)
            )) {
                $hasAnyComponentCost = true;
            }
        }

        if ($estimateType === null && $hasAnyComponentCost) {
            return;
        }

        $itemCount = count($itemRows);
        $out->record(new VerificationDiagnostic(
            code: 'missing_prices',
            level: 1,
            severity: 'warning',
            message: "В документе найдено позиций: {$itemCount}, но ни у одной позиции не заполнена цена.",
            nonReaskable: true,
        ));
    }

    private static function hasNonEmptyPrice(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }

    /**
     * Фиксирует строки с модельным маркером `quality.reason = 'unreadable'` как ненадёжные (`Suspicious`),
     * чтобы документ с нечитаемыми полями никогда не получал тихий статус `Valid`.
     *
     * @param  list<VerifiableRow>  $rows
     */
    private static function checkModelQualityMarkings(
        array $rows,
        VerificationAccumulator $out,
    ): void {
        $markedRows = [];
        foreach ($rows as $row) {
            if ($row->modelQuality === null) {
                continue;
            }
            $reason = RowQualityReason::tryFrom($row->modelQuality['reason']) ?? RowQualityReason::Unreadable;
            $fields = array_values(array_filter(
                $row->modelQuality['fields'],
                static fn (string $f): bool => trim($f) !== '',
            ));
            $fieldsText = $fields !== [] ? implode(', ', $fields) : 'отдельные поля';
            $out->addRowIssue($row->rowIndex, $reason, "не удалось надёжно прочитать: {$fieldsText}");
            $out->anomalousRowIndexes[] = $row->rowIndex;
            $markedRows[] = $row->rowIndex;
        }

        if ($markedRows === []) {
            return;
        }

        $count = count($markedRows);
        $out->record(new VerificationDiagnostic(
            code: 'model_unreadable_fields',
            level: 1,
            severity: 'warning',
            message: "Модель отметила нечитаемые/сомнительные поля в {$count} строк(ах); требуется проверка.",
            nonReaskable: true,
            context: ['rows' => $markedRows],
        ));
    }
}
