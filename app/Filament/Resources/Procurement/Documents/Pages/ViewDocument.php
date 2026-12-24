<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Pages;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Documents\DocumentReviewActions;
use App\Filament\Resources\Procurement\Documents\RegionReplayAction;
use App\Filament\Support\AnalysisTargetFields;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Errors\OperationDenied;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** @extends ViewRecord<Document> */
final class ViewDocument extends ViewRecord
{
    use GuardsDocumentReview;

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
            Action::make('downloadDocument')
                ->authorize(fn (): bool => DocumentResource::canView($document))
                ->label(fn (): string => match (true) {
                    DocumentResource::isInheritedSourceDownload($document) => 'Скачать архив с площадки',
                    DocumentResource::sourceDownloadUrl($document) !== null => 'Скачать с площадки',
                    default => 'Скачать файл',
                })
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => DocumentResource::bestDownloadUrl($document) !== null)
                ->url(fn (): ?string => DocumentResource::bestDownloadUrl($document))
                ->openUrlInNewTab(fn (): bool => DocumentResource::sourceDownloadUrl($document) !== null),
            DocumentReviewActions::replay($document),
            RegionReplayAction::make($document),
            Action::make('launchAnalysis')
                ->label('Найти сметы в документе')
                ->authorize(fn (): bool => auth()->user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                ->modalDescription('Agelto скачает и подготовит файл, если это потребуется, затем запустит анализ выбранной моделью.')
                ->modalSubmitActionLabel('Поставить в очередь')
                ->modalCancelActionLabel('Отмена')
                ->visible(fn (): bool => $document->removed_at === null)
                ->schema([
                    Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                    ...AnalysisTargetFields::modelEffortModeFields(required: true),
                ])
                ->action(fn (array $data) => $this->launch($data)),
            Action::make('results')->label('Результаты анализа')
                ->authorize(fn (): bool => AnalysisResource::canViewAny())
                ->visible(fn (): bool => AnalysisResource::canViewAny())
                ->url(fn (): string => AnalysisResource::getUrl('index', [
                    'filters' => ['document' => ['value' => $document->id]],
                ])),
        ];
    }

    /** @param array<mixed> $data */
    private function launch(array $data): void
    {
        $actor = auth()->user();
        $document = $this->getRecord();
        abort_unless($actor instanceof User && $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin')
            && DocumentResource::canView($document)
            && app(DocumentActionRepository::class)->inCatalog($document->id), 403);

        $command = $data['command'] ?? null;
        try {
            if (! is_string($command) || ! Str::isUuid($command)) {
                throw new InvalidArgumentException('Выберите модель и обновите карточку документа при необходимости.');
            }
            $context = AnalysisTargetFields::resolveContext($data);
            app(ManualDocumentAnalysis::class)->request($document->id, new ProcessUuid($command), $context, $actor->id);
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
}
