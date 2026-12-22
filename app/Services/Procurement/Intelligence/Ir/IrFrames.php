<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use Closure;

/**
 * One atomic BYTEA. Fixed size directory entries address independent compressed JSON
 * frames. Entry zero holds the envelope without parts. No second copy of the text.
 */
final class IrFrames
{
    public const string MAGIC = 'IRF1';

    public const int HEADER = 40;

    public const int ENTRY = 40;

    /** @param Closure(string):string $compress */
    public static function pack(DocumentIrEnvelope $ir, Closure $compress): string
    {
        $body = $directory = '';
        $head = $ir->toArray();
        unset($head['parts']);
        foreach ([-1 => $head] + $ir->parts as $part) {
            $json = json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $frame = $compress($json);
            $directory .= pack('NN', strlen($body), strlen($frame)).hash('sha256', $frame, true);
            $body .= $frame;
        }

        return self::MAGIC.pack('N', strlen($directory)).hash('sha256', $directory, true).$directory.$body;
    }

    public static function directorySize(string $header): int
    {
        $size = unpack('Nsize', substr($header, 4, 4))['size'] ?? 0;
        if (! str_starts_with($header, self::MAGIC) || ! is_int($size) || $size < self::ENTRY * 2
            || $size > 4_000_000 || $size % self::ENTRY !== 0) {
            throw new PayloadIntegrityException('Invalid IR directory length.');
        }

        return $size;
    }

    /**
     * @param  Closure(int,int):string  $read
     * @param  Closure(string):string  $decompress
     */
    public static function read(Closure $read, Closure $decompress, int $length, ?int $index = null): ?string
    {
        $header = $read(0, self::HEADER);
        $size = self::directorySize($header);
        $directory = $read(self::HEADER, $size);
        if (strlen($directory) !== $size || ! hash_equals(substr($header, 8), hash('sha256', $directory, true))) {
            throw new PayloadIntegrityException('Invalid IR directory.');
        }
        $offset = 0;
        $json = '';
        for ($p = 0; $p < $size; $p += self::ENTRY) {
            $entry = unpack('Noffset/Nlength', $directory, $p);
            $bytes = $entry['length'] ?? 0;
            $start = self::HEADER + $size + $offset;
            if (($entry['offset'] ?? null) !== $offset || ! is_int($bytes) || $bytes < 1 || $start + $bytes > $length) {
                throw new PayloadIntegrityException('Invalid IR frame boundaries.');
            }
            $offset += $bytes;
            if ($index !== null && intdiv($p, self::ENTRY) !== $index + 1) {
                continue;
            }
            $frame = $read($start, $bytes);
            if (strlen($frame) !== $bytes || ! hash_equals(substr($directory, $p + 8, 32), hash('sha256', $frame, true))) {
                throw new PayloadIntegrityException('Invalid IR frame checksum.');
            }
            $raw = $decompress($frame);
            if ($index !== null) {
                $json = $raw;
            } else {
                $json .= $p === 0 ? substr($raw, 0, -1).',"parts":[' : ($p === self::ENTRY ? '' : ',').$raw;
            }
        }
        if (self::HEADER + $size + $offset !== $length) {
            throw new PayloadIntegrityException('Unexpected bytes after IR frames.');
        }

        return $index === null ? $json.']}' : ($json === '' ? null : $json);
    }
}
