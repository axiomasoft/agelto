<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Schemas;

use App\Models\Llm\LlmAccount;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

final class LlmAccountForm
{
    public const array EXECUTION_VIA = [
        'direct_api' => 'Direct API',
        'agenthub_cli' => 'AgentHub CLI (подписка)',
        'agenthub_api' => 'AgentHub API',
    ];

    public const array BILLING_MODES = [
        'metered_api' => 'Потокеновый API (metered_api)',
        'subscription_quota' => 'Подписочная квота (subscription_quota)',
    ];

    /** Commercial Free Tier (`free_noncommercial`) is strictly forbidden and never offered. */
    public const array ALLOWED_BILLING_TIERS = LlmAccount::BILLING_TIER_LABELS;

    public const array STATUSES = [
        'active' => 'Активен',
        'cooldown' => 'Cooldown (429/503)',
        'balance_exhausted' => 'Баланс исчерпан (402/429)',
        'quota_exhausted' => 'Квота исчерпана',
        'spend_limit_exceeded' => 'Превышен лимит расходов',
        'auth_expired' => 'Истекла авторизация (401/403)',
        'disabled' => 'Отключён',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Идентификация и канал исполнения')
                    ->description('Секреты/API-ключи в БД не хранятся — указывается только имя ключа credential_key в ENV / config/llm.php.')
                    ->schema([
                        Select::make('provider_id')
                            ->label('Провайдер')
                            ->relationship('provider', 'code')
                            ->required(),
                        TextInput::make('label')
                            ->label('Название аккаунта')
                            ->required()
                            ->maxLength(128)
                            ->unique(ignoreRecord: true),
                        Select::make('execution_via')
                            ->label('Канал исполнения')
                            ->options(self::EXECUTION_VIA)
                            ->default('direct_api')
                            ->required(),
                        TextInput::make('budget_account_id')
                            ->label('Идентификатор бюджетного счёта (budget_account_id)')
                            ->required()
                            ->maxLength(128),
                        TextInput::make('billing_group_id')
                            ->label('Группа биллинга (billing_group_id)')
                            ->helperText('При HTTP 402 Gemini Prepay автоматически приостанавливаются все аккаунты с тем же billing_group_id.')
                            ->maxLength(128)
                            ->nullable(),
                        TextInput::make('credential_key')
                            ->label('Имя ключа секрета (credential_key)')
                            ->helperText('Ключ в config/llm.php -> credentials (например, openai_default, gemini_prod).')
                            ->maxLength(128)
                            ->nullable(),
                        TextInput::make('remote_connection_id')
                            ->label('AgentHub connection_id')
                            ->maxLength(128)
                            ->nullable(),
                        TextInput::make('remote_account_id')
                            ->label('AgentHub account_id')
                            ->uuid()
                            ->nullable()
                            ->rules([
                                static fn (Get $get, ?LlmAccount $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                    if (! is_string($value) || trim($value) === '' || ! Str::isUuid(trim($value))) {
                                        return;
                                    }
                                    $connectionId = $get('remote_connection_id');
                                    if (! is_string($connectionId) || trim($connectionId) === '') {
                                        return;
                                    }
                                    $recordId = $record?->id;
                                    $exists = LlmAccount::query()
                                        ->where('remote_connection_id', trim($connectionId))
                                        ->where('remote_account_id', trim($value))
                                        ->when($recordId !== null, static fn ($q) => $q->whereKeyNot($recordId))
                                        ->exists();
                                    if ($exists) {
                                        $fail('Аккаунт с такой парой (remote_connection_id, remote_account_id) уже существует.');
                                    }
                                },
                            ]),
                        TextInput::make('remote_provider')
                            ->label('AgentHub provider')
                            ->maxLength(64)
                            ->nullable(),
                    ])
                    ->columns(2),

                Section::make('Биллинг, лимиты и защита от перерасхода')
                    ->description('Коммерческий запуск через Free Tier (free_noncommercial) строго запрещён. Пополнение депозита выполняется через действие «Зафиксировать пополнение».')
                    ->schema([
                        Select::make('billing_mode')
                            ->label('Режим биллинга')
                            ->options(self::BILLING_MODES)
                            ->default('metered_api')
                            ->required(),
                        Select::make('billing_tier')
                            ->label('Тарифный тир')
                            ->options(self::ALLOWED_BILLING_TIERS)
                            ->default('paid_standard')
                            ->required()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if ($value === LlmAccount::BANNED_BILLING_TIER) {
                                        $fail('Free Tier (free_noncommercial) строго запрещён для коммерческой обработки смет.');

                                        return;
                                    }
                                    if ($value === 'unknown_unverified' || ! is_string($value)) {
                                        return;
                                    }
                                    $mode = $get('billing_mode');
                                    if (! is_string($mode) || ! LlmAccount::isVerifiedTierForMode($mode, $value)) {
                                        $fail("Тарифный тир «{$value}» несовместим с режимом биллинга «".(is_string($mode) ? $mode : '').'».');
                                    }
                                },
                            ]),
                        Select::make('status')
                            ->label('Статус')
                            ->options(self::STATUSES)
                            ->default('active')
                            ->required(),
                        TextInput::make('max_concurrency')
                            ->label('Макс. параллельных вызовов')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(128)
                            ->default(4)
                            ->required(),
                        TextInput::make('daily_budget_micros')
                            ->label('Суточный бюджет (microUSD)')
                            ->helperText('1 USD = 1 000 000 microUSD. Пусто — без индивидуального лимита.')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('ten_min_spend_guard_micros')
                            ->label('10-минутный ограничитель (microUSD)')
                            ->helperText('Например, 10000000 ($10) для Gemini Tier 1 или 200000000 ($200) для Tier 2/3.')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        Toggle::make('locally_enabled')
                            ->label('Разрешён локально в Agelto')
                            ->default(true)
                            ->required(),
                        Toggle::make('is_available_remote')
                            ->label('Доступен на стороне провайдера / AgentHub')
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
