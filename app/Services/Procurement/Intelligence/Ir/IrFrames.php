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

    private const string GROUPED = 'IRF2';

    private const int GROUP_SIZE = 4;

    public const int HEADER = 40;

    public const int ENTRY = 40;

    public static function recognizes(string $header): bool
    {
        return str_starts_with($header, self::MAGIC) || str_starts_with($header, self::GROUPED);
    }

    /** @param Closure(string):string $compress */
    public static function pack(DocumentIrEnvelope $ir, Closure $compress, bool $grouped = false): string
    {
        $body = $directory = '';
        $head = $ir->toArray();
        unset($head['parts']);
        // Keep the header separate. Bound random access to one group of adjacent parts.
        $parts = $grouped ? array_chunk($ir->parts, self::GROUP_SIZE) : $ir->parts;
        foreach ([-1 => $head] + $parts as $part) {
            $json = json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $frame = $compress($json);
            $directory .= pack('NN', strlen($body), strlen($frame)).hash('sha256', $frame, true);
            $body .= $frame;
        }

        $prefix = ($grouped ? self::GROUPED : self::MAGIC).pack('N', strlen($directory));

        return $prefix.self::directoryHash($prefix, $directory).$directory.$body;
    }

    private static function directoryHash(string $prefix, string $directory): string
    {
        // Keep IRF1 byte-compatible. Bind IRF2 addressing to the directory even on a range read.
        return hash('sha256', str_starts_with($prefix, self::GROUPED) ? $prefix.$directory : $directory, true);
    }

    public static function directorySize(string $header): int
    {
        if (strlen($header) !== self::HEADER) {
            throw new PayloadIntegrityException('Truncated IR header.');
        }
        $size = unpack('Nsize', substr($header, 4, 4))['size'] ?? 0;
        if (! self::recognizes($header) || ! is_int($size) || $size < self::ENTRY * 2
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
        $grouped = str_starts_with($header, self::GROUPED);
        $target = $index === null ? null : intdiv($index, $grouped ? self::GROUP_SIZE : 1) + 1;
        $directory = $read(self::HEADER, $size);
        if (strlen($directory) !== $size || ! hash_equals(substr($header, 8), self::directoryHash(substr($header, 0, 8), $directory))) {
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
            if ($target !== null && intdiv($p, self::ENTRY) !== $target) {
                continue;
            }
            $frame = $read($start, $bytes);
            if (strlen($frame) !== $bytes || ! hash_equals(substr($directory, $p + 8, 32), hash('sha256', $frame, true))) {
                throw new PayloadIntegrityException('Invalid IR frame checksum.');
            }
            $raw = $decompress($frame);
            if ($grouped && $p !== 0) {
                if (! str_starts_with($raw, '[') || ! str_ends_with($raw, ']')) {
                    throw new PayloadIntegrityException('Invalid IR group.');
                }
                if ($index !== null) {
                    $group = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($group) || ! array_is_list($group) || count($group) > self::GROUP_SIZE) {
                        throw new PayloadIntegrityException('Invalid IR group size.');
                    }
                    $item = $group[$index % self::GROUP_SIZE] ?? null;
                    $json = $item === null ? '' : json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    continue;
                }
                $raw = substr($raw, 1, -1);
            }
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
