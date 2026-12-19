<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform\Contracts;

use App\Exceptions\Procurement\Crawler\OutboundRequestDeadlineExceeded;
use App\Exceptions\Procurement\Crawler\SourceResponseLimitExceeded;
use Closure;
use Generator;
use RuntimeException;
use Throwable;

/** Raw byte records shared by platform adapters and tabular readers. The caller owns the stream. */
final class CsvRecords
{
    public const string INVALID_QUOTING = 'invalid_quoting';

    public const string UNTERMINATED_FIELD = 'unterminated_field';

    private const int READ_BYTES = 64 * 1024;

    public static function assertTime(?float $deadlineAt): void
    {
        if ($deadlineAt !== null && microtime(true) >= $deadlineAt) {
            throw OutboundRequestDeadlineExceeded::forStage(stage: 'response-body');
        }
    }

    /**
     * @param  resource  $stream
     * @param  (Closure(): void)|null  $tick
     * @param  Closure(self::INVALID_QUOTING|self::UNTERMINATED_FIELD): Throwable  $exception
     * @return Generator<int, list<string>>
     */
    public static function read(
        $stream,
        string $delimiter,
        string $enclosure,
        ?float $deadlineAt,
        int $maxFieldBytes,
        ?Closure $tick,
        Closure $exception,
    ): Generator {
        $fields = [];
        $field = '';
        $state = 'start';
        $recordStarted = false;
        $afterCr = false;
        $bytes = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, self::READ_BYTES);
            if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                throw new RuntimeException('Incomplete CSV stream read.');
            }
            $length = strlen($chunk);
            for ($index = 0; $index < $length; $index++) {
                $char = $chunk[$index];
                if (++$bytes % 8192 === 0) {
                    $tick?->__invoke();
                    self::assertTime($deadlineAt);
                }
                if (strlen($field) > $maxFieldBytes || count($fields) > 255) {
                    throw new SourceResponseLimitExceeded('CSV field or column count exceeds the configured limit.');
                }
                if ($afterCr && $char === "\n") {
                    $afterCr = false;

                    continue;
                }
                $afterCr = false;

                if ($state === 'quoted') {
                    if ($char === $enclosure) {
                        $state = 'closed';
                    } else {
                        $field .= $char;
                    }

                    continue;
                }

                if ($state === 'closed' && $char === $enclosure) {
                    $field .= $enclosure;
                    $state = 'quoted';

                    continue;
                }

                if ($char === $delimiter || $char === "\r" || $char === "\n") {
                    if ($char === $delimiter) {
                        $fields[] = $field;
                        $recordStarted = true;
                    } else {
                        $fields[] = $field;
                        yield $fields;
                        $fields = [];
                        $recordStarted = false;
                        $afterCr = $char === "\r";
                    }
                    $field = '';
                    $state = 'start';

                    continue;
                }

                if ($state === 'closed' || ($char === $enclosure && $state !== 'start')) {
                    throw $exception(self::INVALID_QUOTING);
                }

                $recordStarted = true;
                if ($char === $enclosure) {
                    $state = 'quoted';
                } else {
                    $field .= $char;
                    $state = 'plain';
                }
            }
        }

        if ($state === 'quoted') {
            throw $exception(self::UNTERMINATED_FIELD);
        }

        if ($recordStarted) {
            $fields[] = $field;
            yield $fields;
        }
    }
}
