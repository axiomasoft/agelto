<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Parsing;

use App\Models\Llm\ParsingDictionary;

final readonly class DictionaryOptionsRepository
{
    /** @return array<int|string,string> */
    public function documentTypes(): array
    {
        return ParsingDictionary::query()
            ->distinct()
            ->orderBy('document_type')
            ->pluck('document_type', 'document_type')
            ->map(static fn (mixed $label): string => is_string($label)
                ? $label
                : throw new \UnexpectedValueException('Ожидалось строковое название варианта.'))
            ->all();
    }
}
