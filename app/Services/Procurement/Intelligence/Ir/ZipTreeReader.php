<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Repositories\Procurement\Document\Storage\ArchiveInventory;

/**
 * Replay only the tree below an already authorised source version.
 * A child SHA alone is never authority to read another version's inventory.
 */
final readonly class ZipTreeReader
{
    public function __construct(private CurrentDocumentIr $current) {}

    /** @return array{coverage:string,parts:list<array<string,mixed>>,gaps:list<array{address:string,reason:string}>}|null */
    public function read(int $version, string $sha): ?array
    {
        $ir = $this->current->read($version, $sha);
        if (($ir?->meta['representation'] ?? null) !== ZipDocumentIr::REPRESENTATION) {
            return null;
        }
        $parts = $gaps = $seen = [];
        $children = 64;
        $this->append($version, $ir, '', 1, $parts, $gaps, $seen, $children);

        return ['coverage' => $gaps === [] ? 'complete' : 'partial', 'parts' => $parts, 'gaps' => $gaps];
    }

    /**
     * @param  list<array<string,mixed>>  $parts
     * @param  list<array{address:string,reason:string}>  $gaps
     * @param  array<string,string>  $seen
     */
    private function append(int $version, DocumentIrEnvelope $ir, string $prefix, int $depth,
        array &$parts, array &$gaps, array &$seen, int &$children): void
    {
        $inventory = ZipDocumentIr::inventory($ir);
        foreach ($inventory['gaps'] as $gap) {
            if (! str_contains($gap['address'], '/')) {
                $gaps[] = ['address' => $prefix.$gap['address'], 'reason' => $gap['reason']];
            }
        }
        foreach ($inventory['parts'] as $index => $part) {
            if (! is_string($part['address'] ?? null) || count($parts) >= 10000) {
                $gaps[] = ['address' => $prefix.'member:'.($index + 1), 'reason' => 'resource_limit'];

                return;
            }
            // Standalone offline inventories can be flattened. During live
            // replay only a separately authorised child can expose its rows.
            if (str_contains($part['address'], '/')) {
                continue;
            }
            $ordinal = (int) substr($part['address'], strlen('member:'));
            $address = $prefix.$part['address'];
            $part['address'] = $address;
            if (is_int($part['depth'] ?? null)) {
                $part['depth'] += $depth - 1;
            }
            $sha = $part['sha256'] ?? null;
            if (is_string($sha)) {
                if (isset($seen[$sha]) && in_array($part['status'], ['read', 'duplicate'], true)) {
                    $part['status'] = 'duplicate';
                    $part['same_as'] = $seen[$sha];
                }
                $seen[$sha] ??= $address;
            }
            $parts[] = $part;
            if (($part['status'] ?? null) !== 'nested' || ! is_string($sha)) {
                continue;
            }
            if ($depth >= 8 || $children-- <= 0) {
                $gaps[] = ['address' => $address, 'reason' => 'resource_limit'];

                continue;
            }
            $child = ArchiveInventory::nestedVersion($version, $ordinal, $sha);
            $nested = $child === null ? null : $this->current->read($child, $sha);
            if ($child === null || $nested === null || ($nested->meta['representation'] ?? null) !== ZipDocumentIr::REPRESENTATION) {
                $gaps[] = ['address' => $address, 'reason' => 'nested_inventory_unavailable'];

                continue;
            }
            $this->append($child, $nested, $address.'/', $depth + 1, $parts, $gaps, $seen, $children);
        }
    }
}
