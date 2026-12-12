<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Http\Controllers\Controller;
use App\Repositories\Procurement\Estimate\EstimateTableRepository;
use App\Services\Procurement\Estimate\EstimateWorkbook;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DownloadEstimateController extends Controller
{
    public function __construct(private EstimateTableRepository $records = new EstimateTableRepository) {}

    public function __invoke(int $estimate, EstimateWorkbook $export): StreamedResponse
    {
        abort_unless(EstimateResource::canViewAny(), 403);
        $record = $this->records->requireVisible(EstimateResource::ownerVisibilityQuery(), $estimate);
        abort_unless(EstimateResource::canView($record), 403);

        return response()->streamDownload(static function () use ($export, $record): void {
            $book = $export->build($record);
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, "Смета-{$estimate}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
