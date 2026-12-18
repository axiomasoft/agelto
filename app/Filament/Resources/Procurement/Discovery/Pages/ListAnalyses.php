<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Discovery\Pages;

use App\Filament\Resources\Procurement\Discovery\DiscoveryActions;
use App\Filament\Resources\Procurement\Discovery\DocumentDiscoveryResource;
use App\Services\Procurement\Discovery\Operator\Access;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ListAnalyses extends ListRecords
{
    protected static string $resource = DocumentDiscoveryResource::class;

    protected function authorizeAccess(): void
    {
        Access::actor('view');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unique')->label('Только уникальные типы')->url(DocumentDiscoveryResource::getUrl('types')),
            DiscoveryActions::requests(),
            DiscoveryActions::submit(),
        ];
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query
            ->selectRaw("discovery.analyses.clean_result->>'outcome' AS outcome,
                CASE WHEN coverage->'complete'='true'::jsonb THEN 'Полное' ELSE 'Частичное' END AS completeness,
                (SELECT string_agg(t.label, ', ' ORDER BY t.label) FROM discovery.mentions m JOIN discovery.terms t ON t.id=m.term_id
                 WHERE m.analysis_id=discovery.analyses.id AND t.kind='type') AS types"))
            ->defaultSort('accepted_at', 'desc')
            ->columns([
                TextColumn::make('accepted_at')->label('Принято')->dateTime('d.m.Y H:i'),
                TextColumn::make('document_version_id')->label('Версия')->searchable(query: fn (Builder $query, string $search) => $query->where('discovery.analyses.document_version_id', ctype_digit($search) ? (int) $search : 0)),
                TextColumn::make('filename')->label('Файл')->wrap()->searchable(query: fn (Builder $query, string $search) => $query
                    ->whereRaw('strpos(lower(source.filename),lower(?))>0', [$search])),
                TextColumn::make('types')->label('Типы')->wrap(),
                TextColumn::make('summary')->label('Выжимка')->limit(150)->wrap()->searchable(query: function (Builder $query, string $search): Builder {
                    if (preg_match('/\d/u', $search)) {
                        return $query->whereRaw("lower(?) = ANY(regexp_split_to_array(lower(search_text), '[^[:alnum:]_-]+'))", [$search]);
                    }

                    return $query->whereRaw("to_tsvector('russian', search_text) @@ plainto_tsquery('russian', ?)", [$search]);
                }),
                TextColumn::make('completeness')->label('Покрытие текста'),
                TextColumn::make('outcome')->label('Исход')->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'found' ? 'Найдено' : 'Исключение'),
                TextColumn::make('review_state')->label('Проверка')->formatStateUsing(fn (string $state) => match ($state) {
                    'verified' => 'Подтверждено', 'disputed' => 'Оспорено', default => 'Ожидает проверки',
                }),
            ])
            ->filters([Filter::make('current')->label('Без истории и запрещённых типов')->default()
                ->query(fn (Builder $query) => $query->whereNull('superseded_at')
                    ->whereRaw("NOT EXISTS (SELECT FROM discovery.mentions m JOIN discovery.terms t ON t.id=m.term_id
                        WHERE m.analysis_id=discovery.analyses.id AND t.status='ignored_forever')"))])
            ->recordActions([DiscoveryActions::evidence(), DiscoveryActions::review('verified'), DiscoveryActions::review('disputed')]);
    }
}
