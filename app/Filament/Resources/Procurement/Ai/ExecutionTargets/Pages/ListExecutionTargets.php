<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ExecutionTargets\Pages;

use App\Filament\Resources\Procurement\Ai\ExecutionTargets\ExecutionTargetResource;
use App\Jobs\Llm\SyncAgentHubCatalogJob;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;

final class ListExecutionTargets extends ListRecords
{
    protected static string $resource = ExecutionTargetResource::class;

    public function getTitle(): string|Htmlable
    {
        return ExecutionTargetResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Модели из AgentHub, которые можно разрешить для новых запусков. Для аккаунтов с прямым API-ключом (direct_api) агенты создаются сами при сохранении аккаунта или модели и командой process:sync-analysis.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncAgentHub')->label('Синхронизировать с AgentHub')
                ->authorize(fn (): Response => ExecutionTargetResource::getAuthorizationResponse('update'))
                ->visible(fn (): bool => config('llm.agenthub.enabled') === true)
                ->schema([Select::make('connection')->label('Соединение')->default('default')->required()
                    ->options(fn (): array => collect(config()->array('llm.agenthub.connections'))->keys()->mapWithKeys(fn (int|string $key): array => [(string) $key => (string) $key])->all())])
                ->action(function (array $data): void {
                    abort_unless(ExecutionTargetResource::getAuthorizationResponse('update')->allowed(), 403);

                    $connection = $data['connection'] ?? null;
                    $configuredConnections = array_map('strval', array_keys(config()->array('llm.agenthub.connections')));
                    if (! is_string($connection) || $connection === '' || ($configuredConnections !== [] && ! in_array($connection, $configuredConnections, true))) {
                        Notification::make()->title('Выберите соединение AgentHub.')->warning()->send();

                        return;
                    }

                    SyncAgentHubCatalogJob::dispatch($connection);
                    Notification::make()->title("Синхронизация каталога AgentHub ({$connection}) поставлена в очередь")->success()->send();
                }),
        ];
    }
}
