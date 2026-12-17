<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Pages;

use App\Actions\Procurement\Ai\ReviewAnalysisAction;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Filament\Pages\FinalPromptPage;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\Analysis;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Errors\OperationDenied;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Операторские действия на карточке анализа: «Проверено», «Отклонить с коррекцией»,
 * «Перезапустить разбор».
 */
class ViewAnalysis extends ViewRecord
{
    protected static string $resource = AnalysisResource::class;

    public function getBreadcrumb(): string
    {
        $title = $this->getRecordTitle();

        return Str::limit($title instanceof Htmlable ? strip_tags($title->toHtml()) : $title, 60);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->downloadDocumentAction(),
            $this->finalPromptAction(),
            $this->approveAction(),
            $this->rejectWithCorrectionAction(),
            $this->rerunAction(),
        ];
    }

    private function downloadDocumentAction(): Action
    {
        return Action::make('downloadDocument')
            ->label(function (): string {
                /** @var Analysis $record */
                $record = $this->getRecord();
                $document = $record->documentVersion?->document;
                if ($document === null) {
                    return 'Скачать файл';
                }

                return match (true) {
                    DocumentResource::isInheritedSourceDownload($document) => 'Скачать архив с площадки',
                    DocumentResource::sourceDownloadUrl($document) !== null => 'Скачать с площадки',
                    default => 'Скачать файл',
                };
            })
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(function (): bool {
                /** @var Analysis $record */
                $record = $this->getRecord();
                $document = $record->documentVersion?->document;

                return $document !== null && DocumentResource::bestDownloadUrl($document) !== null;
            })
            ->url(function (): ?string {
                /** @var Analysis $record */
                $record = $this->getRecord();
                $document = $record->documentVersion?->document;

                return $document === null ? null : DocumentResource::bestDownloadUrl($document);
            })
            ->openUrlInNewTab(function (): bool {
                /** @var Analysis $record */
                $record = $this->getRecord();
                $document = $record->documentVersion?->document;

                return $document !== null && DocumentResource::sourceDownloadUrl($document) !== null;
            });
    }

    /**
     * Вход на витрину финального промта из карточки анализа — второй, помимо строки
     * прогона.
     */
    private function finalPromptAction(): Action
    {
        return Action::make('finalPrompt')
            ->label('Финальный промт')
            ->color('gray')
            ->authorize(fn (): bool => FinalPromptPage::canAccess())
            ->visible(fn (Analysis $record): bool => $record->analysis_run_id !== null && FinalPromptPage::canAccess())
            ->url(fn (Analysis $record): ?string => $record->analysis_run_id === null ? null : FinalPromptPage::getUrl(['run' => $record->analysis_run_id]))
            ->openUrlInNewTab();
    }

    /**
     * Видимость — подсказка UI; fresh eligibility, идемпотентность и атомарный review/gold
     * принадлежат ReviewAnalysisAction под version/result locks.
     */
    private function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Проверено')
            ->color('success')
            ->authorize('update')
            ->requiresConfirmation()
            ->modalSubmitActionLabel('Подтвердить')
            ->modalCancelActionLabel('Отмена')
            ->visible(fn (Analysis $record): bool => $record->review_status !== ReviewStatus::Approved)
            ->action(function (Analysis $record): void {
                abort_unless(AnalysisResource::canEdit($record), 403);
                $changed = app(ReviewAnalysisAction::class)->approve(analysisId: $record->id, reviewerId: (int) Auth::id());
                $record->refresh();
                if (! $changed) {
                    Notification::make()->title('Анализ уже отмечен проверенным')->warning()->send();

                    return;
                }

                Notification::make()->title('Анализ отмечен проверенным')->success()->send();
            });
    }

    /**
     * Форма фиксирует структурированную коррекцию (`prc_ai_corrections`) — `field_path`
     * необязателен (весь документ, если не указан конкретный JSONPath); `hint` заполняется
     * позже (переформулировка для промта — вне этого action'а, `hint ?? content` на композиции).
     *
     * `prc_ai_corrections.document_type` — `NOT NULL`, а
     * `prc_ai_analyses.document_type` остаётся nullable (скрининг ещё не отработал) —
     * коррекция над анализом без вердикта скрининга недоступна: молчаливая подстановка
     * `unknown` соврала бы про вердикт.
     */
    private function rejectWithCorrectionAction(): Action
    {
        return Action::make('rejectWithCorrection')
            ->label('Отклонить с коррекцией')
            ->color('danger')
            ->authorize('update')
            ->visible(fn (Analysis $record): bool => $record->document_type !== null)
            ->modalSubmitActionLabel('Сохранить коррекцию')
            ->modalCancelActionLabel('Отмена')
            ->form([
                TextInput::make('field_path')
                    ->label('Поле (JSONPath)')
                    ->placeholder('Оставьте пустым — коррекция всего документа')
                    ->maxLength(255),
                Select::make('reason')
                    ->label('Причина исправления')
                    ->placeholder('Выберите значение')
                    ->required()
                    ->options(AdminPresentation::options(CorrectionReason::class)),
                Textarea::make('content')
                    ->label('Что не так')
                    ->required()
                    ->rows(4),
                Toggle::make('is_reusable')
                    ->label('Применять ко всем документам этого типа'),
            ])
            ->action(function (Analysis $record, array $data): void {
                abort_unless(AnalysisResource::canEdit($record), 403);
                $changed = app(ReviewAnalysisAction::class)->rejectWithCorrection(
                    analysisId: $record->id,
                    reviewerId: (int) Auth::id(),
                    correction: [
                        'field_path' => $data['field_path'] ?? null,
                        'reason' => $data['reason'],
                        'content' => $data['content'],
                        'is_reusable' => $data['is_reusable'] ?? false,
                    ],
                );
                $record->refresh();
                if (! $changed) {
                    Notification::make()->title('Для коррекции нужен успешно завершённый анализ с определённым типом документа')->danger()->send();

                    return;
                }

                Notification::make()->title('Коррекция сохранена')->success()->send();
            });
    }

    /**
     * Доступна для терминальных статусов (успех/провал) — `pending`/`running` уже обрабатываются
     * штатным job'ом, повторный диспатч поверх них бессмыслен.
     */
    private function rerunAction(): Action
    {
        return Action::make('rerun')
            ->label('Перезапустить разбор')
            ->color('warning')
            ->authorize('update')
            ->requiresConfirmation()
            ->modalSubmitActionLabel('Перезапустить')
            ->modalCancelActionLabel('Отмена')
            ->action(function (Analysis $record): void {
                abort_unless(AnalysisResource::canEdit($record), 403);
                $actor = Auth::id();
                abort_unless(is_int($actor), 403);
                try {
                    app(ManualDocumentAnalysis::class)->requestRoutedRerun($record, $actor);
                } catch (OperationDenied) {
                    Notification::make()
                        ->title('Повторный разбор недоступен: все маршруты ИИ сейчас исчерпаны или недоступны.')
                        ->warning()
                        ->send();

                    return;
                } catch (InvalidArgumentException $error) {
                    Notification::make()
                        ->title('Повторный разбор недоступен')
                        ->body($error->getMessage())
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()->title('Повторный разбор поставлен в очередь')->success()->send();
            });
    }
}
