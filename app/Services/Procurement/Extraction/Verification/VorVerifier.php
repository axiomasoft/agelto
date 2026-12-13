<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowType;
use App\Support\Numbers\EstimateBcMath;

/** Ведомость объёмов работ. Цены запрещены во всём документе, формулы и объёмы проверяются у позиций. */
final readonly class VorVerifier
{
    /** @param  numeric-string  $tolerance */
    public function __construct(
        private QuantityFormulaEvaluator $formulaEvaluator,
        private string $tolerance,
    ) {}

    /**
     * @param  list<VerifiableRow>  $orderedRows  Строки в порядке row_index.
     * @return iterable<VerificationDiagnostic>
     */
    public function diagnostics(VerifiableEstimate $vor, array $orderedRows, ?VerifiableEstimate $lsr): iterable
    {
        if ($vor->totalAmount !== null && EstimateBcMath::parse($vor->totalAmount) !== null) {
            yield self::unexpectedPrice(
                "ВОР не должен содержать итоговую стоимость (total_amount={$vor->totalAmount}).",
                $vor->totalAmount,
            );
        }
        foreach ($vor->totals as $node) {
            if ($node->value !== null && EstimateBcMath::parse($node->value) !== null) {
                yield self::unexpectedPrice(
                    "ВОР (концевик «{$node->label}») не должен содержать стоимостную сумму ({$node->value}).",
                    $node->value,
                );
            }
        }

        $lsrRows = [];
        foreach ($lsr->rows ?? [] as $row) {
            if ($row->rowType === RowType::Item && $row->quantity !== null) {
                $lsrRows[EstimateRowName::prefix($row->name)][] = $row;
            }
        }

        $indexes = [];
        foreach ($orderedRows as $row) {
            foreach ($this->prices($row) as $price) {
                yield $price;
            }

            if ($row->rowType !== RowType::Item) {
                continue;
            }

            $quantity = EstimateBcMath::parse($row->quantity);
            $formula = $this->checkFormula($row, $quantity);
            if ($formula !== null) {
                yield $formula;
            }

            if ($quantity === null || $lsrRows === []) {
                continue;
            }
            $prefix = EstimateRowName::prefix($row->name);
            if (! isset($lsrRows[$prefix])) {
                continue;
            }

            // Вычисляем объёмы ЛСР только для названий, которые потребовались ВОР.
            $index = $indexes[$prefix] ??= new LsrQuantityIndex($lsrRows[$prefix]);
            $mismatch = $index->mismatch($row, $quantity, $this->tolerance);
            if ($mismatch !== null) {
                yield $mismatch;
            }
        }
    }

    /** @return iterable<VerificationDiagnostic> */
    private function prices(VerifiableRow $row): iterable
    {
        foreach ([
            'unitPriceBase', 'unitPriceCurr', 'totalPriceBase', 'totalPriceCurr',
            'ozpBase', 'ozpCurr', 'emBase', 'emCurr', 'zpmBase', 'zpmCurr',
            'matBase', 'matCurr', 'directCostsCurr', 'fotCurr', 'nrAmount', 'spAmount',
            'ks3SinceStart', 'ks3SinceYearStart', 'ks3ReportingPeriod',
        ] as $field) {
            $price = $row->{$field};
            if ($price !== null && EstimateBcMath::parse($price) !== null) {
                yield self::unexpectedPrice(
                    "ВОР (row_index={$row->rowIndex}) содержит ненулевое ценовое поле {$field}={$price}.",
                    $price, $row->rowIndex,
                );
            }
        }
        foreach (['equipmentTransportCost', 'equipmentZsrCost'] as $field) {
            $price = $row->{$field};
            if ($price !== null && self::hasSurcharge($price)) {
                yield self::unexpectedPrice(
                    "ВОР (row_index={$row->rowIndex}) содержит ненулевое ценовое поле {$field}={$price}.",
                    $price, $row->rowIndex,
                );
            }
        }
        foreach ($row->resources as $resource) {
            foreach (['priceBase', 'priceCurr', 'totalCurr'] as $field) {
                $price = $resource->{$field};
                if ($price !== null && EstimateBcMath::parse($price) !== null) {
                    yield self::unexpectedPrice(
                        "ВОР (row_index={$row->rowIndex}, ресурс «{$resource->name}») содержит цену {$field}={$price}.",
                        $price, $row->rowIndex,
                    );
                }
            }
            foreach (['transportCost', 'zsrCost'] as $field) {
                $price = $resource->{$field};
                if ($price !== null && self::hasSurcharge($price)) {
                    yield self::unexpectedPrice(
                        "ВОР (row_index={$row->rowIndex}, ресурс «{$resource->name}») содержит стоимость {$field}={$price}.",
                        $price, $row->rowIndex,
                    );
                }
            }
        }
    }

    /** Нулевые доплаты за перевозку и заготовительно-складские расходы допустимы. */
    private static function hasSurcharge(string $price): bool
    {
        $value = EstimateBcMath::parse($price);

        return $value !== null && bccomp($value, '0', 4) !== 0;
    }

    private static function unexpectedPrice(string $message, string $actual, ?int $rowIndex = null): VerificationDiagnostic
    {
        return new VerificationDiagnostic(
            code: 'vor_unexpected_price',
            level: 4,
            severity: 'warning',
            message: $message,
            rowIndex: $rowIndex,
            actual: $actual,
            nonReaskable: true,
        );
    }

    /** @param  numeric-string|null  $quantity */
    private function checkFormula(VerifiableRow $row, ?string $quantity): ?VerificationDiagnostic
    {
        if ($row->vorFormula === null || trim($row->vorFormula) === '') {
            return null;
        }

        $eval = $this->formulaEvaluator->evaluate($row->vorFormula);
        if (! $eval->valid || $eval->value === null) {
            return new VerificationDiagnostic(
                code: 'vor_formula_invalid',
                level: 4,
                severity: 'warning',
                message: "Некорректная формула ВОР (row_index={$row->rowIndex}): {$eval->errorMessage}",
                rowIndex: $row->rowIndex,
                nonReaskable: true,
                context: ['formula' => $row->vorFormula, 'error_code' => $eval->errorCode],
            );
        }
        if ($quantity === null) {
            return new VerificationDiagnostic(
                code: 'vor_missing_quantity',
                level: 4,
                severity: 'warning',
                message: "ВОР (row_index={$row->rowIndex}): указана формула «{$row->vorFormula}» (= {$eval->value}), но количество отсутствует.",
                rowIndex: $row->rowIndex,
                expected: $eval->value,
                nonReaskable: true,
                context: ['formula' => $row->vorFormula, 'formula_derived_quantity' => $eval->value],
            );
        }

        $rounded = EstimateBcMath::roundQuantity($quantity);
        if (EstimateBcMath::withinTolerance($eval->value, $rounded, $this->tolerance, EstimateBcMath::QUANTITY_PRECISION)) {
            return null;
        }

        return new VerificationDiagnostic(
            code: 'vor_formula_mismatch',
            level: 4,
            severity: 'warning',
            message: "Формула ВОР (row_index={$row->rowIndex}): расчёт «{$row->vorFormula}» = {$eval->value} ≠ объёму {$rounded}.",
            rowIndex: $row->rowIndex,
            expected: $eval->value,
            actual: $rounded,
            delta: EstimateBcMath::sub($rounded, $eval->value, EstimateBcMath::QUANTITY_PRECISION),
            nonReaskable: true,
            context: ['formula' => $row->vorFormula],
        );
    }
}
