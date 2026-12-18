<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Totals;

use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Support\Numbers\EstimateBcMath;

final readonly class GrandTotalResolver
{
    /**
     * Единый авторитетный выбор итоговой суммы сметы (04 §5.3 п. 1):
     * grand_total -> subtotal_with_compensation -> subtotal_no_vat -> legacy_total -> explicit total_amount.
     * Никогда не принимает за итог НДС, прямые затраты или произвольную последнюю строку подвала.
     *
     * @param  array<array-key, mixed>  $totalsInput  `totals.footer` (дерево) или плоский список узлов `AttachedTotal`
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    public static function fromRawTotals(array $totalsInput, array $aliases, ?string $explicitTotalAmount): ?string
    {
        // В сыром дереве пропускаем нечитаемые суммы до выбора приоритетного узла.
        $nodes = array_values(array_filter(
            self::flattenRawTotalNodes($totalsInput),
            static fn (VerifiableTotal $node): bool => EstimateBcMath::parse($node->value) !== null,
        ));

        $resolvedTotalNode = ClassifiedTotals::fromNodes($nodes, $aliases)->authoritativeTotal();
        $parsed = $resolvedTotalNode !== null
            ? EstimateBcMath::parse($resolvedTotalNode->value)
            : EstimateBcMath::parse($explicitTotalAmount);

        return $parsed !== null ? EstimateBcMath::roundMoney($parsed) : null;
    }

    /**
     * @param  array<array-key, mixed>  $totalsInput
     * @return list<VerifiableTotal>
     */
    private static function flattenRawTotalNodes(array $totalsInput): array
    {
        $lines = is_array($totalsInput['footer'] ?? null) ? $totalsInput['footer'] : $totalsInput;
        $nodes = [];
        $seq = 0;

        $walk = static function (array $items, ?string $parentId) use (&$walk, &$nodes, &$seq): void {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $seq++;
                $nodeId = is_string($item['node_id'] ?? null) && $item['node_id'] !== '' ? $item['node_id'] : "raw-{$seq}";
                $resolvedParentId = array_key_exists('parent_id', $item) && (is_string($item['parent_id']) || $item['parent_id'] === null)
                    ? $item['parent_id']
                    : $parentId;
                $label = is_string($item['label'] ?? null) ? $item['label'] : '';
                $rawValue = $item['value'] ?? null;
                $value = is_float($rawValue)
                    ? EstimateBcMath::fromScalar($rawValue)
                    : (is_string($rawValue) || is_int($rawValue) ? (string) $rawValue : null);
                $rawKind = $item['kind'] ?? null;
                $kind = $rawKind instanceof TotalKind ? $rawKind : (is_string($rawKind) ? TotalKind::tryFrom($rawKind) : null);
                $rawRate = $item['rate'] ?? null;
                $rate = is_float($rawRate)
                    ? EstimateBcMath::fromScalar($rawRate)
                    : (is_string($rawRate) || is_int($rawRate) ? (string) $rawRate : null);
                $chapter = is_int($item['chapter_number'] ?? null) ? $item['chapter_number'] : null;

                $nodes[] = new VerifiableTotal(
                    nodeId: $nodeId,
                    parentId: $resolvedParentId,
                    label: $label,
                    value: $value,
                    kind: $kind,
                    rate: $rate,
                    chapterNumber: $chapter,
                );

                if (is_array($item['children'] ?? null) && $item['children'] !== []) {
                    $walk($item['children'], $nodeId);
                }
            }
        };

        $walk($lines, null);

        return $nodes;
    }
}
