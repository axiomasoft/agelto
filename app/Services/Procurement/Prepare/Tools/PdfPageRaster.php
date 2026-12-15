<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Exceptions\Procurement\Prepare\ToolFailed;
use Closure;

/** Проверка однобайтного PGM без загрузки растра целиком в память воркера. */
final readonly class PdfPageRaster
{
    private const int HEADER_BYTES = 4096;

    private const int BUFFER_BYTES = 65_536;

    private function __construct(public bool $hasBodyInk, public ?string $blankProof) {}

    /**
     * @param  resource  $stream
     * @param  Closure(): void  $tick
     */
    public static function inspect($stream, bool $checkBody, Closure $tick): ?self
    {
        $tick();
        $header = self::header($stream);
        if ($header === null) {
            return null;
        }
        [$width, $height, $offset] = $header;
        if ($checkBody) {
            return new self(self::hasBodyInk($stream, $width, $height, $offset, $tick), null);
        }

        return new self(false, self::blankProof($stream, $width * $height, $offset, $tick));
    }

    /**
     * @param  resource  $stream
     * @return array{positive-int, positive-int, int}|null
     */
    private static function header($stream): ?array
    {
        if (! rewind($stream)) {
            return null;
        }
        $raw = fread($stream, self::HEADER_BYTES);
        if ($raw === false) {
            return null;
        }
        $offset = 0;
        $tokens = [];
        $length = strlen($raw);
        while (count($tokens) < 4 && $offset < $length) {
            while ($offset < $length && ctype_space($raw[$offset])) {
                $offset++;
            }
            if ($offset < $length && $raw[$offset] === '#') {
                $nl = strpos($raw, "\n", $offset);
                $offset = $nl === false ? $length : $nl + 1;

                continue;
            }
            $start = $offset;
            while ($offset < $length && ! ctype_space($raw[$offset])) {
                $offset++;
            }
            if ($offset > $start) {
                $tokens[] = substr($raw, $start, $offset - $start);
            }
        }
        if (count($tokens) !== 4 || $tokens[0] !== 'P5' || $offset >= $length
            || ! ctype_digit($tokens[1]) || ! ctype_digit($tokens[2]) || ! ctype_digit($tokens[3])) {
            return null;
        }

        $width = (int) $tokens[1];
        $height = (int) $tokens[2];
        $maxVal = (int) $tokens[3];
        // Ровно один пробельный байт отделяет maxval от пикселей. Первый пиксель тоже может быть пробелом.
        $offset++;
        $bytes = (fstat($stream)['size'] ?? 0) - $offset;
        if ($width < 1 || $height < 1 || $maxVal < 1 || $maxVal > 255 || $width * $height !== $bytes) {
            return null;
        }

        return [$width, $height, $offset];
    }

    /**
     * @param  resource  $stream
     * @param  Closure(): void  $tick
     */
    private static function hasBodyInk($stream, int $width, int $height, int $offset, Closure $tick): bool
    {
        if ($width < 100 || $height < 100) {
            return false;
        }
        $bands = 0;
        for ($band = 2; $band <= 7; $band++) {
            if (self::bandHasText($stream, $width, $height, $offset, $band, $tick) && ++$bands >= 4) {
                return true;
            }
            if ($bands + (7 - $band) < 4) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param  resource  $stream
     * @param  Closure(): void  $tick
     */
    private static function bandHasText($stream, int $width, int $height, int $offset, int $band, Closure $tick): bool
    {
        $margin = intdiv($width, 12);
        $lines = 0;
        $end = intdiv(($band + 1) * $height, 10);
        for ($y = intdiv($band * $height, 10); $y < $end; $y++) {
            if ($y % 64 === 0) {
                $tick();
            }
            self::seek($stream, $offset + $y * $width + $margin);
            $ink = 0;
            for ($left = $width - 2 * $margin; $left > 0; $left -= self::BUFFER_BYTES) {
                if ($left > self::BUFFER_BYTES) {
                    $tick();
                }
                $row = self::read($stream, min(self::BUFFER_BYTES, $left));
                $pixels = preg_match_all('/[\x00-\x9f]/', $row);
                if ($pixels === false) {
                    throw new ToolFailed('raster_scan_failed', reason: 'invalid_output');
                }
                $ink += $pixels;
            }
            if ($ink >= $width * .02 && $ink <= $width * .6 && ++$lines >= 3) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  resource  $stream
     * @param  Closure(): void  $tick
     */
    private static function blankProof($stream, int $count, int $offset, Closure $tick): ?string
    {
        self::seek($stream, $offset);
        $histogram = array_fill(0, 256, 0);
        $sum = 0;
        for ($left = $count; $left > 0; $left -= self::BUFFER_BYTES) {
            $tick();
            $chunk = self::read($stream, min(self::BUFFER_BYTES, $left));
            foreach (count_chars($chunk, 1) as $pixel => $frequency) {
                if (! array_key_exists($pixel, $histogram)) {
                    throw new \LogicException("Unexpected byte value {$pixel} in raster histogram.");
                }
                $histogram[$pixel] += $frequency;
                $sum += $pixel * $frequency;
            }
        }
        $mean = $sum / $count;
        if ($mean < 240.0) {
            return null;
        }

        $sqDiff = 0.0;
        $inkPixels = 0;
        foreach ($histogram as $pixel => $frequency) {
            $diff = $pixel - $mean;
            $sqDiff += $frequency * $diff * $diff;
            if (abs($diff) > 25.0) {
                $inkPixels += $frequency;
            }
        }
        $stddev = sqrt($sqDiff / $count);
        $inkRatio = $inkPixels / $count;
        if ($stddev <= 2.0 && $inkRatio <= 0.0005) {
            return sprintf('raster_blank:mean=%.1f;stddev=%.3f;ink_ratio=%.5f', $mean, $stddev, $inkRatio);
        }

        return null;
    }

    /** @param resource $stream */
    private static function seek($stream, int $offset): void
    {
        if (fseek($stream, $offset) !== 0) {
            throw new ToolFailed('raster_seek_failed', reason: 'invalid_output');
        }
    }

    /**
     * @param  resource  $stream
     * @param  positive-int  $length
     */
    private static function read($stream, int $length): string
    {
        $buffer = '';
        while (($remaining = $length - strlen($buffer)) > 0 && ! feof($stream)) {
            $chunk = fread($stream, $remaining);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }
        if (strlen($buffer) !== $length) {
            throw new ToolFailed('raster_read_failed', reason: 'invalid_output');
        }

        return $buffer;
    }
}
