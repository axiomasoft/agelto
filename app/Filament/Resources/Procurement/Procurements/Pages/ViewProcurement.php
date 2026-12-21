<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Pages;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Intelligence\Package\PackageSnapshot;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateExporter;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Intelligence\Package\PackageReadRepository;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** @extends ViewRecord<Procurement> */
class ViewProcurement extends ViewRecord
{
    public const int PACKAGE_PAGE_SIZE = 20;

    protected static string $resource = ProcurementResource::class;

    public int $packageOffset = 0;

    public ?string $packageCompositionKey = null;

    public bool $packageHeadChanged = false;

    private ?PackageSnapshot $memoizedPackageSnapshot = null;

    private bool $packageSnapshotLoaded = false;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $snapshot = $this->packageSnapshot();
        $this->packageCompositionKey = $snapshot?->compositionKey;
    }

    public function packageSnapshot(): ?PackageSnapshot
    {
        if ($this->packageSnapshotLoaded) {
            return $this->memoizedPackageSnapshot;
        }

        $this->packageSnapshotLoaded = true;
        $record = $this->getRecord();

        if (! $record->exists || $record->id === null || ! ProcurementResource::canView($record) || ! self::canViewDocuments()) {
            return $this->memoizedPackageSnapshot = null;
        }

        $scope = new PackageReadScope(
            procurements: ProcurementResource::ownerVisibilityQuery(),
            documents: DocumentResource::ownerVisibilityQuery(),
            analyses: self::canViewAnalyses() ? AnalysisResource::ownerVisibilityQuery() : null,
            estimates: self::canViewEstimates() ? EstimateResource::ownerVisibilityQuery() : null,
        );

        try {
            return $this->memoizedPackageSnapshot = app(PackageReadRepository::class)
                ->forProcurement($scope, (int) $record->getKey());
        } catch (AuthorizationException) {
            return $this->memoizedPackageSnapshot = null;
        }
    }

    public function nextPackagePage(): void
    {
        $record = $this->getRecord();
        abort_unless(ProcurementResource::canView($record) && self::canViewDocuments(), 403);

        $snapshot = $this->reloadPackageSnapshotForNavigation();
        if ($snapshot === null) {
            return;
        }

        if ($this->packageHeadChanged) {
            return;
        }

        $nextOffset = $this->packageOffset + self::PACKAGE_PAGE_SIZE;
        if ($nextOffset < count($snapshot->documents)) {
            $this->packageOffset = $nextOffset;
        }
    }

    public function previousPackagePage(): void
    {
        $record = $this->getRecord();
        abort_unless(ProcurementResource::canView($record) && self::canViewDocuments(), 403);

        $snapshot = $this->reloadPackageSnapshotForNavigation();
        if ($snapshot === null) {
            return;
        }

        if ($this->packageHeadChanged) {
            return;
        }

        $this->packageOffset = max(0, $this->packageOffset - self::PACKAGE_PAGE_SIZE);
    }

    private function reloadPackageSnapshotForNavigation(): ?PackageSnapshot
    {
        $this->memoizedPackageSnapshot = null;
        $this->packageSnapshotLoaded = false;

        $snapshot = $this->packageSnapshot();
        if ($snapshot === null) {
            $this->packageOffset = 0;
            $this->packageCompositionKey = null;
            $this->packageHeadChanged = false;

            return null;
        }

        if ($this->packageCompositionKey !== null && $this->packageCompositionKey !== $snapshot->compositionKey) {
            $this->packageCompositionKey = $snapshot->compositionKey;
            $this->packageOffset = 0;
            $this->packageHeadChanged = true;

            return $snapshot;
        }

        $this->packageCompositionKey = $snapshot->compositionKey;
        $this->packageHeadChanged = $snapshot->isStale();

        return $snapshot;
    }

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
                ->authorize(fn (): bool => ProcurementResource::canView($this->getRecord()) && self::canViewEstimates())
                ->action(function (): StreamedResponse {
                    $record = $this->getRecord();
                    abort_unless(ProcurementResource::canView($record) && self::canViewEstimates(), 403);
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
                ->authorize(fn (): bool => ProcurementResource::canView($this->getRecord()) && self::canViewEstimates())
                ->action(function (): StreamedResponse {
                    $record = $this->getRecord();
                    abort_unless(ProcurementResource::canView($record) && self::canViewEstimates(), 403);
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

    private static function canViewDocuments(): bool
    {
        return DocumentResource::canViewAny() && DocumentResource::getAuthorizationResponse('view')->allowed();
    }

    private static function canViewAnalyses(): bool
    {
        return AnalysisResource::canViewAny() && AnalysisResource::getAuthorizationResponse('view')->allowed();
    }

    private static function canViewEstimates(): bool
    {
        return EstimateResource::canViewAny() && EstimateResource::getAuthorizationResponse('view')->allowed();
    }
}
