<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Определение MIME по содержимому без доменных зависимостей.
 */
final class MimeDetector
{
    private static ?\finfo $finfo = null;

    public static function of(string $content): string
    {
        if (self::$finfo === null) {
            $opened = finfo_open(FILEINFO_MIME_TYPE);
            if ($opened === false) {
                return 'application/octet-stream';
            }
            self::$finfo = $opened;
        }

        $mime = self::$finfo->buffer($content);

        return is_string($mime) ? $mime : 'application/octet-stream';
    }
}
