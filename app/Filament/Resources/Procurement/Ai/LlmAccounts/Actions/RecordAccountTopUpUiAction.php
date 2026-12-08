<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions;

use App\Actions\Llm\RecordAccountTopUpAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use App\Models\Llm\LlmAccount;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

final class RecordAccountTopUpUiAction
{
    public static function make(): Action
    {
        return Action::make('record_top_up')
            ->label('Зафиксировать пополнение')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalHeading('Зафиксировать пополнение баланса LLM-аккаунта')
            ->modalDescription('Атомарно увеличивает депозит, пишет аудит-запись credit_top_up и снимает паузу balance_exhausted / 402 со всей billing_group_id.')
            ->modalSubmitActionLabel('Зафиксировать')
            ->visible(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount && LlmAccountResource::canEdit($record))
            ->authorize(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount && LlmAccountResource::canEdit($record))
            ->schema([
                Hidden::make('submission_id')
                    ->default(static fn (): string => (string) Str::uuid7())
                    ->required()
                    ->uuid(),
                TextInput::make('amount_usd')
                    ->label('Сумма пополнения (USD)')
                    ->placeholder('50.00')
                    ->required()
                    ->regex('/^\d+(\.\d{1,6})?$/')
                    ->rules([
                        static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || ! is_numeric(trim($value)) || bccomp(trim($value), '0', 6) <= 0) {
                                $fail('Сумма пополнения должна быть строго больше 0 USD.');
                            }
                        },
                    ]),
                Textarea::make('reason')
                    ->label('Основание / номер платежа')
                    ->required()
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(static function (LlmAccount $record, array $data): void {
                $user = auth()->user();
                $actor = $user instanceof User
                    ? (trim((string) $user->email) !== '' ? (string) $user->email : 'user:'.$user->id)
                    : 'operator';

                $amountUsd = is_scalar($data['amount_usd'] ?? null) ? trim((string) $data['amount_usd']) : '';
                $reason = is_scalar($data['reason'] ?? null) ? trim((string) $data['reason']) : '';
                $submissionId = is_string($data['submission_id'] ?? null) && trim($data['submission_id']) !== ''
                    ? trim($data['submission_id'])
                    : null;

                $updated = app(RecordAccountTopUpAction::class)->executeUsd(
                    accountId: $record->id,
                    amountUsd: $amountUsd,
                    actor: $actor,
                    reason: $reason,
                    submissionId: $submissionId,
                );

                $remaining = $updated->estimatedRemainingMicros();
                $remainingFormatted = $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);

                Notification::make()
                    ->success()
                    ->title('Пополнение зафиксировано')
                    ->body("Аккаунт «{$updated->label}»: расчётный остаток {$remainingFormatted}, статус {$updated->status}.")
                    ->send();
            });
    }
}
