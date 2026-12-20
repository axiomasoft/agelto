<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Storage;

use Illuminate\Support\Facades\DB;

/**
 * Читает список установленных расширений PostgreSQL внешней БД `agelto_intel` (подключение `intel`).
 */
final readonly class IntelCapabilitiesRepository
{
    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * @return list<string>
     */
    public function installedExtensions(): array
    {
        $rows = DB::connection($this->connection)->select(
            'SELECT extname FROM pg_extension ORDER BY extname',
        );

        $extensions = [];
        foreach ($rows as $row) {
            $name = is_object($row) ? (get_object_vars($row)['extname'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $extensions[] = $name;
            }
        }

        return $extensions;
    }
}
