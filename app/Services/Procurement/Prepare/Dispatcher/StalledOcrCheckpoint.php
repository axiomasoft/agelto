<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Enums\Procurement\Process\Core\StageCode;

/** The retry counter belongs to the lease checkpoint, never to the published manifest. */
final readonly class StalledOcrCheckpoint implements StageCheckpoint
{
    public const int LIMIT = 3;

    /** @var list<PrepareRange> */
    public array $pending;

    public function __construct(public PrepareOcrCheckpoint $manifest, public int $consecutive)
    {
        $this->pending = $manifest->pending;
        if ($manifest->pending === [] || $consecutive < 1 || $consecutive > self::LIMIT) {
            throw new \InvalidArgumentException('Invalid stalled OCR checkpoint.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }

    /** A terminal failed page also leaves the queue. It still prevents complete coverage. */
    public static function pagesDone(PrepareOcrCheckpoint $manifest): int
    {
        $done = $manifest->pageLimit;
        foreach ($manifest->pending as $range) {
            $done -= $range->length();
        }

        return $done;
    }

    public static function advance(PrepareOcrCheckpoint|self $before, PrepareOcrCheckpoint $after): PrepareOcrCheckpoint|self
    {
        $prior = $before instanceof self ? $before->manifest : $before;
        $delta = self::pagesDone($after) - self::pagesDone($prior);
        if ($delta < 0) {
            throw new \LogicException('OCR checkpoint lost committed pages.');
        }
        if ($delta > 0) {
            return $after;
        }

        return new self($after, $before instanceof self ? $before->consecutive + 1 : 1);
    }
}
