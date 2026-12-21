<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\RelationManagers;

use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Procurements\Related\ProcurementRevisionResource;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementRevision;
use App\Models\User;
use App\Services\Procurement\Intelligence\Diff\PackageDiffPresenter;
use App\Services\Procurement\Intelligence\Diff\PackageDiffService;
use AzGuard\Filament\Authorization\FilamentGate;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Read-only список редакций закупки. Сравнение делегировано доменному
 * `PackageDiffService` (поверх `RevisionDiffService` и журнала `H3-min`): витрина только
 * показывает уже определённый diff через `modalContent()` и не имеет формы либо действий изменения.
 */
class RevisionsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = ProcurementRevisionResource::class;

    protected static string $relationship = 'revisions';

    protected static ?string $title = 'Редакции';

    public static function getBadge(Model $ownerRecord, string $pageClass): string
    {
        assert($ownerRecord instanceof Procurement);

        return (string) FilamentGate::visible(ProcurementRevisionResource::class, $ownerRecord->revisions()->getQuery())->count();
    }

    public static function getBadgeTooltip(Model $ownerRecord, string $pageClass): string
    {
        return 'Записей за всё время';
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('revision_number')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->reorder())
            ->columns([
                TextColumn::make('revision_number')
                    ->label('Редакция')
                    ->sortable(),
                TextColumn::make('detected_at')
                    ->label('Обнаружена')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('source_updated_at')
                    ->label('Изменена на площадке')
                    ->dateTime()
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('change_reason')
                    ->label('Причина')
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
            ])
            ->filters([
                self::historyPeriodFilter(),
            ])
            ->recordActions([
                $this->compareAction(),
            ])
            ->defaultSort('revision_number', 'desc');
    }

    private function compareAction(): Action
    {
        $canViewRevision = null;
        $canOpenRevision = function () use (&$canViewRevision): bool {
            return $canViewRevision ??= $this->getAuthorizationResponse(action: 'view')->allowed();
        };

        return Action::make('comparePrevious')
            ->label('Сравнить с предыдущей')
            ->authorize($canOpenRevision)
            ->visible(fn (ProcurementRevision $record): bool => $record->revision_number > 1)
            ->modalHeading('Изменения редакции')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть')
            ->modalContent(function (ProcurementRevision $record): HtmlString {
                $actor = Auth::user();
                $diff = app(PackageDiffService::class)->diffWithPreviousRevision(
                    procurement: $this->ownerProcurement(),
                    revision: $record,
                    actor: $actor instanceof User ? $actor : null,
                );

                return app(PackageDiffPresenter::class)->toHtml($diff);
            });
    }

    private static function historyPeriodFilter(): TernaryFilter
    {
        return TernaryFilter::make('all_time')
            ->label('Период')
            ->trueLabel('За всё время')
            ->falseLabel('Последние 90 дней')
            ->default(false)
            ->queries(
                true: static fn (Builder $query): Builder => $query,
                false: static fn (Builder $query): Builder => $query->where('detected_at', '>=', now()->subDays(90)),
            );
    }

    private function ownerProcurement(): Procurement
    {
        $owner = $this->getOwnerRecord();

        assert($owner instanceof Procurement);

        return $owner;
    }
}
