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
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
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
                TextColumn::make('status')->label('Статус')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(DocumentStatus::class))
                    ->color(AdminPresentation::colorFormatter(DocumentStatus::class)),
                TextColumn::make('currentVersion.currentAnalysisRun.screening_disposition')->label('Решение')->badge()
                    ->formatStateUsing(AdminPresentation::formatter(ScreeningDisposition::class))
                    ->color(AdminPresentation::colorFormatter(ScreeningDisposition::class))
                    ->placeholder('—'),
                TextColumn::make('estimates_count')->label('Найдено смет')->numeric()->sortable()
                    ->tooltip('Количество смет во всех сохранённых результатах анализа документа'),
                TextColumn::make('removed_at')->label('Удалён на площадке')->date('d.m.Y')->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                AdminDateFilter::make('prc_documents.created_at', 'Дата добавления', 'created_at'),
                SelectFilter::make('status')->label('Статус')->multiple()->options(AdminPresentation::options(DocumentStatus::class)),
                SelectFilter::make('extension')->label('Расширение')->multiple()->searchable()
                    ->options(fn (): array => Document::query()
                        ->procurementCatalog()
                        ->whereNotNull('extension')
                        ->distinct()
                        ->orderBy('extension')
                        ->pluck('extension', 'extension')
                        ->mapWithKeys(fn (mixed $ext): array => is_string($ext) ? [$ext => strtoupper($ext)] : [])
                        ->all()),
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
}
