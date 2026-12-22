<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use ZipArchive;

/** Central directory only. No filenames, image bytes, macro execution or link resolution. */
final class OfficeObjects
{
    /** @return list<array{int,string,int,int}> */
    public static function inspect(string $path, string $extension): array
    {
        if (! in_array($extension, ['xlsx', 'xlsb', 'docx', 'odt', 'ods'], true)) {
            return [];
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            return [[-1, 'unavailable', 0, 0]];
        }
        try {
            $objects = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if ($i >= 20000 || count($objects) >= 1024) {
                    $objects[] = [-1, 'limit', 0, 0];
                    break;
                }
                $entry = $zip->statIndex($i);
                if ($entry === false) {
                    $objects[] = [$i, 'unavailable', 0, 0];

                    continue;
                }
                $name = strtolower(str_replace('\\', '/', $entry['name']));
                if (preg_match('~(?:^|/)(media|pictures|embeddings|externallinks|vbaproject\.bin|object [0-9]+)(?:/|$)~', $name, $m)) {
                    $objects[] = [$i, $m[1], $entry['size'], $entry['crc']];
                }
            }

            return $objects;
        } finally {
            $zip->close();
        }
    }
}
