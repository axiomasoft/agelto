<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\OperationLogs\Tables;

use App\Enums\Procurement\Process\Core\ProcessRunState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Support\AdminDateFilter;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Process\Transition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Read-only canonical transition journal; no second logging writer. */
final class OperationLogsTable
{
    private const array ENTITIES = [
        'work' => 'Задача', 'run' => 'Запуск', 'control' => 'Настройка обработки', 'incident' => 'Сбой',
    ];

    private const array OTHER_STATES = [
        'paused' => 'Приостановлено', 'enabled' => 'Включено', 'open' => 'Открыт',
        'acknowledged' => 'Принят в работу', 'resolved' => 'Устранён',
    ];

    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('occurred_at')->label('Время')->dateTime()->sortable(),
            TextColumn::make('entity_kind')->label('Что изменилось')->formatStateUsing(fn (string $state): string => self::ENTITIES[$state] ?? $state),
            TextColumn::make('new_state')->label('Новое состояние')->badge()
                ->formatStateUsing(fn (string $state, Transition $record): string => self::stateLabel($record->entity_kind, $state)),
            TextColumn::make('reason_code')->label('Причина')->formatStateUsing(fn (string $state): string => AdminPresentation::workReason($state))
                ->tooltip(fn (?string $state): ?string => $state)->placeholder('—')->wrap(),
            TextColumn::make('details.reason')->label('Комментарий')->placeholder('—')->wrap(),
            TextColumn::make('actor_kind')->label('Кто изменил')->formatStateUsing(fn (string $state): string => match ($state) {
                'operator', 'user' => 'Пользователь',
                'system' => 'Система',
                'worker' => 'Исполнитель задачи',
                default => $state,
            })->visibleFrom('md'),
            TextColumn::make('work_id')->label('Идентификатор задачи')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('run_id')->label('Идентификатор запуска')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('event_id')->label('Идентификатор события')->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            AdminDateFilter::make('occurred_at', 'Дата события'),
            SelectFilter::make('entity_kind')->label('Что изменилось')->options(self::ENTITIES),
            SelectFilter::make('new_state')->label('Новое состояние')->options(AdminPresentation::options(WorkState::class) + AdminPresentation::options(ProcessRunState::class) + self::OTHER_STATES),
        ])->defaultSort('occurred_at', 'desc');
    }

    private static function stateLabel(string $entity, string $state): string
    {
        return match ($entity) {
            'work' => AdminPresentation::label(WorkState::class, $state),
            'run' => AdminPresentation::label(ProcessRunState::class, $state),
            default => self::OTHER_STATES[$state] ?? $state,
        };
    }
}
