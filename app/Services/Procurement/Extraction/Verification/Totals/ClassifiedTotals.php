<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Totals;

use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-type FooterComponents array{
 *     materials: numeric-string|null,
 *     machines: numeric-string|null,
 *     machinist_salary: numeric-string|null,
 *     equipment: numeric-string|null,
 *     overhead: numeric-string|null,
 *     profit: numeric-string|null,
 *     labor: numeric-string|null,
 *     direct_costs: numeric-string|null,
 *     contingency_reserve: numeric-string|null,
 *     st149_exempt_deduction: numeric-string|null,
 * }
 */
final readonly class ClassifiedTotals
{
    /**
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     * @param  FooterComponents  $components
     */
    private function __construct(
        public ?VerifiableTotal $grandTotalLine,
        public ?VerifiableTotal $subtotalWithCompLine,
        public ?VerifiableTotal $subtotalNoVatLine,
        public ?VerifiableTotal $legacyTotalLine,
        public ?VerifiableTotal $compensationLine,
        public ?VerifiableTotal $returnableLine,
        public ?VerifiableTotal $toPayLine,
        public ?VerifiableTotal $overheadNode,
        public ?VerifiableTotal $profitNode,
        public array $vatLines,
        public array $components,
    ) {}

    /**
     * @param  list<VerifiableTotal>  $totals
     * @param  array<string, list<string>>  $aliases
     */
    public static function fromNodes(array $totals, array $aliases): self
    {
        $grandTotalLine = null;
        $subtotalWithCompLine = null;
        $subtotalNoVatLine = null;
        $legacyTotalLine = null;
        $compensationLine = null;
        $returnableLine = null;
        $toPayLine = null;
        $overheadNode = null;
        $profitNode = null;
        $vatLines = [];
        $components = [
            'materials' => null,
            'machines' => null,
            'machinist_salary' => null,
            'equipment' => null,
            'overhead' => null,
            'profit' => null,
            'labor' => null,
            'direct_costs' => null,
            'contingency_reserve' => null,
            'st149_exempt_deduction' => null,
        ];

        foreach ($totals as $node) {
            $category = TotalClassifier::classify($node, $aliases);

            if ($category === 'returnable_informational') {
                $returnableLine ??= $node;

                continue;
            }

            if ($category === 'to_pay') {
                $toPayLine ??= $node;

                continue;
            }

            if ($category === 'grand_total') {
                $grandTotalLine ??= $node;
            } elseif ($category === 'subtotal_with_compensation') {
                $subtotalWithCompLine ??= $node;
            } elseif ($category === 'subtotal_no_vat') {
                $subtotalNoVatLine ??= $node;
            } elseif ($category === 'input_vat_compensation') {
                $compensationLine ??= $node;
            } elseif (in_array($category, ['vat', 'vat_standard_22', 'vat_transitional_20', 'vat_reduced_10', 'vat_usn_5', 'vat_usn_7'], true)) {
                $vatLines[] = ['node' => $node, 'category' => $category];
            } elseif ($category === 'legacy_total') {
                $legacyTotalLine ??= $node;
            } elseif (array_key_exists($category, $components)) {
                $val = EstimateBcMath::parse($node->value);
                if ($val !== null) {
                    $components[$category] = EstimateBcMath::roundMoney($val);
                }
                if ($category === 'overhead') {
                    $overheadNode ??= $node;
                } elseif ($category === 'profit') {
                    $profitNode ??= $node;
                }
            }
        }

        return new self(
            $grandTotalLine,
            $subtotalWithCompLine,
            $subtotalNoVatLine,
            $legacyTotalLine,
            $compensationLine,
            $returnableLine,
            $toPayLine,
            $overheadNode,
            $profitNode,
            $vatLines,
            $components,
        );
    }

    public function authoritativeTotal(): ?VerifiableTotal
    {
        return $this->grandTotalLine ?? $this->subtotalWithCompLine ?? $this->subtotalNoVatLine ?? $this->legacyTotalLine;
    }
}
