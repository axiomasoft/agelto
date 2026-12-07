<?php

declare(strict_types=1);

namespace App\Models\Llm;

use App\Observers\Llm\ParsingDictionaryObserver;
use Database\Factories\Llm\ParsingDictionaryEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Запись (канонический ключ и алиасы/паттерны) БД-словаря парсинга.
 *
 * @property int $id
 * @property int $dictionary_id
 * @property string $canonical_key
 * @property string|null $description
 * @property list<string> $aliases
 * @property string $match_mode
 * @property bool $is_active
 * @property int $sort_order
 * @property-read ParsingDictionary $dictionary
 */
#[ObservedBy(ParsingDictionaryObserver::class)]
#[UseFactory(ParsingDictionaryEntryFactory::class)]
#[Fillable([
    'dictionary_id',
    'canonical_key',
    'description',
    'aliases',
    'match_mode',
    'is_active',
    'sort_order',
])]
#[Table(name: 'llm_parsing_dictionary_entries')]
final class ParsingDictionaryEntry extends Model
{
    /** @use HasFactory<ParsingDictionaryEntryFactory> */
    use HasFactory;

    public const array MATCH_MODES = [
        'semantic' => 'Семантический (LLM)',
        'exact_ci' => 'Точное совпадение (без учёта регистра)',
        'contains_ci' => 'Вхождение подстроки (без учёта регистра)',
        'regex' => 'Регулярное выражение (SafeRegex)',
    ];

    protected function casts(): array
    {
        return [
            'dictionary_id' => 'integer',
            'aliases' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ParsingDictionary, $this>
     */
    public function dictionary(): BelongsTo
    {
        return $this->belongsTo(ParsingDictionary::class, 'dictionary_id');
    }
}
