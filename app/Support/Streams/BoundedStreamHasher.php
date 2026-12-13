<?php

declare(strict_types=1);

namespace App\Support\Streams;

use Closure;
use Generator;

/**
 * Потоковое чтение, ограниченное по байтам, с опциональной записью в sink и подсчётом SHA-256.
 */
final readonly class BoundedStreamHasher
{
    /**
     * @param  resource  $source
     * @param  resource|null  $sink
     * @param  int<1, max>  $chunkSize
     * @param  (Closure(): void)|null  $onTick
     */
    public static function process(
        $source,
        int $maxBytes,
        $sink = null,
        int $chunkSize = 8192,
        bool $hash = true,
        bool $capReadLength = false,
        ?Closure $onTick = null,
    ): StreamHashResult {
        $chunks = self::chunks($source, $maxBytes, $chunkSize, $hash, $capReadLength, $onTick);
        foreach ($chunks as $chunk) {
            if ($sink !== null && fwrite($sink, $chunk) !== strlen($chunk)) {
                throw new BoundedStreamException(BoundedStreamException::REASON_WRITE, 'Bounded stream write failed.');
            }
        }

        return $chunks->getReturn();
    }

    /**
     * Порции выдаются после проверки лимита. Итог доступен только при полном чтении до EOF.
     * Поток принадлежит вызывающему коду.
     *
     * @param  resource  $source
     * @param  int<1, max>  $chunkSize
     * @param  (Closure(): void)|null  $onTick
     * @return Generator<int, non-empty-string, void, StreamHashResult>
     */
    public static function chunks(
        $source,
        int $maxBytes,
        int $chunkSize,
        bool $hash = true,
        bool $capReadLength = false,
        ?Closure $onTick = null,
    ): Generator {
        $context = $hash ? hash_init('sha256') : null;
        $bytes = 0;

        while (! feof($source)) {
            $onTick?->__invoke();

            $readLength = $capReadLength
                ? max(1, min($chunkSize, $maxBytes - $bytes + 1))
                : $chunkSize;

            $chunk = fread($source, $readLength);
            if ($chunk === false || ($chunk === '' && ! feof($source))) {
                throw new BoundedStreamException(BoundedStreamException::REASON_READ, 'Bounded stream read failed.');
            }
            if ($chunk === '') {
                break;
            }

            $bytes += strlen($chunk);
            if ($bytes > $maxBytes) {
                throw new BoundedStreamException(BoundedStreamException::REASON_OVERFLOW, 'Bounded stream exceeded byte ceiling.');
            }

            if ($context !== null) {
                hash_update($context, $chunk);
            }

            yield $chunk;
        }

        return new StreamHashResult(
            sha256: $context !== null ? hash_final($context) : '',
            bytes: $bytes,
        );
    }
}
