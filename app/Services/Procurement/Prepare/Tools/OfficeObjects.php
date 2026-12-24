<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use UnexpectedValueException;
use ZipArchive;

/**
 * Keep ZIP indices, sizes, CRC, digest and outcome. Never retain filenames,
 * resolve relationships, execute content or give it a filesystem path.
 *
 * @phpstan-type Entry array{int,string,int,int,?string,string}
 */
final class OfficeObjects
{
    private const string TYPES = 'media|pictures|embeddings|externallinks|vbaproject\.bin|object [0-9]+|drawings|charts|activex|_xmlsignatures|documentsignatures\.xml|macrosignatures\.xml|scripts|controls|customxml';

    /** @return list<Entry> */
    public static function inspect(string $path, string $extension): array
    {
        return in_array($extension, ['xlsx', 'xlsb', 'xlsm', 'docx', 'docm', 'odt', 'ods'], true)
            ? self::objects($path, false) : [];
    }

    /** @return list<Entry> */
    public static function gsfx(string $path): array
    {
        return self::objects($path, true);
    }

    /** @return list<Entry> */
    private static function objects(string $path, bool $gsfx): array
    {
        $zip = new ZipArchive;
        if (str_contains($path, '://') || $zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            return [[-1, 'unavailable', 0, 0, null, 'unavailable']];
        }
        try {
            $objects = [];
            $remaining = 8388608;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if ($i >= 20000 || count($objects) >= 1024) {
                    $objects[] = [-1, 'limit', 0, 0, null, 'limit'];
                    break;
                }
                $entry = $zip->statIndex($i);
                if ($entry === false) {
                    $objects[] = [$i, 'unavailable', 0, 0, null, 'unavailable'];

                    continue;
                }
                $name = strtolower(str_replace('\\', '/', $entry['name']));
                if ($gsfx) {
                    $type = match ($name) {
                        'data.xml' => 'data',
                        'properties.txt' => 'properties',
                        default => 'attachment',
                    };
                } elseif (preg_match('~(?:^|/)('.self::TYPES.')(?:/|$)~', $name, $m)) {
                    $type = $m[1];
                } else {
                    continue;
                }
                $size = $entry['size'];
                $sha = null;
                $status = 'limit';
                if (str_ends_with($name, '/') && $size === 0) {
                    $status = 'directory';
                } elseif ($size >= 0 && $size <= $remaining) {
                    $remaining -= $size;
                    $data = @$zip->getFromIndex($i, $size + 1);
                    $status = 'corrupt';
                    if (is_string($data) && strlen($data) === $size && crc32($data) === $entry['crc']) {
                        $status = 'read';
                        $sha = hash('sha256', $data);
                    }
                    unset($data);
                }
                $objects[] = [$i, $type, $size, $entry['crc'], $sha, $status];
            }

            return $objects;
        } finally {
            $zip->close();
        }
    }

    /**
     * Validate before publishing. Four-field legacy rows only carry CRC.
     *
     * @param  list<string>  $gaps
     */
    public static function validate(mixed $objects, bool $gsfx, array &$gaps): void
    {
        if (! is_array($objects) || ! array_is_list($objects) || count($objects) > 1025) {
            throw new UnexpectedValueException('Invalid Office inventory.');
        }
        $types = $gsfx ? 'data|properties|attachment' : self::TYPES;
        foreach ($objects as $object) {
            if (! is_array($object) || ! array_is_list($object) || ! in_array(count($object), [4, 6], true)
                || ! is_int($object[0]) || ! is_string($object[1]) || ! preg_match('~^(?:'.$types.'|limit|unavailable)$~D', $object[1])
                || ! is_int($object[2]) || ! is_int($object[3])) {
                throw new UnexpectedValueException('Invalid Office object.');
            }
            $status = $object[5] ?? 'unavailable';
            $sha = $object[4] ?? null;
            if (! in_array($status, ['read', 'directory', 'corrupt', 'limit', 'unavailable'], true)
                || ($status === 'read' ? ! is_string($sha) || ! preg_match('/^[a-f0-9]{64}$/D', $sha) : $sha !== null)) {
                throw new UnexpectedValueException('Invalid Office digest.');
            }
            if ($status !== 'directory' && ($status !== 'read' || ! $gsfx || $object[1] === 'attachment')) {
                $gaps[] = 'embedded_object_'.($status === 'read' ? 'unparsed' : $status)
                    .($object[0] < 0 ? '' : ':'.($object[0] + 1));
            }
        }
    }
}
