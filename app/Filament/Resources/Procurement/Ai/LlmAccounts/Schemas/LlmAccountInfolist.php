<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Schemas;

use App\Models\Llm\LlmAccount;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class LlmAccountInfolist
{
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

                Section::make('Баланс и учёт расходов (BCMath USD)')
                    ->schema([
                        TextEntry::make('credit_deposited_micros')
                            ->label('Внесено депозита')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('ledger_spent_micros')
                            ->label('Списано по леджеру')
                            ->formatStateUsing(static fn (?int $state): string => '$'.bcdiv((string) ($state ?? 0), '1000000', 4)),
                        TextEntry::make('ledger_reserved_micros')
                            ->label('В резерве (in-flight / unknown)')
                            ->formatStateUsing(static fn (?int $state): string => '$'.bcdiv((string) ($state ?? 0), '1000000', 4)),
                        TextEntry::make('provider_reported_spent_micros')
                            ->label('Расход по сверке провайдера')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 4)),
                        TextEntry::make('estimated_remaining')
                            ->label('Расчётный остаток')
                            ->state(static function (LlmAccount $record): string {
                                $remaining = $record->estimatedRemainingMicros();

                                return $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);
                            })
                            ->badge()
                            ->color('success'),
                        TextEntry::make('daily_budget_micros')
                            ->label('Суточный лимит')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('ten_min_spend_guard_micros')
                            ->label('10-мин лимит')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('status_reason')
                            ->label('Причина последнего статуса')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }
}
