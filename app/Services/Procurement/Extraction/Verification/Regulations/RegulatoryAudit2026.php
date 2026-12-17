<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Regulations;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Support\Numbers\EstimateBcMath;

final readonly class RegulatoryAudit2026
{
    public const string ORDER_209_210_EFFECTIVE_DATE = '2026-10-20';

    /** @var list<int> Пп. таблицы НР 812/пр (п. 27.1 в ред. 209/пр), для которых запрещены K=1.03/1.15. */
    public const array BANNED_NR_TABLE_ITEMS_209_PR = [109, 110, 112, 113];

    /** @var list<numeric-string> */
    public const array BANNED_NR_COEFFS_209_PR = ['1.03', '1.15'];

    /**
     * Неблокирующий нормативный аудит 2026 (Приказы № 209/пр и № 210/пр, `04 §5.2`, `04 §5.4` п. 5):
     * - Запрет `K = 1.03 / 1.15` на пп. 109, 110, 112, 113 таблицы НР (п. 27.1 812/пр).
     * - Диапазон ставок СП (36%–140%) при `frsn_date >= 2026-10-20`.
     *
     * @param  list<VerifiableRow>  $rows
     */
    public static function verify(
        array $rows,
        VerifiablePassport $passport,
        VerificationAccumulator $out,
    ): void {
        $frsnDate = $passport->frsnDate;
        $order209Active = $frsnDate === null || strcmp($frsnDate, self::ORDER_209_210_EFFECTIVE_DATE) >= 0;
        $order210RangeActive = $frsnDate !== null && strcmp($frsnDate, self::ORDER_209_210_EFFECTIVE_DATE) >= 0;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }

            // 209/пр п. 27.1 812/пр: ban K = 1.03 / 1.15 on NR table items 109, 110, 112, 113.
            if ($order209Active && $row->nrTableItem !== null && in_array($row->nrTableItem, self::BANNED_NR_TABLE_ITEMS_209_PR, true)) {
                $candidateCoeffs = [];
                $nrCoeff = EstimateBcMath::parse($row->nrCoeff);
                if ($nrCoeff !== null) {
                    $candidateCoeffs[] = $nrCoeff;
                }
                foreach ($row->modifiers as $mod) {
                    $modVal = EstimateBcMath::parse($mod->value);
                    if ($modVal !== null) {
                        $candidateCoeffs[] = $modVal;
                    }
                }

                foreach ($candidateCoeffs as $coeffVal) {
                    foreach (self::BANNED_NR_COEFFS_209_PR as $banned) {
                        if (bccomp($coeffVal, $banned, 4) === 0) {
                            $out->record(new VerificationDiagnostic(
                                code: 'audit_209_pr_banned_coeff',
                                level: 4,
                                severity: 'warning',
                                message: "Аудит 209/пр (п. 27.1 812/пр, row_index={$row->rowIndex}): коэффициент K={$banned} запрещён для п. {$row->nrTableItem} таблицы НР.",
                                rowIndex: $row->rowIndex,
                                actual: $coeffVal,
                                nonReaskable: true,
                                context: ['nr_table_item' => $row->nrTableItem, 'banned_coeff' => $banned],
                            ));
                            break 2;
                        }
                    }
                }
            }

            // 210/пр SP rate range check (36%..140%) conditioned on frsn_date >= 2026-10-20.
            if ($order210RangeActive && $row->spRateBase !== null) {
                $spBase = EstimateBcMath::parse($row->spRateBase);
                if ($spBase !== null && (bccomp($spBase, '36', 2) < 0 || bccomp($spBase, '140', 2) > 0)) {
                    $out->record(new VerificationDiagnostic(
                        code: 'audit_210_pr_sp_range',
                        level: 4,
                        severity: 'warning',
                        message: "Аудит 210/пр (row_index={$row->rowIndex}): ставка СП {$spBase}% выходит за допустимый диапазон 36%–140%.",
                        rowIndex: $row->rowIndex,
                        actual: $spBase,
                        nonReaskable: true,
                    ));
                }
            }
        }
    }
}
