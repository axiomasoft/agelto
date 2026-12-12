<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Parsing;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ServiceSheetDictionaryRepository
{
    public function activeDictionary(): ?\stdClass
    {
        return DB::table('llm_parsing_dictionaries')
            ->where('code', 'excel_service_sheets')
            ->where('is_active', true)
            ->first();
    }

    /** @return Collection<int, \stdClass> */
    public function activeEntries(\stdClass $dictionary): Collection
    {
        return DB::table('llm_parsing_dictionary_entries')
            ->where('dictionary_id', $dictionary->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
    }
}
