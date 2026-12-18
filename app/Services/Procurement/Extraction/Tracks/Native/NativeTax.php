<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;

final readonly class NativeTax
{
    public static function classifyTotalKind(string $caption): TotalKind
    {
        $lower = mb_strtolower(trim($caption), 'UTF-8');

        return match (true) {
            str_contains($lower, 'с компенсац') || str_contains($lower, 'до выходного ндс') => TotalKind::SubtotalWithCompensation,
            str_contains($lower, 'компенсац') && str_contains($lower, 'ндс') => TotalKind::InputVatCompensation,
            str_contains($lower, 'без ндс') => TotalKind::SubtotalNoVat,
            self::isCompositeGrandTotalLabel($lower) => TotalKind::GrandTotal,
            str_contains($lower, 'ндс') => TotalKind::Vat,
            str_contains($lower, 'непредвиден') => TotalKind::ContingencyReserve,
            str_contains($lower, 'накладн') => TotalKind::Overhead,
            str_contains($lower, 'сметн') && str_contains($lower, 'прибыл') => TotalKind::Profit,
            str_contains($lower, 'прям') && str_contains($lower, 'затрат') => TotalKind::DirectCosts,
            str_contains($lower, 'машинист') => TotalKind::MachinistSalary,
            str_contains($lower, 'оплата труда') || str_contains($lower, 'фот') => TotalKind::Labor,
            str_contains($lower, 'машин') => TotalKind::Machines,
            str_contains($lower, 'оборудован') => TotalKind::Equipment,
            str_contains($lower, 'материал') => TotalKind::Materials,
            str_contains($lower, 'возврат') => TotalKind::ReturnableInformational,
            str_contains($lower, 'лимит') || str_contains($lower, 'временн') || str_contains($lower, 'зимн') => TotalKind::Limited,
            default => TotalKind::Additional,
        };
    }

    public static function inferTaxRegime(?string $vatRate, bool $hasUsnSignal): ?TaxRegime
    {
        if ($vatRate !== null) {
            if (NativeDecimal::bcCmpDecimal($vatRate, '22', NativeDecimal::MONEY_SCALE) === 0) {
                return TaxRegime::OsnoVat22;
            }
            if (NativeDecimal::bcCmpDecimal($vatRate, '20', NativeDecimal::MONEY_SCALE) === 0) {
                return TaxRegime::TransitionalVat20;
            }
            if (NativeDecimal::bcCmpDecimal($vatRate, '10', NativeDecimal::MONEY_SCALE) === 0) {
                return TaxRegime::ReducedVat10;
            }
            if (NativeDecimal::bcCmpDecimal($vatRate, '5', NativeDecimal::MONEY_SCALE) === 0) {
                return TaxRegime::UsnVat5;
            }
            if (NativeDecimal::bcCmpDecimal($vatRate, '7', NativeDecimal::MONEY_SCALE) === 0) {
                return TaxRegime::UsnVat7;
            }
            if (NativeDecimal::bcCmpDecimal($vatRate, '0', NativeDecimal::MONEY_SCALE) === 0) {
                return $hasUsnSignal ? TaxRegime::UsnNoVatCompensation : TaxRegime::VatExemptNoCompensation;
            }
        }

        if ($hasUsnSignal) {
            return TaxRegime::UsnNoVatCompensation;
        }

        return null;
    }

    public static function extractPercentFromText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/', $text, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/\*\s*0[.,](\d{1,2})\b/', $text, $matches) === 1) {
            return ltrim($matches[1], '0') !== '' ? (string) ((int) str_pad($matches[1], 2, '0')) : '0';
        }

        return null;
    }

    private static function isCompositeGrandTotalLabel(string $lower): bool
    {
        if (str_contains($lower, 'всего по смете')
            || str_contains($lower, 'итого по смете')
            || str_contains($lower, 'итог по смете')) {
            return true;
        }

        $hasWithVat = str_contains($lower, 'с ндс')
            || str_contains($lower, 'с учетом ндс')
            || str_contains($lower, 'с учётом ндс');

        return $hasWithVat
            && ! str_contains($lower, 'без ндс')
            && ! str_contains($lower, 'в т.ч')
            && ! str_contains($lower, 'в том числе');
    }
}
