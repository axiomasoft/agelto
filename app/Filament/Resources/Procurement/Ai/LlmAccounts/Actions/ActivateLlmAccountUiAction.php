<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions;

use App\Actions\Llm\ActivateLlmAccountAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use App\Models\Llm\LlmAccount;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

final class ActivateLlmAccountUiAction
{
    public static function make(): Action
    {
        return Action::make('activate_account')
            ->label('Активировать')
            ->icon(Heroicon::OutlinedPlay)
            ->color('success')
            ->modalHeading('Активировать LLM-аккаунт')
            ->modalDescription('Снимает блокировки balance_exhausted / spend_limit_exceeded / cooldown, включает аккаунт и возвращает его в работу.')
            ->modalSubmitActionLabel('Активировать')
            ->visible(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount
                && LlmAccountResource::canEdit($record)
                && ($record->status !== 'active' || ! $record->locally_enabled))
            ->authorize(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount && LlmAccountResource::canEdit($record))
            ->schema([
                Textarea::make('reason')
                    ->label('Причина активации')
                    ->default('Баланс пополнен')
                    ->required()
                    ->maxLength(500)
                    ->rows(2),
            ])
            ->action(static function (LlmAccount $record, array $data): void {
                $user = auth()->user();
                $actor = $user instanceof User
                    ? (trim((string) $user->email) !== '' ? (string) $user->email : 'user:'.$user->id)
                    : 'operator';

                $reason = is_scalar($data['reason'] ?? null) ? trim((string) $data['reason']) : 'Баланс пополнен';

                $updated = app(ActivateLlmAccountAction::class)->execute(
                    accountId: $record->id,
                    actor: $actor,
                    reason: $reason,
                );

                Notification::make()
                    ->success()
                    ->title('Аккаунт активирован')
                    ->body("Аккаунт «{$updated->label}» переведён в статус {$updated->status}.")
                    ->send();
            });
    }
}
