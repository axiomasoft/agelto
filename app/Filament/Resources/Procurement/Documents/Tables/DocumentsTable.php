<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Tables;

use App\Actions\Procurement\Document\BulkLaunchDocumentAnalysisAction;
use App\Actions\Procurement\Document\BulkReprepareDocumentsAction;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\AnalysisTargetFields;
use App\Filament\Support\LlmPresentation;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Document\DocumentTableRepository;
use ControLlm\Errors\OperationDenied;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DocumentsTable
{
    public static function configure(
        Table $table,
        bool $includeProcurementColumn = true,
        bool $includeToolbarActions = true,
    ): Table {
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
                'currentVersion.currentAnalysisRun' => static function ($runs): void {
                    /** @var BelongsTo<AnalysisRun, DocumentVersion> $runs */
                    app(AnalysisRunReadRepository::class)->withFailureTelemetry($runs);
                },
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
                ...($includeProcurementColumn ? [
                    TextColumn::make('procurement.title')->label('Закупка')->searchable()->wrap()->lineClamp(2)
                        ->url(static fn (Document $record): ?string => $record->procurement !== null
                            && $record->procurement->registry?->platform?->is_public === true
                            && $canOpenProcurement()
                            ? ProcurementResource::getUrl('view', ['record' => $record->procurement])
                            : null)
                        ->tooltip(fn (?string $state): ?string => $state),
                ] : []),
                TextColumn::make('processing_result')->label('Обработка')->badge()
                    ->state(static function (Document $record): string {
                        $version = $record->currentVersion;
                        $run = $version?->currentAnalysisRun;

                        return match (true) {
                            $record->status === DocumentStatus::Unprocessable => 'Ошибка обработки',
                            (bool) $run?->getAttribute('needs_operator_review'),
                            $run?->screening_disposition === 'review' => 'Требует проверки',
                            $run?->publication_status === 'published', in_array($run?->screening_disposition, ['ignore', 'retain'], true) => 'Обработан',
                            (bool) $run?->getAttribute('has_failed_work') => 'Ошибка обработки',
                            $version?->published_analysis_run_id !== null,
                            (bool) $version?->getAttribute('legacy_result'), in_array($record->status, [DocumentStatus::Expanded, DocumentStatus::DeduplicatedSibling], true) => 'Обработан',
                            filled($record->last_error) => 'Ошибка обработки',
                            default => 'Не обработан',
                        };
                    })->color(fn (string $state): string => match ($state) {
                        'Обработан' => 'success', 'Требует проверки' => 'warning', 'Ошибка обработки' => 'danger', default => 'gray',
                    }),
                TextColumn::make('failure_reason')->label('Причина ошибки')->badge()
                    ->state(static function (Document $record): ?string {
                        $run = $record->currentVersion?->currentAnalysisRun;
                        $workId = $run?->getAttribute('failed_work_id');
                        $state = $run?->getAttribute('failed_work_state');
                        $reason = $run?->getAttribute('failed_work_reason');
                        $detail = $run?->getAttribute('llm_error_detail');
                        $lastError = $run?->getAttribute('failed_work_last_error');

                        $label = LlmPresentation::executionProblemLabel(
                            workId: is_string($workId) ? $workId : null,
                            state: is_string($state) ? $state : null,
                            reason: is_string($reason) ? $reason : null,
                            detail: is_string($detail) ? $detail : null,
                            lastError: is_string($lastError) ? $lastError : null,
                        );

                        return $label ?? (filled($record->last_error) ? $record->last_error : null);
                    })
                    ->color(static function (Document $record): string {
                        $run = $record->currentVersion?->currentAnalysisRun;
                        $state = $run?->getAttribute('failed_work_state');
                        $reason = $run?->getAttribute('failed_work_reason');

                        return LlmPresentation::executionProblemColor(
                            state: is_string($state) ? $state : null,
                            reason: is_string($reason) ? $reason : null,
                        );
                    })
                    ->tooltip(static function (Document $record): ?string {
                        $run = $record->currentVersion?->currentAnalysisRun;
                        $stage = $run?->getAttribute('failed_work_stage');
                        $state = $run?->getAttribute('failed_work_state');
                        $reason = $run?->getAttribute('failed_work_reason');
                        $detail = $run?->getAttribute('llm_error_detail');
                        $lastError = $run?->getAttribute('failed_work_last_error');

                        return LlmPresentation::executionProblemTooltip(
                            stage: is_string($stage) ? $stage : null,
                            state: is_string($state) ? $state : null,
                            reason: is_string($reason) ? $reason : null,
                            detail: is_string($detail) ? $detail : null,
                            lastError: is_string($lastError) ? $lastError : (filled($record->last_error) ? $record->last_error : null),
                        );
                    })
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),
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
                Filter::make('needs_review')
                    ->label('Требует проверки / Нет уверенности')
                    ->schema([
                        Toggle::make('isActive')
                            ->label('Требует проверки / Нет уверенности')
                            ->default(false)
                            ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Показывает документы, у текущей версии которых скрининг требует проверки, установлен флаг needs_review или смета имеет замечания валидатора без подтверждения оператором.'),
                    ])
                    ->query(static fn (Builder $query): Builder => app(AnalysisRunReadRepository::class)->filterDocumentsNeedsReview($query)),
                Filter::make('problematic')
                    ->label('Проблемные / Нераспарсенные')
                    ->toggle()
                    ->query(static fn (Builder $query): Builder => app(AnalysisRunReadRepository::class)->filterDocumentsProblematic($query)),
                SelectFilter::make('blocked_reason')
                    ->label('Причина ошибки')
                    ->options(LlmPresentation::blockedReasonOptions())
                    ->query(static function (Builder $query, array $data): Builder {
                        $reason = is_string($data['value'] ?? null) ? $data['value'] : '';

                        return $reason === ''
                            ? $query
                            : app(AnalysisRunReadRepository::class)->filterDocumentsBlockedReason($query, $reason);
                    }),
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
            ->toolbarActions($includeToolbarActions ? [
                BulkActionGroup::make([
                    BulkAction::make('bulkLaunchAnalysis')
                        ->label('Запустить парсинг')
                        ->modalSubmitActionLabel('Запустить')
                        ->modalCancelActionLabel('Отмена')
                        ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                            ...AnalysisTargetFields::modelEffortModeFields(required: true),
                            Toggle::make('force_fresh')
                                ->label('Принудительный перепарсинг (без повторного использования)')
                                ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Игнорирует ранее сохранённые результаты подготовки/анализа (reuse) и запускает разбор заново.')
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
                        ->modalSubmitActionLabel('Запустить')
                        ->modalCancelActionLabel('Отмена')
                        ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                            ...AnalysisTargetFields::modelEffortModeFields(required: true, includeTierSelector: true),
                            Toggle::make('force_fresh')
                                ->label('Принудительная переэкстракция (без повторного использования)')
                                ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Игнорирует ранее сохранённые результаты подготовки/анализа (reuse) и запускает извлечение заново.')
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
                        ->modalSubmitActionLabel('Запустить')
                        ->modalCancelActionLabel('Отмена')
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
            ] : [])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Документы не найдены')
            ->emptyStateDescription('Документы появятся после получения карточек закупок. Если применены фильтры, попробуйте изменить условия.');
    }

    private static function fileFormatFilter(): SelectFilter
    {
        return SelectFilter::make('extension')->label('Формат файла')->multiple()->searchable()
            ->options(fn (): array => app(DocumentTableRepository::class)->formats(DocumentResource::ownerVisibilityQuery()))
            ->query(function (Builder $query, array $data): void {
                $formats = $data['values'] ?? [];
                if (is_array($formats) && $formats !== []) {
                    app(DocumentTableRepository::class)->filterFormats($query, $formats);
                }
            });
    }
}
