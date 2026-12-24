<?php

declare(strict_types=1);

namespace App\Repositories\Reference;

use App\Models\Reference\Okpd2;
use App\Models\Reference\Okved2;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final readonly class ClassifierRepository
{
    /** @param class-string<Model> $modelClass */
    public function lockSnapshotTarget(string $modelClass): void
    {
        $table = match ($modelClass) {
            Okpd2::class => 'ref_okpd2',
            Okved2::class => 'ref_okved2',
            default => throw new \InvalidArgumentException('Unsupported reference snapshot.'),
        };
        DB::statement("LOCK TABLE {$table} IN SHARE ROW EXCLUSIVE MODE NOWAIT");
        if ($modelClass::query()->whereNotNull('valid_from')->exists()) {
            throw new \RuntimeException("Срез без дат не может заменить датированный справочник {$table}.");
        }
    }

    /** @param class-string<Model> $modelClass */
    public function id(string $modelClass, string $code): ?int
    {
        $id = $modelClass::query()->where('code', $code)->value('id');

        if ($id !== null && ! is_int($id)) {
            throw new \UnexpectedValueException('Expected an integer classifier id.');
        }

        return $id;
    }

    /** @param class-string<Model> $modelClass
     * @param array<int,array<string,mixed>> $rows
     * @param list<string> $columns */
    public function store(string $modelClass, array $rows, array $columns): void
    {
        $modelClass::query()->upsert(
            values: $rows,
            uniqueBy: ['code'],
            update: [...array_diff($columns, ['code']), 'attributes', 'updated_at'],
        );
    }
}
