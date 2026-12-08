<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Work\Tables;

use App\Dto\Procurement\Process\Governance\OperatorCommandResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Models\Procurement\Process\WorkItem;
use App\Models\User;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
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
            TextColumn::make('due_at')->label('Следующая попытка')->dateTime()->placeholder('—')->sortable(),
            TextColumn::make('updated_at')->label('Изменена')->dateTime()->sortable(),
            TextColumn::make('execution_attempts')->label('Попыток')->description(static fn (WorkItem $record): string => sprintf('отказов по объекту %d из 3', $record->item_failures)),
            TextColumn::make('id')->label('Идентификатор задачи')->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('heartbeat_at')->label('Последний отклик')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('cohort_key')->label('Группа задач')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('transition_seq')->label('Версия записи')->toggleable(isToggledHiddenByDefault: true),
        ])
            ->filters([
                SelectFilter::make('state')->label('Статус задачи')->options(AdminPresentation::options(WorkState::class)),
                SelectFilter::make('stage')->label('Что выполняется')->options(AdminPresentation::options(StageCode::class)),
            ])
            ->recordActions([
                Action::make('cancel_work')
                    ->label('Отменить')
                    ->color('danger')
                    ->authorize(static fn (): bool => self::canPerform(ProcessControlPermission::CancelWork))
                    ->visible(static fn (WorkItem $record): bool => ! in_array($record->state, [WorkState::Succeeded, WorkState::FailedItem, WorkState::Cancelled, WorkState::Superseded], true))
                    ->schema([OperatorActionInput::versionField('cancel_work'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = self::authorizeActor(ProcessControlPermission::CancelWork);
                        $version = OperatorActionInput::confirmedVersion($action, 'cancel_work', $record->id, $data);
                        self::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->cancelWork(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, OperatorActionInput::reason($data),
                        )), 'Работа отменена');
                    }),
                Action::make('retry_failed_item')
                    ->label('Повторить задачу')
                    ->color('warning')
                    ->authorize(static fn (): bool => self::canPerform(ProcessControlPermission::RetryFailedItem))
                    ->visible(static fn (WorkItem $record): bool => $record->state === WorkState::FailedItem)
                    ->schema([OperatorActionInput::versionField('retry_failed_item'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalDescription('Создаётся новая попытка обработки объекта; завершённая работа сохраняется в истории.')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = self::authorizeActor(ProcessControlPermission::RetryFailedItem);
                        $version = OperatorActionInput::confirmedVersion($action, 'retry_failed_item', $record->id, $data);
                        $commandId = new ProcessUuid(Uuid::uuid5(Uuid::NAMESPACE_URL, 'process-retry-failed:'.$record->id.':'.$version)->toString());
                        self::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->retryFailedItem(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, $commandId, OperatorActionInput::reason($data),
                        )), 'Создана новая работа');
                    }),
                Action::make('retry_handler_fault')
                    ->label('Повторить после исправления')
                    ->color('warning')
                    ->authorize(static fn (): bool => self::canPerform(ProcessControlPermission::RetryHandlerFault))
                    ->visible(static fn (WorkItem $record): bool => $record->state === WorkState::Blocked && $record->reason_code === self::FAULT_LIMIT)
                    ->schema([OperatorActionInput::versionField('retry_handler_fault'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalDescription('Создаётся новая работа со свежим бюджетом ошибок; прежняя заменяется, история сохраняется.')
                    ->action(function (Action $action, WorkItem $record, array $data): void {
                        $actor = self::authorizeActor(ProcessControlPermission::RetryHandlerFault);
                        $version = OperatorActionInput::confirmedVersion($action, 'retry_handler_fault', $record->id, $data);
                        // Детерминированный commandId от подтверждённой версии: повторное нажатие по той же версии дедуплицируется.
                        $commandId = new ProcessUuid(Uuid::uuid5(Uuid::NAMESPACE_URL, 'process-retry:'.$record->id.':'.$version)->toString());
                        self::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->retryHandlerFaultedWork(
                            $actor, new WorkId(new ProcessUuid($record->id)), $version, $commandId, OperatorActionInput::reason($data),
                        )), 'Создана новая работа');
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

    private static function report(OperatorCommandResult $result, string $success): void
    {
        $notification = Notification::make();
        if ($result->status->isSettled()) {
            $notification->title($success)->success();
        } else {
            $notification->title('Команда не применена: '.$result->status->value)->warning();
        }
        $notification->send();
    }

    private static function canPerform(ProcessControlPermission $permission): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission($permission, panelId: 'admin');
    }

    private static function authorizeActor(ProcessControlPermission $permission): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->hasPermission($permission, panelId: 'admin'), 403);

        return $user;
    }
}
