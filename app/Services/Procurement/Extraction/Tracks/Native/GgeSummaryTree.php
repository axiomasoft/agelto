<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Exceptions\Procurement\Ai\NativeParseException;

final readonly class GgeSummaryTree
{
    /**
     * @param  array<int, array{kind: string, own_curr: ?string}>  $nodes
     * @param  array<int, list<int>>  $children
     * @param  list<int>  $roots
     */
    private function __construct(
        private array $nodes,
        private array $children,
        private array $roots,
    ) {}

    /** @param array<array-key, mixed> $rawItems */
    public static function fromItems(array $rawItems, string $family): self
    {
        /** @var array<int, array{kind: string, own_curr: ?string}> $summaryNodes */
        $summaryNodes = [];
        /** @var array<int, list<int>> $summaryChildren */
        $summaryChildren = [];
        /** @var list<int> $summaryRoots */
        $summaryRoots = [];
        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemKind = is_string($item['kind'] ?? null) ? strtolower($item['kind']) : 'item';
            if (! in_array($itemKind, ['summary', 'chapter', 'objectestimate', 'estimate', 'cost'], true)) {
                continue;
            }
            $seq = $item['node_seq'] ?? null;
            $depth = $item['depth'] ?? null;
            if (! is_int($seq) || ! array_key_exists('parent_seq', $item) || ! is_int($depth)) {
                throw new NativeParseException(
                    'legacy_gge_summary_without_hierarchy',
                    "Legacy GGE summary artifact ({$family}) lacks node_seq/parent_seq/depth hierarchy evidence.",
                );
            }
            $parentSeq = is_int($item['parent_seq'] ?? null) ? $item['parent_seq'] : null;
            $summaryNodes[$seq] = [
                'kind' => $itemKind,
                'own_curr' => NativeDecimal::normalizeScale(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, NativeDecimal::MONEY_SCALE),
            ];
            if ($parentSeq !== null) {
                $summaryChildren[$parentSeq][] = $seq;
            } else {
                $summaryRoots[] = $seq;
            }
        }
        foreach ($rawItems as $item) {
            if (! is_array($item) || ! is_int($item['node_seq'] ?? null)) {
                continue;
            }
            $parentSeq = is_int($item['parent_seq'] ?? null) ? $item['parent_seq'] : null;
            if ($parentSeq !== null && ! isset($summaryNodes[$parentSeq])) {
                $summaryRoots[] = $item['node_seq'];
            }
        }

        return new self($summaryNodes, $summaryChildren, $summaryRoots);
    }

    public function hasChildren(int $seq): bool
    {
        return isset($this->children[$seq]);
    }

    public function ownPrice(int $seq): ?string
    {
        return $this->nodes[$seq]['own_curr'] ?? null;
    }

    public function total(string $nonTreeCurrSum): ?string
    {
        $subtreeCurr = '0.00';
        $hasSubtreeCurr = false;
        $visitedSeqs = [];
        foreach ($this->roots as $rootSeq) {
            $subtreeVal = $this->reconcileSummarySubtreeCurr($rootSeq, $visitedSeqs);
            if ($subtreeVal !== null) {
                $subtreeCurr = NativeDecimal::bcAddDecimal($subtreeCurr, $subtreeVal, NativeDecimal::MONEY_SCALE);
                $hasSubtreeCurr = true;
            }
        }

        return $hasSubtreeCurr ? NativeDecimal::bcAddDecimal($subtreeCurr, $nonTreeCurrSum, NativeDecimal::MONEY_SCALE) : null;
    }

    /**
     * Reconciles leaf vs container prices per subtree so an unpriced container's child
     * falls back to that container's price while priced child subtrees take precedence.
     *
     * @param  array<int, true>  $visited
     */
    private function reconcileSummarySubtreeCurr(int $seq, array &$visited): ?string
    {
        if (isset($visited[$seq]) || ! isset($this->nodes[$seq])) {
            return null;
        }
        $visited[$seq] = true;
        $node = $this->nodes[$seq];
        $childSeqs = $this->children[$seq] ?? [];
        if ($childSeqs === []) {
            return $node['own_curr'];
        }

        $childSum = '0.00';
        $hasChildPrice = false;
        foreach ($childSeqs as $childSeq) {
            $childPrice = $this->reconcileSummarySubtreeCurr($childSeq, $visited);
            if ($childPrice !== null) {
                $childSum = NativeDecimal::bcAddDecimal($childSum, $childPrice, NativeDecimal::MONEY_SCALE);
                $hasChildPrice = true;
            }
        }

        return $hasChildPrice ? $childSum : $node['own_curr'];
    }
}
