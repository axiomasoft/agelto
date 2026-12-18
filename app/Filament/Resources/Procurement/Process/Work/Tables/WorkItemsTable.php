<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Work\Tables;

use App\Dto\Procurement\Process\Governance\OperatorCommandResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionReporter;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\LlmPresentation;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\Procurement\Process\WorkItem;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Ramsey\Uuid\Uuid;

final class WorkItemsTable
{
    private const string FAULT_LIMIT = 'handler_fault_limit';

    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('stage')->label('Что выполняется')->formatStateUsing(AdminPresentation::formatter(StageCode::class))->searchable(),
            TextColumn::make('state')->label('Статус задачи')->badge()
                ->formatStateUsing(fn (mixed $state): string => $state instanceof WorkState ? AdminPresentation::label(WorkState::class, $state) : '—')
                ->color(fn (mixed $state): string => $state instanceof WorkState ? AdminPresentation::color(WorkState::class, $state) : 'gray'),
            TextColumn::make('why')->label('Ход обработки')->state(static fn (WorkItem $record): string => self::why($record))->wrap(),
            TextColumn::make('last_error_code')->label('Деталь ошибки')->badge()->color('gray')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('due_at')->label('Следующая попытка')->dateTime()->placeholder('—')->sortable(),
            TextColumn::make('updated_at')->label('Изменена')->dateTime()->sortable(),
            TextColumn::make('execution_attempts')->label('Попыток')->description(static fn (WorkItem $record): string => sprintf('отказов по объекту %d из 3', $record->item_failures)),
            TextColumn::make('id')->label('Идентификатор задачи')->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('heartbeat_at')->label('Последний отклик')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('cohort_key')->label('Группа задач')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('transition_seq')->label('Версия записи')->toggleable(isToggledHiddenByDefault: true),
        ])
            ->filters([
                Filter::make('problematic')
                    ->label('Проблемные / Заблокированные')
                    ->toggle()
                    ->query(static fn (Builder $query): Builder => $query->whereIn('prc_process_work.state', [WorkState::Blocked->value, WorkState::FailedItem->value])),
                SelectFilter::make('reason_code')
                    ->label('Причина ошибки')
                    ->options(LlmPresentation::blockedReasonOptions())
                    ->query(static function (Builder $query, array $data): Builder {
                        $reason = is_string($data['value'] ?? null) ? $data['value'] : '';
                        if ($reason === '') {
                            return $query;
                        }
                        $query->whereIn('prc_process_work.state', [WorkState::Blocked->value, WorkState::FailedItem->value]);
                        AnalysisRunReadRepository::applyWorkReasonFilter($query, $reason, alias: 'prc_process_work');

                        return $query;
                    }),
                SelectFilter::make('state')->label('Статус задачи')->options(AdminPresentation::options(WorkState::class)),
                SelectFilter::make('stage')->label('Что выполняется')->options(AdminPresentation::options(StageCode::class)),
            ])
            ->recordActions([
                Action::make('cancel_work')
                    ->label('Отменить')
                    ->color('danger')
                    ->authorize(static fn (): bool => OperatorActionReporter::canPerform(ProcessControlPermission::CancelWork))
                    ->visible(static fn (WorkItem $record): bool => ! in_array($record->state, [WorkState::Succeeded, WorkState::FailedItem, WorkState::Cancelled, WorkState::Superseded], true))
                    ->schema([OperatorActionInput::versionField('cancel_work'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Отменить работу')
                    ->modalCancelActionLabel('Отмена')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = OperatorActionReporter::authorizeActor(ProcessControlPermission::CancelWork);
                        $version = OperatorActionInput::confirmedVersion($action, 'cancel_work', $record->id, $data);
                        OperatorActionReporter::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->cancelWork(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, OperatorActionInput::reason($data),
                        )), 'Работа отменена');
                    }),
                Action::make('release_reviewed_listing')
                    ->label('Вернуть окно в очередь')
                    ->color('success')
                    ->authorize(static fn (): bool => OperatorActionReporter::canPerform(ProcessControlPermission::ReleaseReviewedListing))
                    ->visible(static fn (WorkItem $record): bool => $record->stage === StageCode::Listing
                        && $record->state === WorkState::Blocked
                        && $record->reason_code === BlockedReason::PolicyReview->value)
                    ->schema([OperatorActionInput::versionField('release_reviewed_listing'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Вернуть в очередь')
                    ->modalCancelActionLabel('Отмена')
                    ->modalDescription('Возвращает проверенное оператором окно листинга в очередь с сохранением истории попыток.')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = OperatorActionReporter::authorizeActor(ProcessControlPermission::ReleaseReviewedListing);
                        $version = OperatorActionInput::confirmedVersion($action, 'release_reviewed_listing', $record->id, $data);
                        OperatorActionReporter::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->releaseReviewedListing(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, OperatorActionInput::reason($data),
                        )), 'Окно возвращено в очередь');
                    }),
                Action::make('retry_failed_item')
                    ->label('Повторить задачу')
                    ->color('warning')
                    ->authorize(static fn (): bool => OperatorActionReporter::canPerform(ProcessControlPermission::RetryFailedItem))
                    ->visible(static fn (WorkItem $record): bool => $record->state === WorkState::FailedItem)
                    ->schema([OperatorActionInput::versionField('retry_failed_item'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Повторить')
                    ->modalCancelActionLabel('Отмена')
                    ->modalDescription('Создаётся новая попытка обработки объекта; завершённая работа сохраняется в истории.')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = OperatorActionReporter::authorizeActor(ProcessControlPermission::RetryFailedItem);
                        $version = OperatorActionInput::confirmedVersion($action, 'retry_failed_item', $record->id, $data);
                        $commandId = new ProcessUuid(Uuid::uuid5(Uuid::NAMESPACE_URL, 'process-retry-failed:'.$record->id.':'.$version)->toString());
                        OperatorActionReporter::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->retryFailedItem(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, $commandId, OperatorActionInput::reason($data),
                        )), 'Создана новая работа');
                    }),
                Action::make('retry_handler_fault')
                    ->label('Повторить после исправления')
                    ->color('warning')
                    ->authorize(static fn (): bool => OperatorActionReporter::canPerform(ProcessControlPermission::RetryHandlerFault))
                    ->visible(static fn (WorkItem $record): bool => $record->state === WorkState::Blocked && $record->reason_code === self::FAULT_LIMIT)
                    ->schema([OperatorActionInput::versionField('retry_handler_fault'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Повторить')
                    ->modalCancelActionLabel('Отмена')
                    ->modalDescription('Создаётся новая работа со свежим бюджетом ошибок; прежняя заменяется, история сохраняется.')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = OperatorActionReporter::authorizeActor(ProcessControlPermission::RetryHandlerFault);
                        $version = OperatorActionInput::confirmedVersion($action, 'retry_handler_fault', $record->id, $data);
                        // Детерминированный commandId от подтверждённой версии: повторное нажатие по той же версии дедуплицируется.
                        $commandId = new ProcessUuid(Uuid::uuid5(Uuid::NAMESPACE_URL, 'process-retry:'.$record->id.':'.$version)->toString());
                        OperatorActionReporter::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->retryHandlerFaultedWork(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, $commandId, OperatorActionInput::reason($data),
                        )), 'Создана новая работа');
                    }),
                Action::make('retry_quarantine')
                    ->label('Снять карантин и повторить')
                    ->color('warning')
                    ->authorize(static fn (): bool => OperatorActionReporter::canPerform(ProcessControlPermission::RetryHandlerFault))
                    ->visible(static fn (WorkItem $record): bool => $record->state === WorkState::Blocked
                        && $record->quarantine_tier !== null
                        && $record->reason_code !== self::FAULT_LIMIT)
                    ->schema([OperatorActionInput::versionField('retry_quarantine'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Снять карантин')
                    ->modalCancelActionLabel('Отмена')
                    ->modalDescription('Снимает карантин и создаёт новую работу со свежим бюджетом; история прежней работы сохраняется.')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = OperatorActionReporter::authorizeActor(ProcessControlPermission::RetryHandlerFault);
                        $version = OperatorActionInput::confirmedVersion($action, 'retry_quarantine', $record->id, $data);
                        $commandId = new ProcessUuid(Uuid::uuid5(Uuid::NAMESPACE_URL, 'process-retry-quarantine:'.$record->id.':'.$version)->toString());
                        OperatorActionReporter::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->retryHandlerFaultedWork(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, $commandId, OperatorActionInput::reason($data), quarantine: true,
                        )), 'Карантин снят, создана новая работа');
                    }),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    /** Человекочитаемая причина вместо токенов lease. */
    private static function why(WorkItem $record): string
    {
        $reason = AdminPresentation::workReason($record->reason_code ?? '—');

        return match ($record->state) {
            WorkState::Deferred => 'Отложена: '.$reason,
            WorkState::Blocked => 'Приостановлена: '.$reason,
            WorkState::Running => 'Выполняется',
            WorkState::Admitted, WorkState::Ready => 'Ожидает исполнителя',
            WorkState::FailedItem, WorkState::Cancelled, WorkState::Superseded => 'Завершена: '.$reason,
            WorkState::Succeeded => 'Завершена',
        };
    }
}
