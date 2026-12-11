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
use Illuminate\Support\Facades\DB;

final class LlmAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static function (Builder $query): Builder {
                $usage = DB::table('llm_provider_calls as c')
                    ->join('llm_budget_reservations as b', 'b.id', '=', 'c.reservation_id')
                    ->join('llm_budget_periods as p', 'p.id', '=', 'b.period_id')
                    ->whereColumn('p.account_id', 'llm_accounts.budget_account_id')
                    ->selectRaw("count(*) AS total_calls,
                        coalesce(sum((c.usage->>'uncached_input')::bigint + (c.usage->>'cached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS total_input_tokens,
                        coalesce(sum((c.usage->>'output')::bigint + coalesce((c.usage->>'thinking')::bigint, 0)) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS total_output_tokens");

                return $query
                    ->with(['provider', 'quotaSnapshots'])
                    ->leftJoinLateral($usage, 'account_usage')
                    ->select('llm_accounts.*', 'account_usage.total_calls', 'account_usage.total_input_tokens', 'account_usage.total_output_tokens');
            })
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
                    ->label('Баланс / квота')
                    ->state(static function (LlmAccount $record): string {
                        if ($record->billing_mode === 'subscription_quota') {
                            /** @var LlmAccountQuotaSnapshot|null $snapshot */
                            $snapshot = $record->quotaSnapshots->sortByDesc('synced_at')->first();
                            if ($snapshot === null) {
                                return '— (подписка)';
                            }

                            $w5 = $snapshot->window_5h_used_fraction !== null
                                ? sprintf('%.0f%%', $snapshot->window_5h_used_fraction * 100)
                                : $snapshot->window_5h_state;
                            $w7 = $snapshot->window_7d_used_fraction !== null
                                ? sprintf('%.0f%%', $snapshot->window_7d_used_fraction * 100)
                                : $snapshot->window_7d_state;

                            return "— (подписка · 5h: {$w5}, 7d: {$w7})";
                        }

                        if ($record->provider_reported_spent_micros !== null) {
                            $spent = '$'.bcdiv((string) $record->provider_reported_spent_micros, '1000000', 2);
                            $remaining = $record->estimatedRemainingMicros();

                            return $remaining === null
                                ? "Факт: {$spent}"
                                : 'Ост: $'.bcdiv((string) $remaining, '1000000', 2)." (факт {$spent})";
                        }

                        $remaining = $record->estimatedRemainingMicros();

                        return $remaining === null ? '— (нет API биллинга)' : '$'.bcdiv((string) $remaining, '1000000', 2);
                    }),
                TextColumn::make('usage_tokens')
                    ->label('Вызовы / токены')
                    ->state(static function (LlmAccount $record): string {
                        $rawCalls = $record->getAttribute('total_calls');
                        $rawIn = $record->getAttribute('total_input_tokens');
                        $rawOut = $record->getAttribute('total_output_tokens');
                        $calls = is_numeric($rawCalls) ? (int) $rawCalls : 0;
                        $inTok = is_numeric($rawIn) ? (int) $rawIn : 0;
                        $outTok = is_numeric($rawOut) ? (int) $rawOut : 0;
                        if ($calls === 0) {
                            return '0 вызовов';
                        }

                        return sprintf('%d · in %s / out %s', $calls, number_format($inTok, 0, '.', ' '), number_format($outTok, 0, '.', ' '));
                    })
                    ->visibleFrom('md'),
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
