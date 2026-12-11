<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Enums\Procurement\Document\ArchiveViolation;

final class ArchiveEntryPath
{
    public static function normalize(string $path, int $maxLength): string
    {
        $path = str_replace('\\', '/', $path);

        if ($path === '' || preg_match('/[\x00-\x1f\x7f*?]/', $path) === 1
            || str_starts_with($path, '-') || str_starts_with($path, '@')
            || str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:/', $path) === 1) {
            throw new ArchiveValidationException('недопустимый путь записи архива', ArchiveViolation::UnsafePath);
        }

        $normalized = str_ends_with($path, '/') ? substr($path, 0, -1) : $path;
        if ($normalized === '' || strlen($normalized) > $maxLength) {
            throw new ArchiveValidationException('пустой или слишком длинный путь записи архива', ArchiveViolation::UnsafePath);
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new ArchiveValidationException('путь записи архива содержит запрещённый сегмент', ArchiveViolation::UnsafePath);
            }
        }

        return $normalized;
    }
}
