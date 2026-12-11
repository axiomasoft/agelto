<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Schemas;

use App\Models\Llm\LlmAccount;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

final class LlmAccountInfolist
{
    /** @return array{calls: int, input: int, cached: int, output: int, thinking: int} */
    private static function loadTokenStats(LlmAccount $record): array
    {
        $row = DB::table('llm_provider_calls as c')
            ->join('llm_budget_reservations as b', 'b.id', '=', 'c.reservation_id')
            ->join('llm_budget_periods as p', 'p.id', '=', 'b.period_id')
            ->where('p.account_id', $record->budget_account_id)
            ->selectRaw("count(*) AS calls,
                coalesce(sum((c.usage->>'uncached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS uncached_input,
                coalesce(sum((c.usage->>'cached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS cached_input,
                coalesce(sum((c.usage->>'output')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS output_tokens,
                coalesce(sum(coalesce((c.usage->>'thinking')::bigint, 0)) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS thinking_tokens")
            ->first();

        if ($row === null) {
            return ['calls' => 0, 'input' => 0, 'cached' => 0, 'output' => 0, 'thinking' => 0];
        }

        return [
            'calls' => is_numeric($row->calls) ? (int) $row->calls : 0,
            'input' => is_numeric($row->uncached_input) ? (int) $row->uncached_input : 0,
            'cached' => is_numeric($row->cached_input) ? (int) $row->cached_input : 0,
            'output' => is_numeric($row->output_tokens) ? (int) $row->output_tokens : 0,
            'thinking' => is_numeric($row->thinking_tokens) ? (int) $row->thinking_tokens : 0,
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Паспорт аккаунта')
                    ->schema([
                        TextEntry::make('label')->label('Название'),
                        TextEntry::make('provider.code')->label('Провайдер'),
                        TextEntry::make('execution_via')
                            ->label('Канал')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::EXECUTION_VIA[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('status')
                            ->label('Статус')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::STATUSES[$state] ?? $state))
                            ->badge()
                            ->color(static fn (?string $state): string => match ($state) {
                                'active' => 'success',
                                'cooldown' => 'warning',
                                'disabled' => 'gray',
                                default => 'danger',
                            }),
                        TextEntry::make('billing_mode')
                            ->label('Режим биллинга')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::BILLING_MODES[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('billing_tier')
                            ->label('Тарифный тир')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::ALLOWED_BILLING_TIERS[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('budget_account_id')->label('Бюджетный счёт'),
                        TextEntry::make('billing_group_id')->label('Группа биллинга')->placeholder('—'),
                        TextEntry::make('credential_key')->label('Ключ секрета (ENV)')->placeholder('—'),
                        TextEntry::make('concurrency_summary')
                            ->label('Занято / макс. слотов')
                            ->state(static fn (LlmAccount $record): string => "{$record->active_inflight} / {$record->max_concurrency}"),
                        IconEntry::make('locally_enabled')->label('Разрешён в Agelto')->boolean(),
                        IconEntry::make('is_available_remote')->label('Доступен удалённо')->boolean(),
                    ])
                    ->columns(3),

                Section::make('Фактические вызовы и токены')
                    ->schema([
                        TextEntry::make('stats_calls')
                            ->label('Всего вызовов')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['calls'], 0, '.', ' ')),
                        TextEntry::make('stats_input')
                            ->label('Входные токены (uncached)')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['input'], 0, '.', ' ')),
                        TextEntry::make('stats_cached')
                            ->label('Кэшированные токены')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['cached'], 0, '.', ' ')),
                        TextEntry::make('stats_output')
                            ->label('Выходные токены')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['output'], 0, '.', ' ')),
                        TextEntry::make('stats_thinking')
                            ->label('Токены рассуждений (thinking)')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['thinking'], 0, '.', ' ')),
                        TextEntry::make('stats_total')
                            ->label('Всего токенов')
                            ->state(static function (LlmAccount $record): string {
                                $s = self::loadTokenStats($record);

                                return number_format($s['input'] + $s['cached'] + $s['output'] + $s['thinking'], 0, '.', ' ');
                            })
                            ->badge(),
                    ])
                    ->columns(3),

                Section::make('Баланс и биллинг провайдера')
                    ->schema([
                        TextEntry::make('provider_reported_spent_micros')
                            ->label('Фактический расход по API провайдера')
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }

                                return $record->provider_reported_spent_micros === null
                                    ? '— (нет синхронизации биллинга)'
                                    : '$'.bcdiv((string) $record->provider_reported_spent_micros, '1000000', 4);
                            }),
                        TextEntry::make('provider_spend_synced_at')
                            ->label('Сверка биллинга провайдера')
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('credit_deposited_micros')
                            ->label('Внесено депозита')
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }

                                return $record->credit_deposited_micros === null
                                    ? '—'
                                    : '$'.bcdiv((string) $record->credit_deposited_micros, '1000000', 2);
                            }),
                        TextEntry::make('estimated_remaining')
                            ->label('Расчётный остаток')
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }
                                $remaining = $record->estimatedRemainingMicros();

                                return $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);
                            })
                            ->badge()
                            ->color(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota' ? 'gray' : 'success'),
                        TextEntry::make('ledger_spent_micros')
                            ->label('Оценка леджера (справочно)')
                            ->state(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota'
                                ? '— (подписка)'
                                : '$'.bcdiv((string) ($record->ledger_spent_micros ?? 0), '1000000', 4)),
                        TextEntry::make('ledger_reserved_micros')
                            ->label('В резерве (in-flight / unknown)')
                            ->state(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota'
                                ? '— (подписка)'
                                : '$'.bcdiv((string) ($record->ledger_reserved_micros ?? 0), '1000000', 4)),
                        TextEntry::make('daily_budget_micros')
                            ->label('Суточный лимит')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('ten_min_spend_guard_micros')
                            ->label('10-мин лимит')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('balance_exhausted_at')
                            ->label('Исчерпание баланса зафиксировано')
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('status_reason')
                            ->label('Причина последнего статуса')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }
}
