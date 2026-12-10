<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Tables;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions\ActivateLlmAccountUiAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions\RecordAccountTopUpUiAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Schemas\LlmAccountForm;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmAccountQuotaSnapshot;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class LlmAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['provider', 'quotaSnapshots']))
            ->defaultSort('label')
            ->columns([
                TextColumn::make('label')
                    ->label('Аккаунт')
                    ->searchable()
                    ->sortable()
                    ->description(static fn (LlmAccount $record): string => $record->budget_account_id),
                TextColumn::make('provider.code')
                    ->label('Провайдер')
                    ->badge()
                    ->sortable(),
                TextColumn::make('execution_via')
                    ->label('Канал')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::EXECUTION_VIA[$state] ?? $state))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('status')
                    ->label('Статус')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::STATUSES[$state] ?? $state))
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        'active' => 'success',
                        'cooldown' => 'warning',
                        'disabled' => 'gray',
                        default => 'danger',
                    })
                    ->sortable(),
                TextColumn::make('estimated_remaining')
                    ->label('Остаток / квота')
                    ->state(static function (LlmAccount $record): string {
                        if ($record->billing_mode === 'subscription_quota') {
                            /** @var LlmAccountQuotaSnapshot|null $snapshot */
                            $snapshot = $record->quotaSnapshots->sortByDesc('synced_at')->first();
                            if ($snapshot === null) {
                                return 'Квота: нет снимка';
                            }

                            $w5 = $snapshot->window_5h_used_fraction !== null
                                ? sprintf('%.0f%%', $snapshot->window_5h_used_fraction * 100)
                                : $snapshot->window_5h_state;
                            $w7 = $snapshot->window_7d_used_fraction !== null
                                ? sprintf('%.0f%%', $snapshot->window_7d_used_fraction * 100)
                                : $snapshot->window_7d_state;

                            return "5h: {$w5} · 7d: {$w7}";
                        }

                        $remaining = $record->estimatedRemainingMicros();

                        return $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);
                    }),
                TextColumn::make('concurrency')
                    ->label('Слоты')
                    ->state(static fn (LlmAccount $record): string => "{$record->active_inflight}/{$record->max_concurrency}")
                    ->visibleFrom('md'),
                IconColumn::make('locally_enabled')
                    ->label('Включён')
                    ->boolean(),
                IconColumn::make('is_available_remote')
                    ->label('Доступен')
                    ->boolean()
                    ->visibleFrom('lg'),
                TextColumn::make('last_synced_at')
                    ->label('Синхронизирован')
                    ->dateTime()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('execution_via')
                    ->label('Канал')
                    ->options(LlmAccountForm::EXECUTION_VIA),
                SelectFilter::make('billing_mode')
                    ->label('Режим биллинга')
                    ->options(LlmAccountForm::BILLING_MODES),
                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(LlmAccountForm::STATUSES),
                TernaryFilter::make('locally_enabled')
                    ->label('Локально разрешён'),
            ])
            ->recordActions([
                ActivateLlmAccountUiAction::make(),
                RecordAccountTopUpUiAction::make(),
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
