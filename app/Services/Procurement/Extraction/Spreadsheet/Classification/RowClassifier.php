<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Classification;

use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;

final readonly class RowClassifier
{
    public function __construct(private ClassificationRules $rules) {}

    /**
     * Classifies a total row caption into one of the 19 `TotalKind` 2026 values + optional VAT/charge rate
     * using DB dictionary `estimate_total_labels` (longest-alias-first, tie-broken by `sort_order`).
     *
     * @return array{total_kind: TotalKind, is_section_subtotal: bool, rate: numeric-string|null}
     */
    public function classifyTotalLabel(
        string $label,
        bool $inTotalsBlock = false,
        ?EstimateFormVariant $formVariant = null,
        ?EstimateType $estimateType = null,
    ): array {
        $lower = mb_strtolower(trim($label), 'UTF-8');

        // «Итого с НДС», «Всего с учётом НДС», «Итого по смете с учётом НДС» — общий итог,
        // а не сам налог: иначе короткий алиас «ндс» (или «итого по смете») выигрывает у
        // формулировок, которых нет в словаре, и итог с налогом попадает в Vat/SubtotalNoVat.
        $normalizedTotal = str_replace('ё', 'е', $lower);
        if (preg_match('/(?:^|\s)(?:итого|всего)\b.*\b(?:с|включая)\s+(?:учетом\s+)?ндс\b/u', $normalizedTotal) === 1
            && preg_match('/без\s+ндс|по\s+(?:под)?раздел|по\s+глав/u', $normalizedTotal) !== 1) {
            return ['total_kind' => TotalKind::GrandTotal, 'is_section_subtotal' => false, 'rate' => null];
        }

        $entries = $this->rules->totalLabels();

        $bestKey = null;
        $bestLength = -1;
        $bestOrder = PHP_INT_MAX;

        foreach ($entries as $entry) {
            foreach ($entry['aliases'] as $alias) {
                $needle = mb_strtolower(trim($alias), 'UTF-8');
                if ($needle === '') {
                    continue;
                }
                if (str_contains($lower, $needle)) {
                    $len = mb_strlen($needle, 'UTF-8');
                    if ($len > $bestLength || ($len === $bestLength && $entry['sort_order'] < $bestOrder)) {
                        $bestKey = $entry['canonical_key'];
                        $bestLength = $len;
                        $bestOrder = $entry['sort_order'];
                    }
                }
            }
        }

        $extractedRate = CellValue::extractPercent($label);

        return match ($bestKey) {
            'grand_total' => ['total_kind' => TotalKind::GrandTotal, 'is_section_subtotal' => false, 'rate' => null],
            'subtotal_with_compensation' => ['total_kind' => TotalKind::SubtotalWithCompensation, 'is_section_subtotal' => false, 'rate' => null],
            'subtotal_no_vat' => ['total_kind' => TotalKind::SubtotalNoVat, 'is_section_subtotal' => false, 'rate' => null],
            'section_subtotal' => ['total_kind' => TotalKind::SubtotalNoVat, 'is_section_subtotal' => true, 'rate' => null],
            'input_vat_compensation' => ['total_kind' => TotalKind::InputVatCompensation, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'vat_standard_22' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '22'],
            'vat_transitional_20' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '20'],
            'vat_reduced_10' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '10'],
            'vat_usn_5' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '5'],
            'vat_usn_7' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => '7'],
            'vat' => ['total_kind' => TotalKind::Vat, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'returnable_informational' => ['total_kind' => TotalKind::ReturnableInformational, 'is_section_subtotal' => false, 'rate' => null],
            'direct_costs' => ['total_kind' => TotalKind::DirectCosts, 'is_section_subtotal' => false, 'rate' => null],
            'labor' => ['total_kind' => TotalKind::Labor, 'is_section_subtotal' => false, 'rate' => null],
            'machinist_salary' => ['total_kind' => TotalKind::MachinistSalary, 'is_section_subtotal' => false, 'rate' => null],
            'machines' => ['total_kind' => TotalKind::Machines, 'is_section_subtotal' => false, 'rate' => null],
            'materials' => ['total_kind' => TotalKind::Materials, 'is_section_subtotal' => false, 'rate' => null],
            'equipment' => ['total_kind' => TotalKind::Equipment, 'is_section_subtotal' => false, 'rate' => null],
            'overhead' => ['total_kind' => TotalKind::Overhead, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'profit' => ['total_kind' => TotalKind::Profit, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'contingency_reserve' => ['total_kind' => TotalKind::ContingencyReserve, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            'limited' => ['total_kind' => TotalKind::Limited, 'is_section_subtotal' => false, 'rate' => $extractedRate],
            default => $this->classifyFallbackTotalLabel($lower, $extractedRate, $inTotalsBlock, $formVariant, $estimateType),
        };
    }

    /**
     * @param  numeric-string|null  $extractedRate
     * @return array{total_kind: TotalKind, is_section_subtotal: bool, rate: numeric-string|null}
     */
    private function classifyFallbackTotalLabel(
        string $lower,
        ?string $extractedRate,
        bool $inTotalsBlock,
        ?EstimateFormVariant $formVariant,
        ?EstimateType $estimateType,
    ): array {
        if (str_contains($lower, 'дополн')) {
            return ['total_kind' => TotalKind::Additional, 'is_section_subtotal' => false, 'rate' => $extractedRate];
        }

        $isFinalFormContext = $inTotalsBlock
            || in_array($formVariant, [
                EstimateFormVariant::Ks2Okud0322005,
                EstimateFormVariant::Ks3Okud0322001,
                EstimateFormVariant::ObjectEstimate301,
                EstimateFormVariant::SummaryEstimate301,
            ], true)
            || in_array($estimateType, [
                EstimateType::Act,
                EstimateType::SummaryCertificate,
                EstimateType::ObjectEstimate,
                EstimateType::SummaryEstimate,
            ], true);

        $isBareGrandLabel = preg_match('/^\s*всего\s*[:.]?\s*(?:\([^)]*\))?\s*$/iu', $lower) === 1;
        $isContextualFinalTotal = ($isFinalFormContext || $isBareGrandLabel)
            && preg_match('/^\s*(?:всего|итого\s+(?:к\s+оплате|по\s+форме|по\s+документу|по\s+акту|за\s+(?:отчетный\s+)?период))\b/iu', $lower) === 1
            && preg_match('/(?:проч|дополн|справоч|возврат|часов|трудозатрат|чел\.?-?ч|раздел|подраздел|глав)/iu', $lower) !== 1;

        return [
            'total_kind' => $isContextualFinalTotal ? TotalKind::GrandTotal : TotalKind::Other,
            'is_section_subtotal' => false,
            'rate' => $isContextualFinalTotal ? null : $extractedRate,
        ];
    }

    /**
     * Classifies a sub-row resource into a canonical `ResourceType` using `estimate_resource_types` DB dictionary.
     */
    public function classifyResourceType(string $name, string $code = '', string $unit = ''): ResourceType
    {
        $haystack = mb_strtolower(trim($name.' '.$code.' '.$unit), 'UTF-8');

        if ($this->matchesPatternGroup($haystack, 'equipment_row')) {
            return ResourceType::Equipment;
        }

        $codeTrim = trim($code);
        if (str_starts_with($codeTrim, '1-100-') || str_starts_with($codeTrim, '4-100-')) {
            return ResourceType::Labor;
        }
        if (str_starts_with($codeTrim, '91.')) {
            return ResourceType::Machine;
        }
        if (preg_match('/^(?:ТЦ_|ФССЦ|ФСБЦ|0[1-9]\.|1[0-9]\.|2[0-9]\.)/u', $codeTrim) === 1) {
            return ResourceType::Material;
        }

        $bestType = null;
        $bestLength = -1;
        foreach ($this->rules->resourceTypes() as $canonicalKey => $aliases) {
            foreach ($aliases as $alias) {
                $needle = mb_strtolower(trim($alias), 'UTF-8');
                if ($needle === '') {
                    continue;
                }
                $matched = mb_strlen($needle, 'UTF-8') <= 3
                    ? preg_match('/(?:^|[\s,.;:(\[])'.preg_quote($needle, '/').'(?:$|[\s,.;:)\]])/iu', $haystack) === 1
                    : str_contains($haystack, $needle);
                if ($matched && mb_strlen($needle, 'UTF-8') > $bestLength) {
                    $bestLength = mb_strlen($needle, 'UTF-8');
                    $bestType = $canonicalKey;
                }
            }
        }

        return match ($bestType) {
            'equipment' => ResourceType::Equipment,
            'labor' => ResourceType::Labor,
            'machine' => ResourceType::Machine,
            'material' => ResourceType::Material,
            'overhead' => ResourceType::Overhead,
            default => ResourceType::Other,
        };
    }

    public function matchesPatternGroup(string $text, string $group): bool
    {
        if (trim($text) === '') {
            return false;
        }

        $patterns = $this->rules->compiledRowPatterns()[$group] ?? [];
        foreach ($patterns as $regex) {
            if (@preg_match($regex, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
