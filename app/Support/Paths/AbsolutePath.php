<?php

declare(strict_types=1);

namespace App\Support\Paths;

final class AbsolutePath
{
    /**
     * Лексическая нормализация POSIX-пути без проверки realpath и символьных ссылок.
     * Результат нельзя использовать как разрешение на удаление.
     */
    public static function normalize(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || ! str_starts_with($trimmed, '/')) {
            return null;
        }

        $parts = [];
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }

        return '/'.implode('/', $parts);
    }
}
