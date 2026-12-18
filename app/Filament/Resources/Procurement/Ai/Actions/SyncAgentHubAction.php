<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Actions;

use App\Guards\Admin\Permissions\Llm\ExecutionTargetPermission;
use App\Models\User;
use App\Services\Procurement\ControLlm\AgentHub\SyncAgentHubCatalogJob;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/** Обновление каталога в заголовке списка целей выполнения ControLlm. */
final class SyncAgentHubAction
{
    public static function make(): Action
    {
        return Action::make('syncAgentHub')
            ->label('Синхронизировать с AgentHub')
            ->modalSubmitActionLabel('Синхронизировать')
            ->modalCancelActionLabel('Отмена')
            ->authorize(static fn (): bool => self::canSync())
            ->schema([
                Select::make('connection')
                    ->label('Соединение')
                    ->placeholder('Выберите значение')
                    ->default('default')
                    ->required()
                    ->options(static fn (): array => self::connections())
                    ->in(static fn (): array => array_values(self::connections())),
            ])
            ->action(static function (array $data): void {
                abort_unless(self::canSync(), 403);

                $connection = $data['connection'] ?? null;
                abort_unless(is_string($connection) && in_array($connection, self::connections(), true), 422);

                SyncAgentHubCatalogJob::dispatch($connection);
                Notification::make()
                    ->title("Синхронизация каталога AgentHub ({$connection}) поставлена в очередь")
                    ->success()
                    ->send();
            });
    }

    private static function canSync(): bool
    {
        $actor = Auth::user();

        return config('llm.agenthub.enabled') === true
            && self::connections() !== []
            && $actor instanceof User
            && ExecutionTargetResource::canViewAny()
            && $actor->hasPermission(ExecutionTargetPermission::Update, panelId: 'admin');
    }

    /** @return array<int|string, string> */
    private static function connections(): array
    {
        $options = [];
        foreach (array_keys(config()->array('llm.agenthub.connections', [])) as $key) {
            if (trim((string) $key) !== '') {
                $options[$key] = (string) $key;
            }
        }

        return $options;
    }
}
