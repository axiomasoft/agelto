<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\RelationManagers;

use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\Related\DocumentAnalysisRunResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class AnalysisHistoryRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = DocumentAnalysisRunResource::class;

    protected static string $relationship = 'analysisRuns';

    protected static ?string $title = 'История анализа';

    public function table(Table $table): Table
    {
        $canViewAnalysis = null;
        $canOpenAnalysis = static function () use (&$canViewAnalysis): bool {
            return $canViewAnalysis ??= AnalysisResource::canViewAny()
                && AnalysisResource::getAuthorizationResponse('view')->allowed();
        };

        return $table
            ->modifyQueryUsing(function (Builder $query): Builder {
                /** @var Builder<AnalysisRun> $query */
                return app(AnalysisRunReadRepository::class)->decorate($query)
                    ->with(['documentVersion', 'analyses', 'recipe']);
            })
            ->columns([
                TextColumn::make('started_at')->label('Поставлен в очередь')->dateTime()->sortable()->placeholder('—'),
                TextColumn::make('model')->label('Модель')
                    ->state(fn (AnalysisRun $record): ?string => self::model($record))->placeholder('—'),
                TextColumn::make('requested_reason')->label('Как запущен')->formatStateUsing(fn (string $state): string => match (true) {
                    $state === 'prepared_backlog' => 'Автоматически',
                    $state === 'manual_document_analysis', str_starts_with($state, 'manual_reanalysis:') => 'Вручную',
                    str_starts_with($state, 'candidate:') => 'Сравнение моделей',
                    default => '—',
                }),
                TextColumn::make('execution_state')->label('Статус анализа')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(WorkState::class)),
                TextColumn::make('reasons')->label('Причина / ошибка')->badge()->color('gray')
                    ->formatStateUsing(static function (?string $state): ?string {
                        if ($state === null || trim($state) === '') {
                            return null;
                        }
                        $parts = array_filter(array_map('trim', explode(',', $state)), static fn (string $p): bool => $p !== '');

                        return implode(', ', array_map(static fn (string $code): string => AdminPresentation::workReason($code), $parts));
                    })
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('screening_disposition')->label('Решение по документу')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))->placeholder('—'),
                TextColumn::make('documentVersion.revision_no')->label('Версия файла')->numeric()->visibleFrom('md'),
                TextColumn::make('finished_at')->label('Завершён')->dateTime()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('openResult')->label('Открыть результат')
                    ->visible(static fn (AnalysisRun $record): bool => $canOpenAnalysis() && self::resultUrl($record) !== null)
                    ->url(static fn (AnalysisRun $record): ?string => $canOpenAnalysis() ? self::resultUrl($record) : null),
            ])
            ->defaultSort('started_at', 'desc')
            ->emptyStateHeading('Анализ документа ещё не запускался')
            ->emptyStateDescription('Здесь будут автоматические и ручные запуски по всем версиям файла.');
    }

    private static function model(AnalysisRun $record): ?string
    {
        $model = data_get($record->resolvedRecipeJson(), 'llm.model');

        return is_string($model) ? $model : null;
    }

    private static function resultUrl(AnalysisRun $run): ?string
    {
        $result = $run->analyses->sortByDesc('id')->first();

        return $result !== null
            ? AnalysisResource::getUrl('view', ['record' => $result])
            : null;
    }
}
