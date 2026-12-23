<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use Closure;
use UnexpectedValueException;
use ZipArchive;

/**
 * Private, inert OOXML bytes. Never open a relationship target or use a ZIP
 * name as a filesystem path. Parts retain all sheet geometry and style data,
 * including extension attributes that the cell stream cannot represent.
 *
 * @phpstan-type Part array{name:string,first:int,count:int,size:int,sha256:string}
 */
final class XlsxXmlParts
{
    public const int CHUNK = 262144;

    /**
     * @param  (Closure(int,string):void)|XlsxCheckpoints  $sink
     * @return list<Part>
     */
    public static function capture(string $path, string $sha, Closure|XlsxCheckpoints $sink): array
    {
        $zip = new ZipArchive;
        if (str_contains($path, '://') || ! is_file($path) || filesize($path) > 67108864
            || hash_file('sha256', $path) !== $sha || $zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            throw new UnexpectedValueException('Workbook source mismatch.');
        }
        try {
            $remaining = 100663296;
            $parts = [];
            $ordinal = 0;
            if ($zip->numFiles > 10000) {
                throw new UnexpectedValueException('Workbook directory limit.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! $stat) {
                    throw new UnexpectedValueException('Unreadable workbook member.');
                }
                $name = $stat['name'];
                if (! str_starts_with($name, 'xl/') || ! preg_match('/\.(?:xml|rels)$/iD', $name)) {
                    continue;
                }
                $size = $stat['size'];
                if (isset($parts[$name]) || strlen($name) > 512 || count($parts) >= 2048
                    || preg_match('~(?:^|/)(?:\.{0,2})(?:/|$)|[\\\\:\x00-\x1F]~', $name)
                    || $size < 1 || $size > min($remaining, 25165824, 200 * max(1, $stat['comp_size']))) {
                    throw new UnexpectedValueException('Unsupported workbook member.');
                }
                $remaining -= $size;
                $member = count($parts);
                $checkpoint = $sink instanceof XlsxCheckpoints ? $sink->pending('member', $member) : null;
                $stream = $checkpoint === null ? $zip->getStream($name) : null;
                if ($stream === false) {
                    throw new UnexpectedValueException('Missing XML stream.');
                }
                $first = $ordinal;
                $hash = hash_init('sha256');
                $crc = hash_init('crc32b');
                try {
                    for ($left = $size; $left > 0; $left -= self::CHUNK) {
                        $length = min(self::CHUNK, $left);
                        if (is_resource($stream)) {
                            $data = stream_get_contents($stream, $length);
                        } else {
                            $data = $sink instanceof XlsxCheckpoints ? $sink->pending('xml', $ordinal) : null;
                        }
                        if (! is_string($data) || strlen($data) !== $length) {
                            throw new UnexpectedValueException('Short XML stream.');
                        }
                        hash_update($hash, $data);
                        hash_update($crc, $data);
                        if ($sink instanceof Closure) {
                            $sink($ordinal, $data);
                        } elseif ($checkpoint === null) {
                            $sink->stage('xml', $ordinal, $data);
                        }
                        $ordinal++;
                    }
                    if ((is_resource($stream) && fread($stream, 1) !== '') || hash_final($crc) !== sprintf('%08x', $stat['crc'])) {
                        throw new UnexpectedValueException('Corrupt XML stream.');
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $parts[$name] = ['name' => $name, 'first' => $first, 'count' => $ordinal - $first,
                    'size' => $size, 'sha256' => hash_final($hash)];
                if ($sink instanceof XlsxCheckpoints) {
                    $marker = json_encode($parts[$name], JSON_THROW_ON_ERROR);
                    if ($checkpoint !== null && $marker !== $checkpoint) {
                        throw new UnexpectedValueException('Invalid XML checkpoint.');
                    }
                    if ($checkpoint === null) {
                        $sink->stage('member', $member, $marker);
                    }
                }
            }
            if (! isset($parts['xl/workbook.xml'], $parts['xl/_rels/workbook.xml.rels'])
                || hash_file('sha256', $path) !== $sha) {
                throw new UnexpectedValueException('Incomplete workbook.');
            }

            return array_values($parts);
        } finally {
            $zip->close();
        }
    }
}
