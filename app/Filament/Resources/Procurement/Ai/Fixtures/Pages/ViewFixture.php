<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Fixtures\Pages;

use App\Exceptions\Procurement\OperationFailed;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Ai\Fixture;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Document\DocumentStoreRepository;
use App\Services\Procurement\Fixture\RunFixtureAnalysisAction;
use ControLlm\Errors\OperationDenied;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

class ViewFixture extends ViewRecord
{
    protected static string $resource = FixtureResource::class;

    private ?string $hydratedMountedActionName = null;

    #[Unexposed]
    public function hydrate(): void
    {
        parent::hydrate();

        $this->hydratedMountedActionName = $this->resolveLastMountedActionName();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function callMountedAction(array $arguments = []): mixed
    {
        if (($this->hydratedMountedActionName ?? $this->resolveLastMountedActionName()) === 'run') {
            abort_unless($this->canRun(), 403);
        }

        return parent::callMountedAction($arguments);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->runAction(),
            EditAction::make(),
        ];
    }

    /**
     * Право — `AnalysisPermission::Create`, проверенное СТРОКОЙ ability через
     * `hasPermission` (`Gate::before` AzGuard резолвит её без модели): `->authorize('create')`
     * резолвился бы на модель ресурса эталонов и дал бы `fixture.create` .
     * Guard активного прогона стоит И здесь (устаревшая карточка не показывает кликабельную
     * кнопку), И внутри `RunFixtureAnalysisAction::run` .
     */
    private function runAction(): Action
    {
        return Action::make('run')
            ->label('Прогнать')
            ->color('primary')
            ->requiresConfirmation()
            ->authorize(fn (): bool => $this->canRun())
            ->visible(fn (Fixture $record): bool => $this->canRun() && ! $this->hasActiveRun($record))
            ->action(function (Fixture $record): void {
                abort_unless($this->canRun(), 403);

                try {
                    $userId = Auth::id();
                    app(RunFixtureAnalysisAction::class)->run($record, is_int($userId) ? $userId : null);
                } catch (OperationDenied|\InvalidArgumentException) {
                    Notification::make()->title('Повторный разбор недоступен: проверьте текущую работу и профиль анализа.')->warning()->send();

                    return;
                } catch (OperationFailed $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Поставлено в очередь')->success()->send();
            });
    }

    private function canRun(): bool
    {
        return Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false;
    }

    private function resolveLastMountedActionName(): ?string
    {
        $mounted = Arr::last($this->mountedActions ?? []);

        return is_array($mounted) && is_string($mounted['name'] ?? null)
            ? $mounted['name']
            : null;
    }

    private function hasActiveRun(Fixture $record): bool
    {
        $document = $record->document;

        if ($document === null) {
            return false;
        }

        $version = app(DocumentStoreRepository::class)->findVersionByHash($document->id, $record->sha256);

        return $version !== null && app(AnalysisRunReadRepository::class)->findActive($version->id) !== null;
    }
}
