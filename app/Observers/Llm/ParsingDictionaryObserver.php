<?php

declare(strict_types=1);

namespace App\Observers\Llm;

use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;

/**
 * Мгновенная инвалидация Redis-кэша словарей парсинга при любом изменении в Filament/Eloquent.
 */
final readonly class ParsingDictionaryObserver
{
    public function __construct(
        private ParsingDictionaryRepository $repository,
    ) {}

    public function saved(ParsingDictionary|ParsingDictionaryEntry $model): void
    {
        $this->repository->invalidateForModel($model);
    }

    public function deleted(ParsingDictionary|ParsingDictionaryEntry $model): void
    {
        $this->repository->invalidateForModel($model);
    }
}
