<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

final readonly class PreviewBudget
{
    /**
     * Reserves bounded preview budget per sheet so a giant Sheet A can never push Sheet B
     * out of the preview window.
     *
     * @param  list<list<string>>  $sectionsLines
     */
    public function assemble(string $prefix, array $sectionsLines, int $limit): string
    {
        if ($sectionsLines === []) {
            return $this->boundToCharLimit($prefix, '', $limit);
        }

        $sectionCount = count($sectionsLines);
        $joinedSections = array_map(static fn (array $lines): string => implode("\n", $lines), $sectionsLines);
        $fullBody = implode("\n\n", $joinedSections);
        if (mb_strlen($prefix.$fullBody, 'UTF-8') <= $limit) {
            return $prefix.$fullBody;
        }

        $prefixLen = mb_strlen($prefix, 'UTF-8');
        $separatorBudget = max(0, ($sectionCount - 1) * 2);
        $bodyBudget = max(128, $limit - $prefixLen - $separatorBudget);

        // Two-pass water-filling allocation: small sheets keep full text, remaining budget splits evenly across large sheets.
        $lengths = array_map(static fn (string $s): int => mb_strlen($s, 'UTF-8'), $joinedSections);
        $allocations = array_fill(0, $sectionCount, 0);
        $remainingBudget = $bodyBudget;
        $remainingIndices = array_keys($joinedSections);

        while ($remainingIndices !== []) {
            $share = max(64, intdiv($remainingBudget, count($remainingIndices)));
            $shrunk = false;
            $nextIndices = [];
            foreach ($remainingIndices as $idx) {
                $length = $lengths[$idx] ?? throw new \LogicException('Missing section length.');
                if ($length <= $share) {
                    $allocations[$idx] = $length;
                    $remainingBudget -= $length;
                    $shrunk = true;
                } else {
                    $nextIndices[] = $idx;
                }
            }
            if (! $shrunk) {
                $evenShare = max(64, intdiv(max(0, $remainingBudget), count($remainingIndices)));
                foreach ($remainingIndices as $idx) {
                    $allocations[$idx] = $evenShare;
                }
                break;
            }
            $remainingIndices = $nextIndices;
        }

        $boundedSections = [];
        foreach ($sectionsLines as $idx => $lines) {
            $budget = max(64, $allocations[$idx] ?? throw new \LogicException('Missing section allocation.'));
            $full = $joinedSections[$idx] ?? throw new \LogicException('Missing joined section.');
            if (mb_strlen($full, 'UTF-8') <= $budget) {
                $boundedSections[] = $full;

                continue;
            }

            $boundedSections[] = $this->boundSingleSheetLines($lines, $budget);
        }

        return $this->boundToCharLimit($prefix, implode("\n\n", $boundedSections), $limit);
    }

    /**
     * @param  list<string>  $lines
     */
    private function boundSingleSheetLines(array $lines, int $budget): string
    {
        if ($lines === []) {
            return '';
        }

        $header = $lines[0];
        $headerLen = mb_strlen($header, 'UTF-8');
        if ($headerLen >= $budget) {
            return mb_substr($header, 0, $budget, 'UTF-8');
        }

        $remainingLines = array_slice($lines, 1);
        if ($remainingLines === []) {
            return $header;
        }

        $marker = '... [sheet rows truncated to per-sheet budget] ...';
        $markerCost = mb_strlen($marker, 'UTF-8') + 2;
        $avail = $budget - $headerLen - 1;

        if ($avail <= $markerCost) {
            $body = implode("\n", $remainingLines);

            return $header."\n".mb_substr($body, 0, max(1, $avail), 'UTF-8');
        }

        // Take head rows and tail rows evenly inside the per-sheet budget
        $headLines = [];
        $tailLines = [];
        $headBudget = intdiv($avail - $markerCost, 2);
        $tailBudget = $avail - $markerCost - $headBudget;

        $usedHead = 0;
        $leftIdx = 0;
        $rightIdx = count($remainingLines) - 1;
        while ($leftIdx <= $rightIdx) {
            $line = $remainingLines[$leftIdx] ?? throw new \LogicException('Missing head line.');
            $cost = mb_strlen($line, 'UTF-8') + ($headLines === [] ? 0 : 1);
            if ($usedHead + $cost > $headBudget) {
                if ($headLines === [] && $headBudget > 16) {
                    $headLines[] = mb_substr($line, 0, $headBudget, 'UTF-8');
                    $leftIdx++;
                }
                break;
            }
            $headLines[] = $line;
            $usedHead += $cost;
            $leftIdx++;
        }

        $usedTail = 0;
        while ($rightIdx >= $leftIdx) {
            $line = $remainingLines[$rightIdx] ?? throw new \LogicException('Missing tail line.');
            $cost = mb_strlen($line, 'UTF-8') + ($tailLines === [] ? 0 : 1);
            if ($usedTail + $cost > $tailBudget) {
                break;
            }
            array_unshift($tailLines, $line);
            $usedTail += $cost;
            $rightIdx--;
        }

        $result = [$header, ...$headLines];
        if ($leftIdx <= $rightIdx) {
            $result[] = $marker;
        }
        foreach ($tailLines as $tl) {
            $result[] = $tl;
        }

        return implode("\n", $result);
    }

    private function boundToCharLimit(string $prefix, string $body, int $limit): string
    {
        $full = $prefix.$body;
        if (mb_strlen($full, 'UTF-8') <= $limit) {
            return $full;
        }

        $prefixLen = mb_strlen($prefix, 'UTF-8');
        if ($prefixLen >= $limit - 64) {
            return mb_substr($full, 0, $limit, 'UTF-8');
        }

        $budget = $limit - $prefixLen;
        $marker = "\n... [truncated] ...\n";
        $markerLen = mb_strlen($marker, 'UTF-8');
        $half = max(1, intdiv($budget - $markerLen, 2));

        return $prefix
            .mb_substr($body, 0, $half, 'UTF-8')
            .$marker
            .mb_substr($body, -$half, null, 'UTF-8');
    }
}
