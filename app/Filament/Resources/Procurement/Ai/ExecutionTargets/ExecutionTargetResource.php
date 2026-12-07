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

    protected static string|\UnitEnum|null $navigationGroup = 'Настройка ИИ';

    protected static ?string $navigationLabel = 'Доступные агенты';

    protected static ?int $navigationSort = 60;

    protected static ?string $pluralModelLabel = 'Цели AgentHub';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('display_name')->label('Модель')->description(fn (ExecutionTarget $target): string => $target->model_id)->searchable(),
                TextColumn::make('remote_provider')->label('Провайдер')->badge(),
                TextColumn::make('account_label')->label('Аккаунт')->searchable(),
                IconColumn::make('locally_enabled')->label('Разрешено в Agelto')->boolean(),
                IconColumn::make('is_available_for_new_runs')->label('Есть у провайдера')->boolean(),
                TextColumn::make('availability')->label('Доступность')->badge(),
                TextColumn::make('connection_id')->label('Подключение')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('allowed_efforts')->label('Глубина анализа')->badge()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('synced_at')->label('Обновлено')->dateTime()->sortable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Изменить доступность')
                    ->schema([Toggle::make('locally_enabled')->label('Разрешено в Agelto')])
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
