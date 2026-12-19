<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Gsfx;

use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;

final class GsfxCoreReader
{
    /** @param list<ArchiveEntry> $entries */
    public static function findEntry(array $entries, string $targetLowerName): ?ArchiveEntry
    {
        $fallback = null;
        foreach ($entries as $entry) {
            if ($entry->isDirectory) {
                continue;
            }
            $normalizedPath = strtolower(str_replace('\\', '/', ltrim($entry->path, '/')));
            if ($normalizedPath === $targetLowerName) {
                return $entry;
            }
            if ($fallback === null && strtolower(basename($normalizedPath)) === $targetLowerName) {
                $fallback = $entry;
            }
        }

        return $fallback;
    }
}
