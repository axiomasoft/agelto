<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Pages;

use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Documents\DocumentReviewActions;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

final class ListDocuments extends ListRecords
{
    use GuardsDocumentReview;

    protected static string $resource = DocumentResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [DocumentReviewActions::upload()];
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
