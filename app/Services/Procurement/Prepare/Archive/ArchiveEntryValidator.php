<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Enums\Procurement\Document\ArchiveViolation;

final class ArchiveEntryValidator
{
    /**
     * @param  list<ArchiveEntry>  $entries
     * @return list<ArchiveEntry>
     */
    public function validate(array $entries, ArchiveBudget $budget, ?int $archiveSizeBytes = null): array
    {
        if ($archiveSizeBytes !== null && $archiveSizeBytes < 0) {
            throw new ArchiveValidationException('архив содержит запись с невозможным размером', ArchiveViolation::CorruptMetadata);
        }

        $totalBytes = 0;
        $knownCompressedBytes = 0;
        $hasUnknownCompressedSize = false;
        $blocks = [];
        $count = 0;
        $seen = [];
        $validated = [];

        foreach ($entries as $entry) {
            $path = ArchiveEntryPath::normalize($entry->path, $budget->maxPathLength);
            $normalized = \Normalizer::normalize($path, \Normalizer::FORM_C);
            $nfc = is_string($normalized) ? $normalized : $path;
            $normalizedKey = mb_strtolower($nfc, 'UTF-8');

            if (isset($seen[$normalizedKey])) {
                throw new ArchiveValidationException('коллидирующие пути записей архива', ArchiveViolation::UnsafePath);
            }
            $seen[$normalizedKey] = true;

            if ($entry->isEncrypted) {
                throw new ArchivePasswordProtectedException('архив содержит зашифрованную запись');
            }
            if (! in_array($entry->type, ['file', 'directory'], true)) {
                throw new ArchiveValidationException('архив содержит special entry', ArchiveViolation::SpecialEntry);
            }
            if ($entry->declaredSize < 0 || ($entry->compressedSize !== null && $entry->compressedSize < 0)) {
                throw new ArchiveValidationException('архив содержит запись с невозможным размером', ArchiveViolation::CorruptMetadata);
            }
            if (++$count > $budget->maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
            }
            if ($entry->declaredSize > $budget->maxEntryBytes) {
                throw new ArchiveValidationException('превышен лимит размера записи архива', ArchiveViolation::ResourceLimit);
            }
            $totalBytes += $entry->declaredSize;
            if ($totalBytes > $budget->maxTotalBytes) {
                throw new ArchiveValidationException('превышен суммарный размер архива', ArchiveViolation::ResourceLimit);
            }
            if ($entry->compressionBlock !== null) {
                $block = $blocks[$entry->compressionBlock] ?? ['expanded' => 0, 'packed' => null];
                if ($entry->compressedSize !== null && $block['packed'] !== null) {
                    throw new ArchiveValidationException('повторяющийся Packed Size solid-блока 7z', ArchiveViolation::CorruptMetadata);
                }
                $blocks[$entry->compressionBlock] = [
                    'expanded' => $block['expanded'] + $entry->declaredSize,
                    'packed' => $entry->compressedSize ?? $block['packed'],
                ];
            } else {
                $hasUnknownCompressedSize = $this->validateEntryRatio(entry: $entry, budget: $budget, archiveSizeBytes: $archiveSizeBytes) || $hasUnknownCompressedSize;
                $knownCompressedBytes += $entry->compressedSize ?? 0;
            }
            $validated[] = new ArchiveEntry(
                path: $path,
                declaredSize: $entry->declaredSize,
                compressedSize: $entry->compressedSize,
                isDirectory: $entry->isDirectory,
                isEncrypted: $entry->isEncrypted,
                type: $entry->type,
                compressionBlock: $entry->compressionBlock,
                rawPath: $entry->rawPath,
                entryIndex: $entry->entryIndex,
            );
        }

        foreach ($blocks as $block) {
            $packed = $block['packed'] ?? 0;
            if ($block['expanded'] > 0) {
                if ($packed === 0) {
                    throw new ArchiveValidationException('неизвестен Packed Size solid-блока 7z', ArchiveViolation::CorruptMetadata);
                }
                if ($budget->maxCompressionRatio < $block['expanded'] / $packed) {
                    throw new ArchiveValidationException('превышен коэффициент сжатия solid-блока 7z', ArchiveViolation::ResourceLimit);
                }
            }
            $knownCompressedBytes += $packed;
        }

        if ($totalBytes > 0) {
            $denominator = $hasUnknownCompressedSize
                ? $archiveSizeBytes
                : min($knownCompressedBytes, $archiveSizeBytes ?? $knownCompressedBytes);
            if ($denominator === null || $denominator <= 0 || $totalBytes / $denominator > $budget->maxCompressionRatio) {
                throw new ArchiveValidationException('превышен суммарный коэффициент сжатия архива', ArchiveViolation::ResourceLimit);
            }
        }

        return $validated;
    }

    /** Returns true when the entry uses the physical archive size as its denominator. */
    private function validateEntryRatio(ArchiveEntry $entry, ArchiveBudget $budget, ?int $archiveSizeBytes): bool
    {
        if ($entry->declaredSize === 0) {
            return false;
        }
        if ($entry->compressedSize === 0) {
            throw new ArchiveValidationException('невозможное соотношение размеров записи архива', ArchiveViolation::CorruptMetadata);
        }
        $compressed = $entry->compressedSize ?? $archiveSizeBytes;
        if ($compressed === null || $compressed === 0) {
            throw new ArchiveValidationException('неизвестен физический размер архива для записи без Packed Size', ArchiveViolation::CorruptMetadata);
        }
        if ($entry->declaredSize / $compressed > $budget->maxCompressionRatio) {
            throw new ArchiveValidationException('превышен коэффициент сжатия записи архива', ArchiveViolation::ResourceLimit);
        }

        return $entry->compressedSize === null;
    }
}
