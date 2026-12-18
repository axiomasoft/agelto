<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Discovery\Pages;

use App\Filament\Resources\Procurement\Discovery\DiscoveryActions;
use App\Filament\Resources\Procurement\Discovery\DocumentDiscoveryResource;
use App\Models\Procurement\Discovery\Term;
use App\Services\Procurement\Discovery\Operator\Access;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class ListTypes extends ListRecords
{
    protected static string $resource = DocumentDiscoveryResource::class;

    protected static ?string $title = 'Уникальные типы документов';

    protected function authorizeAccess(): void
    {
        Access::actor('view');
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('analyses')->label('Все анализы')->url(DocumentDiscoveryResource::getUrl())];
    }

    /** @return Builder<Term> */
    public static function types(): Builder
    {
        $visible = DocumentDiscoveryResource::getEloquentQuery()->whereNull('superseded_at');
        $groups = DB::query()->fromSub($visible, 'a')->join('discovery.mentions as m', 'm.analysis_id', 'a.id')
            ->leftJoin(DB::raw('LATERAL jsonb_array_elements_text(a.purchases) AS purchase(id)'), DB::raw('true'), '=', DB::raw('true'))
            ->where('m.novelty', '<>', 'probable_alias')
            ->groupBy('m.term_id')
            ->selectRaw('m.term_id,count(distinct a.document_version_id) AS versions,count(distinct a.hash) AS hashes,
                count(distinct purchase.id) AS purchases,min(a.accepted_at) AS first_seen,max(a.accepted_at) AS last_seen,
                (array_agg(a.id ORDER BY m.confidence DESC,a.id))[1] AS example');

        return Term::query()->joinSub($groups, 'g', 'g.term_id', 'discovery.terms.id')
            ->leftJoin('discovery.decisions as decision', function (JoinClause $join): void {
                $join->on('decision.term_id', '=', 'discovery.terms.id')->on('decision.revision', '=', 'discovery.terms.revision');
            })
            ->where('kind', 'type')->whereNull('merged_into_id')
            ->select('discovery.terms.*', 'g.*')
            ->selectRaw("coalesce(decision.new_state->>'confirmed','false') AS confirmed");
    }

    public function table(Table $table): Table
    {
        return $table->query(fn () => self::types())->defaultSort('last_seen', 'desc')
            ->columns([
                TextColumn::make('label')->label('Тип')->searchable()->wrap(),
                TextColumn::make('status')->label('Статус')->badge()->formatStateUsing(fn (string $state) => match ($state) {
                    'ignored_forever' => 'Игнорируется навсегда', 'approved_for_pipeline' => 'Предложен в конвейер', default => 'Кандидат',
                }),
                TextColumn::make('confirmed')->label('Подтверждён')->formatStateUsing(fn (string $state) => $state === 'true' ? 'Да' : 'Нет'),
                TextColumn::make('versions')->label('Версий')->sortable(),
                TextColumn::make('purchases')->label('Закупок'),
                TextColumn::make('hashes')->label('SHA-256'),
                TextColumn::make('first_seen')->label('Впервые')->dateTime('d.m.Y'),
                TextColumn::make('last_seen')->label('Последний раз')->dateTime('d.m.Y'),
            ])
            ->filters([Filter::make('once')->label('Встречается один раз')->query(fn (Builder $query) => $query->where('versions', 1))])
            ->recordActions([DiscoveryActions::evidence(), DiscoveryActions::decide('confirm'), DiscoveryActions::decide('ignored_forever'), DiscoveryActions::decide('propose')]);
    }
}
