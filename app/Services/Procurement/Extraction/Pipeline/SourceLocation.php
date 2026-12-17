<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;

final class SourceLocation
{
    /** @return array{int, string} */
    public static function pageLine(string $location): array
    {
        if (preg_match('/^(?:page|p|стр\.?)\s*:?\s*(\d{1,9})[\s,:]+(?:line|row|строка)\s*:?\s*(\d{1,9})$/iuD', trim($location), $m) !== 1
            || (int) $m[1] < 1 || (int) $m[2] < 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $page = (int) $m[1];

        return [$page, $page.':'.(int) $m[2]];
    }
}
