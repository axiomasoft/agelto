<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Runs\Tables;

use App\Dto\Procurement\Process\Governance\OperatorCommandResult;
use App\Dto\Procurement\Process\Governance\WorkStateCounts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Projection\RunFacts;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\ProcessRunState;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Models\Procurement\Process\ProcessRun;
use App\Models\User;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Projection\RunStateReducer;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class ProcessRunsTable
{
    private const array DISCOVERY = ['collecting' => 'Идёт сбор', 'complete' => 'Полный обход', 'incomplete' => 'Обход неполный'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(self::withWorkCounts(...))
            ->columns([
                TextColumn::make('requested_at')->label('Запущен')->dateTime()->sortable(),
                TextColumn::make('kind')->label('Способ запуска')->badge()->formatStateUsing(AdminPresentation::formatter(RunKind::class)),
                TextColumn::make('status_text')->label('Статус запуска')->badge()
                    ->state(static fn (ProcessRun $record): string => AdminPresentation::label(ProcessRunState::class, self::runState($record)))
                    ->color(static fn (ProcessRun $record): string => AdminPresentation::color(ProcessRunState::class, self::runState($record))),
                TextColumn::make('discovery_outcome')->label('Сбор закупок')
                    ->formatStateUsing(fn (mixed $state): string => is_string($state) ? (self::DISCOVERY[$state] ?? $state) : '—')
                    ->description(static fn (ProcessRun $record): ?string => match ($record->discovery_reason_code) {
                        'document_removed' => 'Документ удалён на площадке',
                        'document_download_unavailable' => 'Файл не удалось скачать',
                        'document_preparation_unavailable' => 'Подготовка не дала пригодного файла',
                        'document_analysis_unavailable' => 'Анализ документа сейчас недоступен',
                        default => $record->discovery_reason_code,
                    }),
                TextColumn::make('required_total')->label('Обязательные задачи')
                    ->description(static function (ProcessRun $record): string {
                        $counts = self::requiredCounts($record);

                        return sprintf('в работе %d, ждут %d', $counts->active(), $counts->waiting());
                    }),
                TextColumn::make('cancel_requested_at')->label('Отмена запрошена')->dateTime()->placeholder('—')->toggleable(),
                TextColumn::make('requested_by')->label('Инициатор')
                    ->formatStateUsing(static fn (mixed $state, ProcessRun $record): ?string => $record->requestedBy->name
                        ?? (is_numeric($state) ? "#{$state}" : null))
                    ->placeholder('Система')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('transition_seq')->label('Версия записи')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('discovery_outcome')->label('Сбор закупок')->options(self::DISCOVERY),
            ])
            ->recordActions([
                Action::make('cancel_run')
                    ->label('Отменить запуск')
                    ->color('danger')
                    ->authorize(static fn (): bool => self::canPerform(ProcessControlPermission::CancelRun))
                    ->visible(static fn (ProcessRun $record): bool => $record->cancel_requested_at === null
                        && ! self::runState($record)->terminal())
                    ->schema([OperatorActionInput::versionField('cancel_run'), Textarea::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT)])
                    ->requiresConfirmation()
                    ->modalDescription('Отменяется намерение запуска. Общая работа, нужная другим запускам, не отменяется.')
                    ->action(function (Action $action, ProcessRun $record, array $data): void {
                        $actor = self::authorizeActor(ProcessControlPermission::CancelRun);
                        $version = OperatorActionInput::confirmedVersion($action, 'cancel_run', $record->id, $data);
                        self::report(OperatorActionInput::attempt($action, fn (): OperatorCommandResult => app(ProcessOperatorCommands::class)->cancelRun(
                            $actor, new ProcessUuid($record->id), $version, OperatorActionInput::reason($data),
                        )), 'Запуск отменён');
                    }),
            ])
            ->defaultSort('requested_at', 'desc');
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private static function withWorkCounts(Builder $query): Builder
    {
        $required = AccountingRole::Required->value;
        $counts = DB::table(table: 'prc_process_run_work', as: 'links')
            ->join(table: 'prc_process_work as work', first: 'work.id', operator: '=', second: 'links.work_id')
            ->whereColumn(first: 'links.run_id', operator: '=', second: 'prc_process_runs.id')
            ->selectRaw('count(*) as linked_total')
            ->selectRaw(expression: 'count(*) filter (where links.accounting_role = ?) as required_total', bindings: [$required]);

        foreach (WorkState::cases() as $state) {
            $counts->selectRaw(
                expression: "count(*) filter (where links.accounting_role = ? and work.state = ?) as required_{$state->value}",
                bindings: [$required, $state->value],
            );
        }

        return $query->with('requestedBy')
            ->addSelect(['prc_process_runs.*', 'work_counts.*'])
            ->leftJoinLateral(query: $counts, as: 'work_counts')
            ->withCasts(['required_total' => 'integer']);
    }

    private static function requiredCounts(ProcessRun $record): WorkStateCounts
    {
        $counts = [];
        foreach (WorkState::cases() as $state) {
            $counts[$state->value] = self::count(record: $record, attribute: "required_{$state->value}");
        }

        return WorkStateCounts::fromMap($counts);
    }

    private static function count(ProcessRun $record, string $attribute): int
    {
        $value = $record->getAttribute($attribute);

        return is_numeric($value) ? (int) $value : 0;
    }

    private static function runState(ProcessRun $record): ProcessRunState
    {
        return (new RunStateReducer)->reduce(new RunFacts(
            cancelRequested: $record->cancel_requested_at !== null,
            discovery: DiscoveryOutcome::from($record->discovery_outcome),
            activated: $record->started_at !== null || self::count(record: $record, attribute: 'linked_total') > 0,
            required: self::requiredCounts($record),
        ));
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
