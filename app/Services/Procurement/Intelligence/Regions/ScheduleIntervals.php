<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Relative days only. No calendar date, working-day convention or contract
 * obligation is inferred from an unanchored programme of works.
 *
 * @phpstan-type Interval array{address:string,name:string,first_day:int,last_day:int,days:int}
 * @phpstan-type Schedule array{addresses:list<string>,rows:non-empty-list<Interval>}
 */
final class ScheduleIntervals
{
    public const string RECIPE = 'relative-days/1';

    /** @return list<Schedule> */
    public static function parse(DocumentIrEnvelope $ir): array
    {
        if ($ir->piiState !== PiiState::Clean || $ir->sourceExt !== 'xlsx' || ($ir->meta['gaps'] ?? null) !== []) {
            return [];
        }
        $tables = [];
        $total = 0;
        foreach ((new RegionPlanner)->plan($ir) as $region) {
            if ($region['analyzer'] !== 'schedule') {
                continue;
            }
            if (count($region['addresses']) !== 1 || ! preg_match('/^(sheet:\d+)!A(\d+):D(\d+)$/D', $region['addresses'][0], $range)) {
                return [];
            }
            $sheet = $range[1];
            $start = (int) $range[2];
            $lines = explode("\n", rtrim($region['text'], "\n"));
            if (count($lines) < 3 || count($lines) !== (int) $range[3] - $start + 1
                || ! preg_match('/^\[[^\]]+\] (?:этап|работа|наименование)\tначало,? +день\t(?:конец|окончание),? +день\tдней$/iuD', $lines[1])) {
                return [];
            }
            $rows = [];
            foreach (array_slice($lines, 2) as $i => $line) {
                $n = $start + 2 + $i;
                $address = "$sheet!A$n:D$n";
                if (++$total > 1000 || ! str_starts_with($line, "[$address] ")
                    || ! preg_match('/^\[[^\]]+\] ([^\t\\\\]{1,300})\t([1-9]\d{0,4})\t([1-9]\d{0,4})\t([1-9]\d{0,4})$/uD', $line, $m)
                    || trim($m[1]) === '' || (int) $m[3] - (int) $m[2] + 1 !== (int) $m[4]) {
                    return [];
                }
                $rows[] = ['address' => $address, 'name' => $m[1], 'first_day' => (int) $m[2], 'last_day' => (int) $m[3], 'days' => (int) $m[4]];
            }
            $tables[] = ['addresses' => $region['addresses'], 'rows' => $rows];
        }

        return $tables;
    }
}
