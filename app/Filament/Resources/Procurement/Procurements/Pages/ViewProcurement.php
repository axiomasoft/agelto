<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Pages;

use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateExporter;
use App\Models\Procurement\Procurement;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        $title = $this->getRecordTitle();
        $text = $title instanceof Htmlable
            ? strip_tags($title->toHtml())
            : $title;

        return Str::limit($text, 60);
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
            Action::make('exportSummaryExcel')
                ->label('Экспорт сводки (Excel)')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->authorize(fn (): bool => ProcurementResource::canView($this->getRecord()) && EstimateResource::canViewAny())
                ->action(function (): StreamedResponse {
                    $record = $this->getRecord();
                    abort_unless(ProcurementResource::canView($record) && EstimateResource::canViewAny(), 403);
                    $binary = app(ProcurementEstimateExporter::class)->toXlsxBinary($record);

                    return response()->streamDownload(
                        static function () use ($binary): void {
                            echo $binary;
                        },
                        "procurement-{$record->id}-summary.xlsx",
                        ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                    );
                }),
            Action::make('exportSummaryJson')
                ->label('Экспорт сводки (JSON)')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->authorize(fn (): bool => ProcurementResource::canView($this->getRecord()) && EstimateResource::canViewAny())
                ->action(function (): StreamedResponse {
                    $record = $this->getRecord();
                    abort_unless(ProcurementResource::canView($record) && EstimateResource::canViewAny(), 403);
                    $json = app(ProcurementEstimateExporter::class)->toJson($record);

                    return response()->streamDownload(
                        static function () use ($json): void {
                            echo $json;
                        },
                        "procurement-{$record->id}-summary.json",
                        ['Content-Type' => 'application/json; charset=UTF-8'],
                    );
                }),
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
