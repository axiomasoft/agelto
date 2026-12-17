<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Tax;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Support\Numbers\EstimateBcMath;

final readonly class TaxRegimeResolver
{
    /**
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     */
    public static function resolve(
        VerifiablePassport $passport,
        array $vatLines,
        ?VerifiableTotal $compensationLine,
    ): ?TaxRegime {
        if ($passport->taxRegime !== null) {
            return $passport->taxRegime;
        }

        $hasComp = $compensationLine !== null
            || ($passport->inputVatCompensationAmount !== null && bccomp(EstimateBcMath::parse($passport->inputVatCompensationAmount) ?? '0', '0', 2) > 0);

        $rate = null;
        if ($vatLines !== []) {
            $rate = self::extractVatRateFraction($vatLines[0]['node'], $vatLines[0]['category']);
        } elseif ($passport->vatRate !== null) {
            $rate = self::normalizeRateToFraction($passport->vatRate);
        }

        if ($rate !== null) {
            if (bccomp($rate, '0.05', 4) === 0) {
                return TaxRegime::UsnVat5;
            }
            if (bccomp($rate, '0.07', 4) === 0) {
                return TaxRegime::UsnVat7;
            }
            if (bccomp($rate, '0.22', 4) === 0) {
                return TaxRegime::OsnoVat22;
            }
            if (bccomp($rate, '0.20', 4) === 0) {
                return TaxRegime::TransitionalVat20;
            }
            if (bccomp($rate, '0.10', 4) === 0) {
                return TaxRegime::ReducedVat10;
            }
            if (bccomp($rate, '0.00', 4) === 0) {
                return $hasComp ? TaxRegime::UsnNoVatCompensation : TaxRegime::VatExemptNoCompensation;
            }
        }

        return $hasComp ? TaxRegime::UsnNoVatCompensation : null;
    }

    /**
     * @return numeric-string|null Decimal fraction like `'0.22'`, `'0.05'`, `'0.07'`.
     */
    public static function extractVatRateFraction(VerifiableTotal $node, string $category): ?string
    {
        if ($node->rate !== null) {
            $norm = self::normalizeRateToFraction($node->rate);
            if ($norm !== null) {
                return $norm;
            }
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $node->label, $matches) === 1) {
            return self::normalizeRateToFraction($matches[1]);
        }

        return match ($category) {
            'vat_standard_22' => '0.22',
            'vat_transitional_20' => '0.20',
            'vat_reduced_10' => '0.10',
            'vat_usn_5' => '0.05',
            'vat_usn_7' => '0.07',
            default => null,
        };
    }

    /**
     * @return numeric-string|null
     */
    public static function normalizeRateToFraction(string $raw): ?string
    {
        $parsed = EstimateBcMath::parse($raw);
        if ($parsed === null || bccomp($parsed, '0', 6) < 0) {
            return null;
        }
        // Rates >= 1 are percentages (e.g., '22', '5', '7', '10', '20'); rates in (0, 1) are already fractions ('0.22').
        if (bccomp($parsed, '1', 6) >= 0) {
            return EstimateBcMath::div($parsed, '100', 6);
        }

        return $parsed;
    }
}
