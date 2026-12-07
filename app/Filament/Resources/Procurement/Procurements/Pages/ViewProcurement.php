<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Pages;

use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Models\Procurement\Procurement;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/** @extends ViewRecord<Procurement> */
class ViewProcurement extends ViewRecord
{
    protected static string $resource = ProcurementResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): string
    {
        return 'О закупке';
    }

    public function getBreadcrumb(): string
    {
        return Str::limit((string) $this->getRecordTitle(), 60);
    }

    public function getSubheading(): ?string
    {
        $record = $this->getRecord();
        $parts = array_filter([
            filled($record->source_identity_value) ? "№ {$record->source_identity_value}" : null,
            $record->registry?->name,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openOnPlatform')
                ->label('Открыть на площадке')
                ->icon(Heroicon::ArrowTopRightOnSquare)
                ->color('gray')
                ->url(fn (): ?string => ProcurementResource::externalCardUrl($this->getRecord()))
                ->openUrlInNewTab()
                ->visible(fn (): bool => ProcurementResource::externalCardUrl($this->getRecord()) !== null),
        ];
    }
}
