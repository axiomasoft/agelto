<?php

declare(strict_types=1);

namespace App\Observers\Llm;

use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use Illuminate\Support\Facades\DB;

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
        $this->invalidate($model);
    }

    public function deleted(ParsingDictionary|ParsingDictionaryEntry $model): void
    {
        $this->invalidate($model);
    }

    private function invalidate(ParsingDictionary|ParsingDictionaryEntry $model): void
    {
        $this->repository->invalidateForModel($model);

        if (DB::connection()->transactionLevel() > 0) {
            DB::afterCommit(static function (): void {
                app(ParsingDictionaryRepository::class)->invalidateAll();
            });
        }
    }
}
