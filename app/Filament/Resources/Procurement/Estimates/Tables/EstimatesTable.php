<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Tables;

use App\Actions\Procurement\Estimate\BulkMarkEstimatesReviewedAction;
use App\Actions\Procurement\Estimate\BulkReanalyzeEstimatesAction;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\AnalysisTargetFields;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Estimate\EstimateTableRepository;
use ControLlm\Errors\OperationDenied;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;

class EstimatesTable
{
    public static function configure(Table $table): Table
    {
        $canViewProcurement = null;
        $canOpenProcurement = static function () use (&$canViewProcurement): bool {
            return $canViewProcurement ??= ProcurementResource::canViewAny()
                && ProcurementResource::getAuthorizationResponse('view')->allowed();
        };

        $canViewAnalysis = null;
        $canOpenAnalysis = static function () use (&$canViewAnalysis): bool {
            return $canViewAnalysis ??= AnalysisResource::canViewAny()
                && AnalysisResource::getAuthorizationResponse('view')->allowed();
        };

        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Название сметы')
                    ->state(fn (Estimate $record): string => EstimateResource::displayName($record))
                    ->description(fn (Estimate $record): ?string => EstimateResource::displayName($record) === $record->title ? null : $record->title)
                    ->searchable(query: static function (Builder $query, string $search): Builder {
                        $pattern = '%'.AdminPresentation::escapeLike($search).'%';

                        return $query
                            ->whereLike('estimate_number', $pattern)
                            ->orWhereLike('source_sheet_name', $pattern)
                            ->orWhereHas('documentVersion.document', fn (Builder $query): Builder => $query->whereLike('title', $pattern));
                    })
                    ->wrapHeader()
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('is_primary')->label('Вариант сметы')->badge()
                    ->state(fn (Estimate $record): string => $record->is_primary ? 'Основная' : 'Кандидат')
                    ->color(fn (Estimate $record): string => $record->is_primary ? 'success' : 'gray')
                    ->tooltip('Основная смета выбрана из результатов разбора документа'),
                TextColumn::make('procurement.title')
                    ->label('Закупка')
                    ->placeholder('-')
                    ->url(static fn (Estimate $record): ?string => $record->procurement?->registry?->platform?->is_public === true
                        && $canOpenProcurement()
                        ? ProcurementResource::getUrl('view', ['record' => $record->procurement])
                        : null)
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('documentVersion.document.title')
                    ->label('Документ')
                    ->placeholder('-')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('document_extension')
                    ->label('Формат файла')
                    ->badge()
                    ->state(static function (Estimate $record): ?string {
                        $ext = $record->documentVersion?->extension ?: $record->documentVersion?->document?->extension;
                        $normalized = is_string($ext) ? ltrim(trim($ext), '.') : '';

                        return $normalized === '' ? null : strtoupper($normalized);
                    })
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_amount')
                    ->label('Сумма сметы')
                    ->money(fn (Estimate $record): ?string => $record->currency)
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('analysis.id')
                    ->label('Результат анализа')
                    ->placeholder('-')
                    ->formatStateUsing(static fn (int $state): string => "Анализ #{$state}")
                    ->url(static fn (Estimate $record): ?string => $record->analysis !== null && $canOpenAnalysis()
                        ? AnalysisResource::getUrl('view', ['record' => $record->analysis])
                        : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('validation_status')
                    ->label('Проверка сметы')
                    ->formatStateUsing(fn (string $state): string => AdminPresentation::label(EstimateValidationStatus::class, $state))
                    ->color(fn (string $state): string => AdminPresentation::color(EstimateValidationStatus::class, $state))
                    ->badge()
                    ->sortable(),
                TextColumn::make('tax_regime')
                    ->label('Налоговый режим')
                    ->badge()
                    ->formatStateUsing(fn (TaxRegime|string $state): string => AdminPresentation::label(TaxRegime::class, $state))
                    ->color(fn (TaxRegime|string $state): string => AdminPresentation::color(TaxRegime::class, $state))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('verified_at')
                    ->label('Подтверждена оператором')
                    ->dateTime()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                // Агрегат withCount из getEloquentQuery() сохраняет постоянное число запросов списка.
                TextColumn::make('model')->label('Модель разбора')
                    ->state(fn (Estimate $record): mixed => data_get($record->analysisRun?->recipe_json, 'llm.model') ?? $record->analysis?->model)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Дата добавления')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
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
                            ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Показывает неподтверждённые сметы с замечаниями валидатора, расхождением арифметики, флагом needs_review или помеченными позициями.'),
                    ])
                    ->query(static fn (Builder $query): Builder => $query
                        ->whereNull('prc_estimates.verified_at')
                        ->where(static function (Builder $nested): void {
                            $nested->whereIn('prc_estimates.validation_status', [
                                EstimateValidationStatus::Suspicious->value,
                                EstimateValidationStatus::Invalid->value,
                                EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
                            ])
                                ->orWhereRaw("(prc_estimates.validation_notes IS NOT NULL AND jsonb_typeof(prc_estimates.validation_notes) = 'object' AND (prc_estimates.validation_notes->>'needs_review')::boolean IS TRUE)")
                                ->orWhereRelation('items', 'quality', '!=', null);
                        })),
                SelectFilter::make('validation_status')->label('Проверка сметы')->multiple()
                    ->options(AdminPresentation::options(EstimateValidationStatus::class)),
                self::sourceDocumentFormatFilter(),
                SelectFilter::make('primary')->label('Какие сметы показать')
                    ->options(['primary' => 'Только основные', 'all' => 'Все варианты разборов'])->default('primary')
                    ->selectablePlaceholder(false)
                    ->query(static function (Builder $query, array $data): void {
                        if (($data['value'] ?? 'primary') === 'primary') {
                            /** @var Builder<Estimate> $query */
                            $query->primary();
                        }
                    }),
                TernaryFilter::make('verified_at')->label('Подтверждение оператором')->nullable()
                    ->trueLabel('Подтверждена')->falseLabel('Ожидает подтверждения'),
                TernaryFilter::make('marked_items')->label('Позиции с замечаниями')
                    ->trueLabel('Есть замечания')->falseLabel('Без замечаний')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereRelation('items', 'quality', '!=', null),
                        false: fn (Builder $query): Builder => $query->whereDoesntHaveRelation('items', 'quality', '!=', null),
                    ),
                AdminDateFilter::make('prc_estimates.created_at', 'Дата добавления', 'created_at')->columnSpanFull()->columns(2),
            ])
            // Read-only: только просмотр и операторские bulk-действия.
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkReanalyze')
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
                                ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Игнорирует сохранённые промежуточные результаты (reuse) и запускает извлечение сметы заново.')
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
                                /** @var Collection<int, Estimate> $records */
                                $result = app(BulkReanalyzeEstimatesAction::class)->execute(
                                    actor: $actor,
                                    estimates: $records,
                                    commandId: new ProcessUuid($command),
                                    context: $context,
                                    forceFresh: (bool) ($data['force_fresh'] ?? true),
                                );
                                Notification::make()
                                    ->title(sprintf('Повторный разбор поставлен в очередь: %d (пропущено: %d)', $result['queued'], $result['skipped']))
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
                    BulkAction::make('bulkMarkReviewed')
                        ->label('Подтвердить после ручной проверки')
                        ->color('success')
                        ->modalSubmitActionLabel('Подтвердить')
                        ->modalCancelActionLabel('Отмена')
                        ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Update, panelId: 'admin') ?? false)
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $actor = Auth::user();
                            abort_unless($actor instanceof User && $actor->hasPermission(AnalysisPermission::Update, panelId: 'admin'), 403);
                            $command = $data['command'] ?? null;
                            try {
                                if (! is_string($command) || ! Str::isUuid($command)) {
                                    throw new InvalidArgumentException('Некорректный идентификатор команды.');
                                }
                                /** @var Collection<int, Estimate> $records */
                                $result = app(BulkMarkEstimatesReviewedAction::class)->execute(
                                    actor: $actor,
                                    estimates: $records,
                                    commandId: new ProcessUuid($command),
                                );
                                Notification::make()
                                    ->title(sprintf('Подтверждено смет: %d (уже проверено/пропущено: %d)', $result['reviewed'], $result['skipped']))
                                    ->success()
                                    ->send();
                            } catch (AuthorizationException) {
                                abort(403);
                            } catch (InvalidArgumentException $error) {
                                Notification::make()->title($error->getMessage())->warning()->send();
                            }
                        }),
                ]),
            ]);
    }

    private static function sourceDocumentFormatFilter(): SelectFilter
    {
        return SelectFilter::make('document_extension')
            ->label('Формат исходного документа')
            ->multiple()
            ->searchable()
            ->options(static fn (): array => app(EstimateTableRepository::class)->formats(EstimateResource::ownerVisibilityQuery()))
            ->query(static function (Builder $query, array $data): void {
                $formats = array_values(array_filter(
                    array_map(
                        static fn (mixed $v): string => is_string($v) ? ltrim(strtolower(trim($v)), '.') : '',
                        is_array($data['values'] ?? null) ? $data['values'] : [],
                    ),
                    static fn (string $v): bool => $v !== '',
                ));
                if ($formats === []) {
                    return;
                }
                app(EstimateTableRepository::class)->filterFormats($query, $formats);
            });
    }
}
