<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

final class PlainTextReader
{
    /** @return array{text:string,meta:array{tool:string,encoding_inferred:bool,delimiter:?string}}|null */
    public static function read(string $path, int $max): ?array
    {
        if ($max < 1) {
            return null;
        }
        $bytes = file_get_contents($path, length: $max + 1);
        if ($bytes === false || strlen($bytes) > $max || preg_match('/[\x00-\x08\x0b\x0e-\x1f]/', $bytes)) {
            return null;
        }
        $utf8 = mb_check_encoding($bytes, 'UTF-8');
        $text = $utf8 ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1251');
        if (! $utf8 && (mb_convert_encoding($text, 'Windows-1251', 'UTF-8') !== $bytes || ! preg_match('/[А-Яа-яЁё]{3}/u', $text))) {
            return null;
        }
        if (strlen($text) > $max || trim($text) === '' || substr_count($text, "\n") + substr_count($text, "\r") > 65000 || preg_match('/^\[page:\d+\]\h*$/m', str_replace(["\r\n", "\r"], "\n", $text))) {
            return null;
        }

        $delimiter = null;
        $head = substr($text, 0, strcspn($text, "\r\n"));
        foreach (["\t", ';', ','] as $candidate) {
            if (substr_count($head, $candidate) >= ($candidate === ',' ? 2 : 1) && substr_count($head, $candidate) <= 255) {
                $delimiter = $candidate;
                break;
            }
        }

        return ['text' => $text, 'meta' => ['tool' => 'plain-text', 'encoding_inferred' => ! $utf8, 'delimiter' => $delimiter]];
    }
}
