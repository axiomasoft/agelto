<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\DatasetExamples\Pages;

use App\Filament\Resources\Procurement\Ai\DatasetExamples\DatasetExampleResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListDatasetExamples extends ListRecords
{
    protected static string $resource = DatasetExampleResource::class;

    public function getTitle(): string|Htmlable
    {
        return DatasetExampleResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Подтверждённые эталонные ответы, с которыми сравниваются результаты работы ИИ.';
    }
}
