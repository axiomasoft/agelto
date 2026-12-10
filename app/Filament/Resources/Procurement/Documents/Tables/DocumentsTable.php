<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Tables;

use App\Actions\Procurement\Document\BulkLaunchDocumentAnalysisAction;
use App\Actions\Procurement\Document\BulkReprepareDocumentsAction;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Exceptions\Llm\OperationDenied;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\AnalysisTargetFields;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DocumentsTable
{
    public static function configure(Table $table): Table
    {
        $canViewProcurement = null;
        $canOpenProcurement = static function () use (&$canViewProcurement): bool {
            return $canViewProcurement ??= ProcurementResource::canViewAny()
                && ProcurementResource::getAuthorizationResponse('view')->allowed();
        };

        $canViewDocument = null;
        $canOpenDocument = static function () use (&$canViewDocument): bool {
            return $canViewDocument ??= DocumentResource::canViewAny()
                && DocumentResource::getAuthorizationResponse('view')->allowed();
        };

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'currentVersion' => fn ($versions) => $versions->withExists(['analyses as legacy_result' => fn (Builder $analyses) => $analyses
                    ->whereNull('analysis_run_id')->whereNull('superseded_at')->where('step', 'extraction')->where('status', 'succeeded')]),
                'currentVersion.currentAnalysisRun' => fn ($runs) => $runs->select('prc_analysis_runs.*')
                    ->addSelect(['has_failed_work' => app(AnalysisRunReadRepository::class)->failedWorkSubquery()]),
            ]))
            ->columns([
                TextColumn::make('title')->label('Название документа')->searchable()->wrap()->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('extension')->label('Формат')->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->color('gray')
                    ->placeholder('—')
                    ->sortable(),
                DocumentResource::downloadColumn(),
                TextColumn::make('procurement.title')->label('Закупка')->searchable()->wrap()->lineClamp(2)
                    ->url(static fn (Document $record): ?string => $record->procurement !== null
                        && $record->procurement->registry?->platform?->is_public === true
                        && $canOpenProcurement()
                        ? ProcurementResource::getUrl('view', ['record' => $record->procurement])
                        : null)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('processing_result')->label('Обработка')->badge()
                    ->state(static function (Document $record): string {
                        $version = $record->currentVersion;
                        $run = $version?->currentAnalysisRun;

                        return match (true) {
                            $record->status === DocumentStatus::Unprocessable => 'Ошибка обработки',
                            $run?->publication_status === 'published', in_array($run?->screening_disposition, ['ignore', 'retain', 'review'], true) => 'Обработан',
                            (bool) $run?->getAttribute('has_failed_work') => 'Ошибка обработки',
                            $version?->published_analysis_run_id !== null,
                            (bool) $version?->getAttribute('legacy_result'), in_array($record->status, [DocumentStatus::Expanded, DocumentStatus::DeduplicatedSibling], true) => 'Обработан',
                            filled($record->last_error) => 'Ошибка обработки',
                            default => 'Не обработан',
                        };
                    })->color(fn (string $state): string => match ($state) {
                        'Обработан' => 'success', 'Ошибка обработки' => 'danger', default => 'gray',
                    }),
                TextColumn::make('status')->label('Этап подготовки файла')->toggleable(isToggledHiddenByDefault: true)->badge()
                    ->formatStateUsing(AdminPresentation::formatter(DocumentStatus::class))
                    ->color(AdminPresentation::colorFormatter(DocumentStatus::class)),
                TextColumn::make('currentVersion.currentAnalysisRun.screening_disposition')->label('Решение')->badge()
                    ->headerTooltip('Результат предварительного анализа текущей версии документа: извлечь данные, сохранить документ, проверить вручную или пропустить.')
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->placeholder('—'),
                TextColumn::make('estimates_count')->label('Сметы')->numeric()->sortable()
                    ->tooltip('Количество смет во всех сохранённых результатах анализа документа'),
                TextColumn::make('created_at')->label('Добавлен')->date('d.m.Y')->sortable()->toggleable(),
                TextColumn::make('platform.name')->label('Площадка')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('removed_at')->label('Удалён на площадке')->date('d.m.Y')->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filtersFormColumns(2)
            ->filtersFormWidth(Width::TwoExtraLarge)
            ->filters([
                AdminDateFilter::make('prc_documents.created_at', 'Дата добавления', 'created_at')->columnSpanFull()->columns(2),
                SelectFilter::make('status')->label('Этап подготовки файла')->multiple()->options(AdminPresentation::options(DocumentStatus::class)),
                self::fileFormatFilter(),
                SelectFilter::make('platform_id')->label('Площадка')->relationship('platform', 'name',
                    modifyQueryUsing: fn (Builder $query): Builder => $query->where('is_public', true)),
                TernaryFilter::make('estimates')->label('Есть сметы')->trueLabel('Есть сметы')->falseLabel('Смет нет')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->has('estimates'),
                        false: fn (Builder $query): Builder => $query->doesntHave('estimates'),
                    ),
                TernaryFilter::make('downloaded')->label('Копия сохранена в Agelto')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->has('latestVersion'),
                        false: fn (Builder $query): Builder => $query->doesntHave('latestVersion'),
                    ),
                TernaryFilter::make('removed')->label('Удалён на площадке')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('removed_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('removed_at'),
                    ),
            ])
            ->recordUrl(static fn (Document $record): ?string => $canOpenDocument()
                ? DocumentResource::getUrl('view', ['record' => $record])
                : null)
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkLaunchAnalysis')
                        ->label('Запустить парсинг')
                        ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                            ...AnalysisTargetFields::modelEffortModeFields(required: true),
                            Toggle::make('force_fresh')
                                ->label('Принудительный перепарсинг (без reuse)')
                                ->default(false),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $actor = Auth::user();
                            abort_unless($actor instanceof User && $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin'), 403);
                            $command = $data['command'] ?? null;
                            try {
                                if (! is_string($command) || ! Str::isUuid($command)) {
                                    throw new InvalidArgumentException('Некорректный идентификатор команды.');
                                }
                                $context = AnalysisTargetFields::resolveContext($data);
                                /** @var Collection<int, Document> $records */
                                $result = app(BulkLaunchDocumentAnalysisAction::class)->execute(
                                    actor: $actor,
                                    documents: $records,
                                    commandId: new ProcessUuid($command),
                                    context: $context,
                                    forceFresh: (bool) ($data['force_fresh'] ?? false),
                                );
                                Notification::make()
                                    ->title(sprintf('Поставлено в очередь: %d (пропущено: %d)', $result['queued'], $result['skipped']))
                                    ->success()
                                    ->send();
                            } catch (AuthorizationException) {
                                abort(403);
                            } catch (InvalidArgumentException $error) {
                                Notification::make()->title($error->getMessage())->warning()->send();
                            } catch (OperationDenied) {
                                Notification::make()->title('Выбранная модель сейчас недоступна для анализа.')->warning()->send();
                            }
                        }),
                    BulkAction::make('bulkReanalyzeTier')
                        ->label('Перепарсить другим тиром/моделью')
                        ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                            ...AnalysisTargetFields::modelEffortModeFields(required: true, includeTierSelector: true),
                            Toggle::make('force_fresh')
                                ->label('Принудительная переэкстракция (force re-extraction)')
                                ->default(true),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $actor = Auth::user();
                            abort_unless($actor instanceof User && $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin'), 403);
                            $command = $data['command'] ?? null;
                            try {
                                if (! is_string($command) || ! Str::isUuid($command)) {
                                    throw new InvalidArgumentException('Некорректный идентификатор команды.');
                                }
                                $context = AnalysisTargetFields::resolveContext($data);
                                /** @var Collection<int, Document> $records */
                                $result = app(BulkLaunchDocumentAnalysisAction::class)->execute(
                                    actor: $actor,
                                    documents: $records,
                                    commandId: new ProcessUuid($command),
                                    context: $context,
                                    forceFresh: (bool) ($data['force_fresh'] ?? true),
                                );
                                Notification::make()
                                    ->title(sprintf('Повторный парсинг поставлен в очередь: %d (пропущено: %d)', $result['queued'], $result['skipped']))
                                    ->success()
                                    ->send();
                            } catch (AuthorizationException) {
                                abort(403);
                            } catch (InvalidArgumentException $error) {
                                Notification::make()->title($error->getMessage())->warning()->send();
                            } catch (OperationDenied) {
                                Notification::make()->title('Выбранная модель сейчас недоступна для анализа.')->warning()->send();
                            }
                        }),
                    BulkAction::make('bulkReprepare')
                        ->label('Переподготовить документы')
                        ->authorize(fn (): bool => Auth::user()?->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin') ?? false)
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                            Textarea::make('reason')
                                ->label('Причина переподготовки')
                                ->default('Массовая переподготовка документов оператором')
                                ->required()
                                ->maxLength(500),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $actor = Auth::user();
                            abort_unless($actor instanceof User && $actor->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin'), 403);
                            $command = $data['command'] ?? null;
                            try {
                                if (! is_string($command) || ! Str::isUuid($command)) {
                                    throw new InvalidArgumentException('Некорректный идентификатор команды.');
                                }
                                /** @var Collection<int, Document> $records */
                                $result = app(BulkReprepareDocumentsAction::class)->execute(
                                    actor: $actor,
                                    documents: $records,
                                    commandId: new ProcessUuid($command),
                                    reason: is_string($data['reason'] ?? null) ? $data['reason'] : '',
                                );
                                Notification::make()
                                    ->title(sprintf('Переподготовка поставлена в очередь: %d (пропущено: %d)', $result['queued'], $result['skipped']))
                                    ->success()
                                    ->send();
                            } catch (AuthorizationException) {
                                abort(403);
                            } catch (InvalidArgumentException $error) {
                                Notification::make()->title($error->getMessage())->warning()->send();
                            }
                        }),
                ]),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Документы не найдены')
            ->emptyStateDescription('Документы появятся после получения карточек закупок. Если применены фильтры, попробуйте изменить условия.');
    }

    private static function fileFormatFilter(): SelectFilter
    {
        $extension = 'lower(trim(prc_documents.extension))';

        return SelectFilter::make('extension')->label('Формат файла')->multiple()->searchable()
            ->options(fn (): array => DocumentResource::ownerVisibilityQuery()
                ->toBase()
                ->selectRaw("{$extension} as format_key, upper(trim(prc_documents.extension)) as format_label")
                ->whereRaw("{$extension} <> ''")
                ->distinct()
                ->orderBy('format_key')
                ->pluck('format_label', 'format_key')
                ->all())
            ->query(function (Builder $query, array $data) use ($extension): void {
                $formats = $data['values'] ?? [];
                if (is_array($formats) && $formats !== []) {
                    $query->whereIn(DB::raw($extension), $formats);
                }
            });
    }
}
