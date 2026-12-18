<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Legacy;

final readonly class AuthorizedRepairMerger
{
    /**
     * Merges ONLY authorized targeted estimates/sections/rows from a repair response into `$baseCanonical`.
     * Untargeted estimates and untargeted sections/rows are preserved unchanged.
     *
     * @param  array<string, mixed>  $baseCanonical
     * @param  array<string, mixed>  $repairCanonical
     * @param  array<string, mixed>  $repairPayload
     * @return array<string, mixed>
     */
    public function merge(array $baseCanonical, array $repairCanonical, array $repairPayload): array
    {
        $rawTargets = is_array($repairPayload['targets'] ?? null) ? $repairPayload['targets'] : [];
        if ($rawTargets === []) {
            return $baseCanonical;
        }

        /** @var array<int, list<array<string, mixed>>> $targetsByOrdinal */
        $targetsByOrdinal = [];
        foreach ($rawTargets as $t) {
            if (! is_array($t)) {
                continue;
            }
            $ordinal = is_int($t['estimate_ordinal'] ?? null) && $t['estimate_ordinal'] >= 1 ? $t['estimate_ordinal'] : 1;
            $targetsByOrdinal[$ordinal][] = array_filter($t, 'is_string', ARRAY_FILTER_USE_KEY);
        }

        $baseEstimates = array_values((array) ($baseCanonical['estimates'] ?? []));
        $repairEstimates = array_values((array) ($repairCanonical['estimates'] ?? []));
        $repairsByOrdinal = [];
        foreach ($repairEstimates as $estimate) {
            if (is_array($estimate) && is_int($estimate['ordinal'] ?? null)) {
                $repairsByOrdinal[$estimate['ordinal']] = $estimate;
            }
        }
        $mergedEstimates = [];

        foreach ($baseEstimates as $baseEstimate) {
            if (! is_array($baseEstimate)) {
                continue;
            }
            $ordinal = $baseEstimate['ordinal'] ?? null;
            if (! is_int($ordinal)) {
                $mergedEstimates[] = $baseEstimate;

                continue;
            }
            $ordinalTargets = $targetsByOrdinal[$ordinal] ?? [];
            if ($ordinalTargets === []) {
                // Keep untargeted estimates untouched.
                $mergedEstimates[] = $baseEstimate;

                continue;
            }

            $repairEstimate = $repairsByOrdinal[$ordinal] ?? null;
            if ($repairEstimate === null) {
                $mergedEstimates[] = $baseEstimate;

                continue;
            }

            $baseRows = array_values(array_filter((array) ($baseEstimate['rows'] ?? []), 'is_array'));
            $repairRows = array_values(array_filter((array) ($repairEstimate['rows'] ?? []), 'is_array'));

            $authorizedRowIndexes = [];
            $authorizedSectionNorms = [];
            $indexedSections = [];
            $includeRootTotals = false;

            foreach ($ordinalTargets as $target) {
                $sectionId = is_string($target['section_id'] ?? null) ? trim($target['section_id']) : '';
                $sectionIdentity = is_string($target['section_identity'] ?? null) ? trim($target['section_identity']) : '';
                $identity = null;
                if (preg_match('/^estimate:(\d+):(.+)$/sD', $sectionIdentity, $m) === 1) {
                    if ((int) $m[1] !== $ordinal) {
                        continue;
                    }
                    $identity = RepairSectionIndex::normalizeSectionKey($m[2]);
                }
                if ($identity !== null && preg_match('/^ks3:(\d+)$/D', $identity, $ks3) === 1) {
                    $index = (int) $ks3[1];
                    if (in_array($index, (array) ($target['anomalous_row_indexes'] ?? []), true)) {
                        $authorizedRowIndexes[$index] = true;
                    }

                    continue;
                }
                $rowIndexes = array_filter((array) ($target['anomalous_row_indexes'] ?? []), 'is_int');
                if ($identity !== null && preg_match('/^section:\d+:/', $identity) === 1) {
                    $indexedSections[$identity] = $rowIndexes === [] ? 0 : max($rowIndexes);
                    $authorizedSectionNorms[$identity] = true;

                    continue;
                }

                // В одной смете могут быть одновременно позиции до первого заголовка и именованные разделы.
                // Разрешение на замену целого раздела не даёт права менять строку по одному лишь номеру.
                $root = $sectionId === 'root' || $identity === 'root';
                if ($root || $identity === 'ks3:footer' || ($identity !== null && str_starts_with($identity, 'section:root:'))
                    || ($identity === null && $sectionId === '')) {
                    $includeRootTotals = $includeRootTotals || $root;
                    foreach ($rowIndexes as $rowIdx) {
                        $authorizedRowIndexes[$rowIdx] = true;
                    }
                } elseif ($identity !== null) {
                    $authorizedSectionNorms[$identity] = true;
                } elseif ($sectionId !== '') {
                    $authorizedSectionNorms[RepairSectionIndex::normalizeSectionKey($sectionId)] = true;
                }
            }

            // Build section-matched or index-matched replacements from `$repairRows`.
            // When rows carry explicit `section_title`/`section_id`, match strictly on those fields;
            // otherwise (standard v2 schema without `section_title`), track sections via `row_type === 'section_header'` (`name`).
            $hasExplicitSectionField = RepairSectionIndex::rowsCarryExplicitSectionTitle($baseRows) || RepairSectionIndex::rowsCarryExplicitSectionTitle($repairRows);
            $repairSectionKeys = RepairSectionIndex::indexedSectionKeys($repairRows, $indexedSections);
            $baseSectionKeys = RepairSectionIndex::indexedSectionKeys($baseRows, $indexedSections);
            $repairByRowIndex = [];
            $repairBySection = [];
            $activeRepairSection = '';
            foreach ($repairRows as $offset => $rRow) {
                if (is_int($rRow['row_index'] ?? null)) {
                    $repairByRowIndex[(int) $rRow['row_index']] = $rRow;
                }
                $rSection = $repairSectionKeys[$offset] ?? RepairSectionIndex::resolveRowSectionNorm($rRow, $activeRepairSection, useHeaderFallback: ! $hasExplicitSectionField);
                if ($rSection !== '') {
                    $repairBySection[$rSection][] = $rRow;
                }
            }

            $mergedRows = [];
            $replacedSections = [];
            $activeBaseSection = '';

            foreach ($baseRows as $offset => $bRow) {
                $bIdx = is_int($bRow['row_index'] ?? null) ? (int) $bRow['row_index'] : null;
                $bSectionNorm = $baseSectionKeys[$offset] ?? RepairSectionIndex::resolveRowSectionNorm($bRow, $activeBaseSection, useHeaderFallback: ! $hasExplicitSectionField);
                $inTargetedSection = $bSectionNorm !== '' && isset($authorizedSectionNorms[$bSectionNorm]);

                if ($inTargetedSection) {
                    if (! isset($replacedSections[$bSectionNorm])) {
                        $replacementSlice = $repairBySection[$bSectionNorm] ?? [];
                        if ($indexedSections === [] && $replacementSlice === [] && $repairBySection === [] && count($authorizedSectionNorms) === 1 && count($repairEstimates) === 1 && $repairRows !== []) {
                            // Repair returned a sub-slice containing only the targeted section without section_title repetition.
                            $replacementSlice = $repairRows;
                        }
                        if ($replacementSlice !== [] && (! isset($indexedSections[$bSectionNorm]) || count($replacementSlice) > 1)) {
                            $replacedSections[$bSectionNorm] = true;
                            foreach ($replacementSlice as $repRow) {
                                $mergedRows[] = $repRow;
                            }

                            continue;
                        }
                    } else {
                        // Already spliced the replacement slice for this section.
                        continue;
                    }
                    $mergedRows[] = $bRow;

                    continue;
                }

                if ($bIdx !== null && isset($authorizedRowIndexes[$bIdx]) && isset($repairByRowIndex[$bIdx])) {
                    $mergedRows[] = $repairByRowIndex[$bIdx];

                    continue;
                }

                $mergedRows[] = $bRow;
            }

            // Append any newly restored section rows if the targeted section had 0 rows in baseCanonical.
            foreach ($authorizedSectionNorms as $secNorm => $_) {
                if (! isset($indexedSections[$secNorm]) && ! isset($replacedSections[$secNorm]) && isset($repairBySection[$secNorm])) {
                    foreach ($repairBySection[$secNorm] as $repRow) {
                        $mergedRows[] = $repRow;
                    }
                }
            }

            $updatedEstimate = $baseEstimate;
            $updatedEstimate['rows'] = $mergedRows;
            if ($includeRootTotals && is_array($repairEstimate['totals'] ?? null) && $repairEstimate['totals'] !== []) {
                $updatedEstimate['totals'] = $repairEstimate['totals'];
            }
            $mergedEstimates[] = $updatedEstimate;
        }

        $baseCanonical['estimates'] = $mergedEstimates;

        return $baseCanonical;
    }
}
