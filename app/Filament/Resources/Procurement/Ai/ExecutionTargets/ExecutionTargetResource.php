<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ExecutionTargets;

use App\Filament\Resources\Procurement\Ai\ExecutionTargets\Pages\ListExecutionTargets;
use App\Filament\Resources\Procurement\Ai\LlmModels\Schemas\LlmModelForm;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Llm\ExecutionTarget;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ExecutionTargetResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'execution_target';

    protected static ?string $slug = 'ai/execution-targets';

    protected static ?string $model = ExecutionTarget::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::AiConnections;

    protected static ?string $navigationLabel = 'Модели по аккаунтам';

    protected static ?int $navigationSort = 40;

    protected static ?string $pluralModelLabel = 'Модели по аккаунтам';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['account.provider', 'model']))
            ->columns([
                TextColumn::make('model.display_name')
                    ->label('Модель')
                    ->description(fn (ExecutionTarget $target): string => $target->remote_model_id)
                    ->searchable(query: static function (Builder $query, string $search): void {
                        $query->where('remote_model_id', 'ilike', "%{$search}%")
                            ->orWhereHas('model', static function (Builder $mq) use ($search): void {
                                $mq->where('display_name', 'ilike', "%{$search}%");
                            });
                    }),
                TextColumn::make('account.remote_provider')->label('Провайдер')->state(fn (ExecutionTarget $record) => $record->account->remote_provider ?? $record->account?->provider->code)->badge(),
                TextColumn::make('account.label')
                    ->label('Аккаунт')
                    ->searchable(query: static function (Builder $query, string $search): void {
                        $query->whereHas('account', static function (Builder $aq) use ($search): void {
                            $aq->where('label', 'ilike', "%{$search}%");
                        });
                    }),
                IconColumn::make('locally_enabled')->label('Разрешено в Agelto')->boolean(),
                IconColumn::make('is_available_remote')->label('Есть у провайдера')->boolean(),
                TextColumn::make('availability')->label('Доступность')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'ready' => 'Доступна', 'cooldown' => 'Временная пауза', 'disabled' => 'Отключена',
                        'auth_expired' => 'Истёк доступ', 'balance_exhausted' => 'Исчерпан баланс',
                        'quota_exhausted' => 'Исчерпана квота', default => $state,
                    }),
                TextColumn::make('account.remote_connection_id')->label('Подключение')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('allowed_efforts')->label('Глубина анализа')->formatStateUsing(fn (string $state) => LlmModelForm::EFFORTS[$state] ?? $state)->badge()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('synced_at')->label('Обновлено')->dateTime()->sortable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Изменить доступность')
                    ->schema([Toggle::make('locally_enabled')->label('Разрешено в Agelto')])
                    ->using(function (ExecutionTarget $record, array $data): void {
                        abort_unless(static::canEdit($record), 403);
                        $record->locally_enabled = (bool) ($data['locally_enabled'] ?? false);
                        $record->save();
                    }),
            ])
            ->defaultSort('priority');
    }

    public static function getPages(): array
    {
        return ['index' => ListExecutionTargets::route('/')];
    }
}
