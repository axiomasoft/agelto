<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Totals;

use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Verification\Tax\TaxRegimeResolver;

final readonly class TotalClassifier
{
    /**
     * @param  array<string, list<string>>  $aliases
     */
    public static function classify(VerifiableTotal $node, array $aliases): string
    {
        $label = mb_strtolower(trim($node->label));

        // Explicit TotalKind takes priority (except legacy Total, which is further disambiguated by label).
        if ($node->kind !== null && $node->kind !== TotalKind::Total && $node->kind !== TotalKind::Other && $node->kind !== TotalKind::Additional) {
            if ($node->kind === TotalKind::Vat) {
                return self::classifyVatSubcategory($node, $label);
            }

            return $node->kind->value;
        }

        if (str_contains($label, 'к оплате')) {
            return 'to_pay';
        }

        if (preg_match('/ст\.?\s*149/u', $label) === 1) {
            return 'st149_exempt_deduction';
        }

        // Match specific subtotal_no_vat labels («Итого без НДС», «Итого по смете без НДС») BEFORE generic «ндс»!
        $priorityOrder = [
            'returnable_informational',
            'input_vat_compensation',
            'subtotal_with_compensation',
            'grand_total',
            'section_subtotal',
            'direct_costs',
            'overhead',
            'profit',
            'machinist_salary',
            'labor',
            'machines',
            'materials',
            'equipment',
            'contingency_reserve',
            'limited',
            'subtotal_no_vat',
            'vat_standard_22',
            'vat_transitional_20',
            'vat_reduced_10',
            'vat_usn_5',
            'vat_usn_7',
            'vat',
        ];

        foreach ($priorityOrder as $key) {
            foreach ($aliases[$key] ?? [] as $alias) {
                $needle = mb_strtolower(trim($alias));
                if ($needle !== '' && str_contains($label, $needle)) {
                    return $key;
                }
            }
        }

        if ($node->kind === TotalKind::Total || in_array($label, ['итого', 'всего'], true)) {
            return 'legacy_total';
        }

        return 'other';
    }

    private static function classifyVatSubcategory(VerifiableTotal $node, string $label): string
    {
        $rate = TaxRegimeResolver::extractVatRateFraction($node, 'vat');
        if ($rate !== null) {
            return match (true) {
                bccomp($rate, '0.22', 4) === 0 => 'vat_standard_22',
                bccomp($rate, '0.20', 4) === 0 => 'vat_transitional_20',
                bccomp($rate, '0.10', 4) === 0 => 'vat_reduced_10',
                bccomp($rate, '0.05', 4) === 0 => 'vat_usn_5',
                bccomp($rate, '0.07', 4) === 0 => 'vat_usn_7',
                default => 'vat',
            };
        }

        if (str_contains($label, '22%')) {
            return 'vat_standard_22';
        }
        if (str_contains($label, '20%')) {
            return 'vat_transitional_20';
        }
        if (str_contains($label, '10%')) {
            return 'vat_reduced_10';
        }
        if (str_contains($label, '5%')) {
            return 'vat_usn_5';
        }
        if (str_contains($label, '7%')) {
            return 'vat_usn_7';
        }

        return 'vat';
    }

    public static function isReturnableLabel(string $label): bool
    {
        $lower = mb_strtolower($label);

        return str_contains($lower, 'возвратн') || str_contains($lower, 'возврат материал');
    }
}
