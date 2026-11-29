<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ExecutionTargets;

use App\Filament\Resources\Procurement\Ai\ExecutionTargets\Pages\ListExecutionTargets;
use App\Models\Llm\ExecutionTarget;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

final class ExecutionTargetResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'execution_target';

    protected static ?string $model = ExecutionTarget::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Настройка AI';

    protected static ?string $navigationLabel = 'Цели AgentHub';

    protected static ?string $pluralModelLabel = 'Цели AgentHub';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('connection_id')->label('Соединение'),
                TextColumn::make('account_label')->label('Учётка')->searchable(),
                TextColumn::make('remote_provider')->label('Провайдер')->badge(),
                TextColumn::make('display_name')->label('Модель')->description(fn (ExecutionTarget $target): string => $target->model_id)->searchable(),
                TextColumn::make('allowed_efforts')->label('Effort')->badge(),
                TextColumn::make('availability')->label('Состояние')->badge(),
                TextColumn::make('synced_at')->label('Синхронизировано')->dateTime()->sortable(),
                IconColumn::make('is_available_for_new_runs')->label('В каталоге')->boolean(),
                IconColumn::make('locally_enabled')->label('Включена')->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Изменить доступность')
                    ->schema([Toggle::make('locally_enabled')->label('Включена')])
                    ->using(function (ExecutionTarget $record, array $data): void {
                        $record->locally_enabled = (bool) ($data['locally_enabled'] ?? false);
                        $record->save();
                    }),
            ])
            ->defaultSort('account_label');
    }

    public static function getPages(): array
    {
        return ['index' => ListExecutionTargets::route('/')];
    }
}
