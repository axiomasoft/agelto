<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Pages;

use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Documents\DocumentReviewActions;
use App\Guards\Admin\Permissions\Procurement\ControlScopePermission;
use App\Models\User;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

final class ListDocuments extends ListRecords
{
    use GuardsDocumentReview;

    protected static string $resource = DocumentResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            DocumentReviewActions::upload(),
            Action::make('storageReport')->label('Хранилище и карантин')->color('gray')
                ->authorize(self::canInspectStorage(...))
                ->action(static function (): void {
                    abort_unless(self::canInspectStorage(), 403);
                    $state = app(DocumentBackpressure::class)->snapshot(report: true);
                    $limit = config()->integer('documents.backpressure.quarantine_bytes');
                    $reason = match ($state->reason('download')) {
                        'paused' => 'пауза',
                        'quarantine_full' => 'карантин заполнен',
                        'inodes' => 'мало свободных inode',
                        'bytes' => 'достигнут порог диска',
                        'capacity_unknown' => 'нет данных о свободном месте',
                        'downloaded', 'prepared', 'slots' => 'заполнен буфер',
                        null => 'буфер не заполнен',
                        default => 'ограничена',
                    };
                    $bytes = static fn (int $value): string => number_format($value, 0, ',', ' ').' Б';
                    Notification::make()->title('Хранилище документов')
                        ->body('Учтённые объекты и резервы — '.$bytes($state->bytes).'. Карантин — '.$bytes($state->quarantineBytes)
                            .($limit > 0 ? ' из '.$bytes($limit) : ' (лимит отключён)')
                            .'. Ожидают подготовки — '.$state->downloaded.', анализа — '.$state->prepared.'. Загрузка — '.$reason.'.')
                        ->persistent()->send();
                }),
        ];
    }

    private static function canInspectStorage(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && DocumentResource::canViewAny()
            && $actor->hasPermission(ControlScopePermission::ViewAny, panelId: 'admin');
    }

    public function getTitle(): string
    {
        return 'Документы закупок';
    }

    public function getSubheading(): string
    {
        return 'Файлы из карточек закупок. Откройте документ, чтобы скачать файл, запустить анализ или посмотреть его результаты.';
    }
}
