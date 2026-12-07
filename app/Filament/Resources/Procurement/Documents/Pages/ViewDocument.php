<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Pages;

use App\Dto\Llm\AgentHub\ExecutionTargetSnapshot;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Exceptions\Llm\OperationDenied;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Llm\ExecutionTarget;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** @extends ViewRecord<Document> */
final class ViewDocument extends ViewRecord
{
    protected static string $resource = DocumentResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): string
    {
        return 'О документе';
    }

    public function getBreadcrumb(): string
    {
        $title = $this->getRecordTitle();

        return Str::limit($title instanceof Htmlable ? strip_tags($title->toHtml()) : $title, 60);
    }

    protected function getHeaderActions(): array
    {
        $document = $this->getRecord();

        return [
            Action::make('launchAnalysis')
                ->label('Найти сметы в документе')
                ->authorize(fn (): bool => auth()->user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                ->modalDescription('Agelto скачает и подготовит файл, если это потребуется, затем запустит анализ выбранной моделью.')
                ->modalSubmitActionLabel('Поставить в очередь')
                ->visible(fn (): bool => $document->removed_at === null)
                ->schema([
                    Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                    Select::make('model')->label('Модель для анализа')->searchable()->required()
                        ->options(fn (): array => $this->modelOptions()),
                ])
                ->action(fn (array $data) => $this->launch($data)),
            Action::make('results')->label('Результаты анализа')
                ->visible(fn (): bool => AnalysisResource::canViewAny())
                ->url(fn (): string => AnalysisResource::getUrl('index', [
                    'tableFilters' => ['document' => ['value' => $document->id]],
                ])),
        ];
    }

    /** @return array<string, array<string, string>> */
    private function modelOptions(): array
    {
        $local = [];
        foreach (app(AnalysisProviderConnections::class)->profileOptions() as $key => $label) {
            $local['profile:'.$key] = $label;
        }

        $remote = config('llm.agenthub.enabled') === true
            ? ExecutionTarget::query()->with(['account', 'model'])->agentHubSelectable()->orderBy('priority')
                ->get()->mapWithKeys(fn (ExecutionTarget $target): array => [
                    'agenthub:'.$target->id => ($target->model->display_name ?? $target->remote_model_id)
                        .' · '.($target->account->label ?? $target->account_id)
                        .' ('.($target->account->remote_connection_id ?? 'default').')',
                ])->all()
            : [];

        return array_filter(['Настроенные модели' => $local, 'AgentHub' => $remote]);
    }

    /** @param array<mixed> $data */
    private function launch(array $data): void
    {
        $actor = auth()->user();
        $document = $this->getRecord();
        abort_unless($actor instanceof User && $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin')
            && DocumentResource::canView($document)
            && Document::query()->procurementCatalog()->whereKey($document->id)->exists(), 403);

        $model = $data['model'] ?? null;
        $command = $data['command'] ?? null;
        try {
            if (! is_string($model) || ! is_string($command) || ! Str::isUuid($command)) {
                throw new InvalidArgumentException('Выберите модель и обновите карточку документа при необходимости.');
            }
            app(ManualDocumentAnalysis::class)->request($document->id, new ProcessUuid($command), $this->context($model), $actor->id);
        } catch (InvalidArgumentException $error) {
            Notification::make()->title($error->getMessage())->warning()->send();

            return;
        } catch (OperationDenied) {
            Notification::make()->title('Эта модель сейчас недоступна для анализа.')->warning()->send();

            return;
        }

        Notification::make()->title('Анализ поставлен в очередь')->success()->send();
        $this->redirect(DocumentResource::getUrl('view', ['record' => $document]));
    }

    private function context(string $model): PinnedLlmContext
    {
        [$source, $id] = array_pad(explode(':', $model, 2), 2, '');
        if ($source === 'profile') {
            return app(AnalysisProviderConnections::class)->named($id)->context;
        }
        if ($source !== 'agenthub' || config('llm.agenthub.enabled') !== true || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Выберите доступную модель.');
        }

        $target = ExecutionTargetSnapshot::select(app(ExecutionTargetRepository::class)->selectable($id), effort: null, attached: false);

        return $target->context(AgentHubConnection::configured($target->connectionId), AnalysisInputMode::WindowedStructured->value);
    }
}
