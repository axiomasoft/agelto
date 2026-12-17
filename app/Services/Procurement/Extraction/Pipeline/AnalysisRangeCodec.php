<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;

final class AnalysisRangeCodec
{
    public static function restore(PayloadReader $reader): RowRange|PageRange|PositionRange
    {
        if (property_exists($reader->object, 'unit')) {
            $reader->keys(['start', 'end', 'unit']);
            if ($reader->string('unit') === 'position') {
                return new PositionRange($reader->integer('start'), $reader->integer('end'));
            }
            if ($reader->string('unit') !== 'page') {
                throw new \InvalidArgumentException('Unknown analysis range unit.');
            }

            return new PageRange($reader->integer('start'), $reader->integer('end'));
        }
        $reader->keys(['start', 'end']);

        return new RowRange($reader->integer('start'), $reader->integer('end'));
    }
}
