<?php

declare(strict_types=1);

namespace App\Repositories\Reference;

use Illuminate\Database\Eloquent\Model;

final readonly class ClassifierRepository
{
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
