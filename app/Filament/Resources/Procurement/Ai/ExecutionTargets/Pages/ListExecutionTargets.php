<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ExecutionTargets\Pages;

use App\Filament\Resources\Procurement\Ai\ExecutionTargets\ExecutionTargetResource;
use App\Services\Llm\AgentHub\AgentHubCatalogSynchronizer;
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
        return 'Модели из AgentHub, которые можно разрешить для новых запусков.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncAgentHub')->label('Синхронизировать с AgentHub')
                ->authorize(fn (): Response => ExecutionTargetResource::getAuthorizationResponse('update'))
                ->visible(fn (): bool => config('llm.agenthub.enabled') === true)
                ->schema([Select::make('connection')->label('Соединение')->default('default')->required()
                    ->options(fn (): array => collect(config()->array('llm.agenthub.connections'))->keys()->mapWithKeys(fn (int|string $key): array => [$key => (string) $key])->all())])
                ->action(function (array $data): void {
                    try {
                        $connection = $data['connection'] ?? null;
                        if (! is_string($connection)) {
                            throw new \InvalidArgumentException('Выберите соединение AgentHub.');
                        }
                        app(AgentHubCatalogSynchronizer::class)->sync($connection);
                    } catch (\RuntimeException|\InvalidArgumentException|\JsonException $failure) {
                        Notification::make()->title($failure->getMessage())->warning()->send();

                        return;
                    }
                    Notification::make()->title('Каталог AgentHub синхронизирован')->success()->send();
                }),
        ];
    }
}
