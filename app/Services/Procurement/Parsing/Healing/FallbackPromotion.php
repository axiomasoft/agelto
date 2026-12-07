<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Healing;

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;

/**
 * Moves a fallback selector that matched on the live page to the front of its chain.
 *
 * Pure rule-tree rewrite: it reads drift signals (which selector was expected, which one
 * actually matched) and returns the reordered rules, or null when no chain changed.
 */
final class FallbackPromotion
{
    /**
     * @param  array<string, mixed>  $rules
     * @param  list<DriftSignal>  $driftSignals
     * @return array<string, mixed>|null
     */
    public function apply(array $rules, array $driftSignals): ?array
    {
        $changed = false;
        $current = $rules;

        foreach ($driftSignals as $signal) {
            $result = $this->promoteInTree($current, '', $signal->fieldOrSelector, $signal->expected, $signal->actual);
            if ($result['changed']) {
                /** @var array<string, mixed> $next */
                $next = $result['node'];
                $current = $next;
                $changed = true;
            }
        }

        return $changed ? $current : null;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array{node: array<array-key, mixed>, changed: bool}
     */
    private function promoteInTree(
        array $node,
        string $currentPath,
        string $targetPath,
        ?string $expected,
        ?string $actual,
    ): array {
        if ($this->isStringList($node)) {
            /** @var list<string> $node */
            $fallbackIndex = $this->resolveFallbackIndex($node, $currentPath, $targetPath, $expected, $actual);
            if ($fallbackIndex !== null && $fallbackIndex > 0 && isset($node[$fallbackIndex])) {
                $promoted = $node[$fallbackIndex];
                $reordered = [$promoted];
                foreach ($node as $idx => $item) {
                    if ($idx !== $fallbackIndex) {
                        $reordered[] = $item;
                    }
                }

                return ['node' => $reordered, 'changed' => true];
            }

            return ['node' => $node, 'changed' => false];
        }

        $changed = false;
        foreach ($node as $key => $child) {
            if (! is_array($child)) {
                continue;
            }
            $childPath = $currentPath === '' ? (string) $key : $currentPath.'.'.(string) $key;
            $result = $this->promoteInTree($child, $childPath, $targetPath, $expected, $actual);
            if ($result['changed']) {
                $node[$key] = $result['node'];
                $changed = true;
            }
        }

        return ['node' => $node, 'changed' => $changed];
    }

    /**
     * @param  list<string>  $chain
     */
    private function resolveFallbackIndex(
        array $chain,
        string $currentPath,
        string $targetPath,
        ?string $expected,
        ?string $actual,
    ): ?int {
        if (count($chain) < 2) {
            return null;
        }

        $pathMatches = $targetPath !== '' && ($currentPath === $targetPath || str_ends_with($currentPath, '.'.$targetPath));
        $expectedMatches = $expected !== null && $chain[0] === $expected;

        if ($targetPath !== '' ? ! $pathMatches : ! $expectedMatches) {
            return null;
        }

        if ($actual !== null) {
            if (ctype_digit($actual)) {
                $idx = (int) $actual;
                if ($idx > 0 && isset($chain[$idx])) {
                    return $idx;
                }
            }

            $idx = array_search($actual, $chain, true);
            if (is_int($idx) && $idx > 0) {
                return $idx;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function isStringList(array $value): bool
    {
        if ($value === [] || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }
}
