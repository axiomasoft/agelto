<?php

declare(strict_types=1);

namespace App\Models\Llm;

use App\Observers\Llm\ParsingDictionaryObserver;
use Database\Factories\Llm\ParsingDictionaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * БД-словарь парсинга и канонических синонимов для LLM и детерминированных парсеров.
 *
 * @property int $id
 * @property string $code
 * @property string $document_type
 * @property list<string> $applies_to_steps
 * @property string $kind
 * @property string $title
 * @property string|null $description
 * @property bool $is_active
 * @property int $sort_order
 * @property-read Collection<int, ParsingDictionaryEntry> $entries
 */
#[ObservedBy(ParsingDictionaryObserver::class)]
#[UseFactory(ParsingDictionaryFactory::class)]
#[Fillable([
    'code',
    'document_type',
    'applies_to_steps',
    'kind',
    'title',
    'description',
    'is_active',
    'sort_order',
])]
#[Table(name: 'llm_parsing_dictionaries')]
final class ParsingDictionary extends Model
{
    /** @use HasFactory<ParsingDictionaryFactory> */
    use HasFactory;

    public const array KINDS = [
        'prompt_aliases' => 'Синонимы для LLM-промптов',
        'validator_labels' => 'Метки валидатора итогов',
        'sheet_filter' => 'Фильтр служебных листов Excel',
        'row_patterns' => 'Паттерны классификации строк',
        'priority_tokens' => 'Токены приоритизации документов',
    ];

    protected function casts(): array
    {
        return [
            'applies_to_steps' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<ParsingDictionaryEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(ParsingDictionaryEntry::class, 'dictionary_id')
            ->orderBy('sort_order')
            ->orderBy('canonical_key');
    }
}
