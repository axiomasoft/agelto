<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

/** Читает только каталог CFB. Данные потоков и дочерние хранилища не нужны. */
final class OleDirectory
{
    private const int END = 0xFFFFFFFE;

    private const int NONE = 0xFFFFFFFF;

    private const int MAX_ENTRIES = 16384;

    private const array STREAMS = [
        'worddocument' => 'doc',
        'workbook' => 'xls',
        'book' => 'xls',
        'powerpoint document' => 'ppt',
    ];

    public static function extension(string $head, ?string $path, ?string $hint): ?string
    {
        $file = $path !== null && is_file($path) ? @fopen($path, 'rb') : false;
        try {
            if ($file !== false) {
                $head = (string) fread($file, 1024);
            }
            if (strlen($head) < 512 || self::uint16($head, 28) !== 0xFFFE) {
                if (strlen($head) > 1024) {
                    return null;
                }
                // Частичный префикс без каталога. Принимаем только отдельное имя потока.
                $name = strtolower(mb_convert_encoding(substr($head, 8), 'UTF-8', 'UTF-16LE'));

                $format = self::STREAMS[trim($name, "\0")] ?? null;

                return $format === 'xls' && $hint === 'doc' ? $hint : $format;
            }
            $size = match (self::uint16($head, 30)) {
                9 => 512,
                12 => 4096,
                default => null,
            };
            if ($size === null) {
                return null;
            }
            $sector = static function (int $id) use ($file, $head, $size): ?string {
                if ($id >= 0xFFFFFFFA) {
                    return null;
                }
                $offset = ($id + 1) * $size;
                if ($file === false) {
                    $bytes = substr($head, $offset, $size);
                } else {
                    $bytes = fseek($file, $offset) === 0 ? fread($file, $size) : false;
                }

                return is_string($bytes) && strlen($bytes) === $size ? $bytes : null;
            };

            // DIFAT содержит адреса секторов FAT. Первые 109 адресов лежат в заголовке.
            $fat = substr($head, 76, 436);
            $next = self::uint32($head, 68);
            $id = self::uint32($head, 48);
            $seen = [];
            $directory = '';
            while ($id !== self::END) {
                if (isset($seen[$id]) || strlen($directory) >= self::MAX_ENTRIES * 128 || ($bytes = $sector($id)) === null) {
                    return null;
                }
                $seen[$id] = true;
                $directory .= $bytes;
                $index = intdiv($id * 4, $size);
                if ($index >= self::uint32($head, 44) || $index >= 65536) {
                    return null;
                }
                while ($index * 4 >= strlen($fat)) {
                    if (($extra = $sector($next)) === null) {
                        return null;
                    }
                    $fat .= substr($extra, 0, -4);
                    $next = self::uint32($extra, $size - 4);
                }
                $table = $sector(self::uint32($fat, $index * 4));
                if ($table === null) {
                    return null;
                }
                $id = self::uint32($table, $id * 4 % $size);
            }

            return self::rootFormat($directory, $hint);
        } finally {
            if ($file !== false) {
                fclose($file);
            }
        }
    }

    private static function rootFormat(string $directory, ?string $hint): ?string
    {
        if (($directory[66] ?? null) !== "\x05") {
            return null;
        }
        $pending = [self::uint32($directory, 76)];
        $seen = $formats = [];
        while ($pending !== []) {
            $id = array_pop($pending);
            if ($id === self::NONE) {
                continue;
            }
            $offset = $id * 128;
            if ($id === 0 || isset($seen[$id]) || $offset >= strlen($directory)) {
                return null;
            }
            $seen[$id] = true;
            // Только левый и правый соседи. Child у storage ведёт во вложенный объект.
            $pending[] = self::uint32($directory, $offset + 68);
            $pending[] = self::uint32($directory, $offset + 72);
            $length = self::uint16($directory, $offset + 64);
            if ($directory[$offset + 66] !== "\x02" || $length < 4 || $length > 64 || $length % 2 !== 0
                || self::uint16($directory, $offset + $length - 2) !== 0) {
                continue;
            }
            $name = strtolower(mb_convert_encoding(substr($directory, $offset, $length - 2), 'UTF-8', 'UTF-16LE'));
            if (isset(self::STREAMS[$name])) {
                $formats[self::STREAMS[$name]] = true;
            }
        }

        if ($hint !== null && isset($formats[$hint])) {
            return $hint;
        }

        return isset($formats['doc']) ? 'doc' : array_key_first($formats);
    }

    private static function uint16(string $bytes, int $offset): int
    {
        return ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8);
    }

    private static function uint32(string $bytes, int $offset): int
    {
        return self::uint16($bytes, $offset) | (self::uint16($bytes, $offset + 2) << 16);
    }
}
