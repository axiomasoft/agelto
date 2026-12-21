<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Demand;

use App\Dto\Procurement\Intelligence\Demand\DemandEstimateRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandExportRow;
use App\Dto\Procurement\Intelligence\Demand\DemandLedger;
use App\Dto\Procurement\Intelligence\Demand\DemandQuantityTotal;
use App\Dto\Procurement\Intelligence\Demand\EstimateDuplicateCluster;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Models\Procurement\Procurement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Безопасный экспорт ведомости потребности в JSON и XLSX (05.1, S05).
 *
 * Гарантирует:
 * - 4 листа ведомости: «Подтверждённое», «Нормативные ресурсы», «Нужно уточнить», «Источники»;
 * - 0 formula injection: все ячейки (включая `=1+1`, `+cmd`, `-1`, `@SUM`) пишутся строго
 *   как `DataType::TYPE_STRING`;
 * - скрытие `document_title` (`null` в JSON / `''` в XLSX) без `DocumentPermission::View`
 *   (даже если выдано `DocumentPermission::ViewAny`).
 */
final readonly class DemandRegistryExporter
{
    /** @var list<string> */
    private const array LINE_SHEET_HEADERS = [
        'ID сметы',
        'Номер сметы',
        'Уровень сметы',
        'Формат источника',
        'Статус кластера',
        'Документ',
        'Позиция',
        'Код / шифр',
        'Наименование',
        'Вид спроса',
        'Подвид спроса',
        'Базис количества',
        'Исходное кол-во',
        'Исходная ед. изм.',
        'Норм. кол-во',
        'Код ОКЕИ / SI',
        'База SI',
        'Значение в SI',
        'Вычитаемый',
        'В итоге поставки',
        'Цена текущая',
        'Сумма текущая',
        'Валюта',
        'Вид работ',
        'Причина уточнения',
    ];

    /** @var list<string> */
    private const array SOURCE_SHEET_HEADERS = [
        'ID сметы',
        'Номер сметы',
        'Название сметы',
        'Уровень сметы',
        'Формат источника',
        'Приоритет формата',
        'Ключ кластера',
        'Статус кластера',
        'Каноническая смета',
        'duplicate_of_estimate_id',
        'Причина спора',
        'ID документа',
        'Документ',
        'Валюта',
        'Сумма сметы',
        'Учтена в денежном итоге ЛСР',
        'Позиций',
        'Ресурсов',
    ];

    public function __construct(
        private DemandLedgerBuilder $builder = new DemandLedgerBuilder,
    ) {}

    /**
     * @throws AuthorizationException
     */
    public function toJson(Procurement $procurement, ?User $actor = null): string
    {
        $this->authorize($procurement);
        $ledger = $this->builder->buildForProcurement($procurement->id, actor: $actor);

        return $this->exportLedgerToJson($ledger, $actor);
    }

    /**
     * @throws AuthorizationException
     */
    public function toXlsxBinary(Procurement $procurement, ?User $actor = null): string
    {
        $this->authorize($procurement);
        $ledger = $this->builder->buildForProcurement($procurement->id, actor: $actor);

        return $this->exportLedgerToXlsxBinary($ledger, $actor);
    }

    public function canViewDocumentTitles(?User $actor = null): bool
    {
        $user = $actor ?? Auth::user();

        return $user instanceof User && $user->hasPermission(DocumentPermission::View);
    }

    /**
     * @return array{
     *     confirmed: list<DemandExportRow>,
     *     normative_resources: list<DemandExportRow>,
     *     needs_clarification: list<DemandExportRow>,
     * }
     */
    public function buildLineRows(DemandLedger $ledger, ?User $actor = null, ?bool $allowDocumentTitles = null): array
    {
        $canViewTitles = $allowDocumentTitles ?? $this->canViewDocumentTitles($actor);

        $confirmed = [];
        $normative = [];
        $clarification = [];

        foreach ($ledger->lines as $line) {
            $row = DemandExportRow::fromDemandLine($line, $canViewTitles);
            match ($line->bucket) {
                DemandSheetBucket::Confirmed => $confirmed[] = $row,
                DemandSheetBucket::NormativeResources => $normative[] = $row,
                DemandSheetBucket::NeedsClarification => $clarification[] = $row,
                DemandSheetBucket::Sources => null,
            };
        }

        return [
            'confirmed' => $confirmed,
            'normative_resources' => $normative,
            'needs_clarification' => $clarification,
        ];
    }

    public function exportLedgerToJson(DemandLedger $ledger, ?User $actor = null, ?bool $allowDocumentTitles = null): string
    {
        $canViewTitles = $allowDocumentTitles ?? $this->canViewDocumentTitles($actor);
        $rows = $this->buildLineRows($ledger, $actor, $canViewTitles);
        $sources = $this->buildSourceRows($ledger, $canViewTitles);

        $payload = [
            'procurement_id' => $ledger->procurementId,
            'document_titles_visible' => $canViewTitles,
            'summary' => [
                'lsr_money_totals_by_currency' => $ledger->lsrMoneyTotalsByCurrency,
                'summary_level_totals_by_currency' => $ledger->summaryLevelTotalsByCurrency,
                'object_level_totals_by_currency' => $ledger->objectLevelTotalsByCurrency,
                'supply_quantity_totals' => array_map(
                    static fn (DemandQuantityTotal $total): array => $total->toArray(),
                    $ledger->supplyQuantityTotalsByDimension,
                ),
                'counts' => [
                    'confirmed' => count($rows['confirmed']),
                    'normative_resources' => count($rows['normative_resources']),
                    'needs_clarification' => count($rows['needs_clarification']),
                    'sources' => count($sources),
                    'clusters' => count($ledger->clusters),
                    'disputed_clusters' => count($ledger->disputedClusters()),
                ],
            ],
            'clusters' => array_map(
                static fn (EstimateDuplicateCluster $cluster): array => $cluster->toArray(),
                $ledger->clusters,
            ),
            'sheets' => [
                DemandSheetBucket::Confirmed->value => array_map(
                    static fn (DemandExportRow $row): array => $row->toArray(),
                    $rows['confirmed'],
                ),
                DemandSheetBucket::NormativeResources->value => array_map(
                    static fn (DemandExportRow $row): array => $row->toArray(),
                    $rows['normative_resources'],
                ),
                DemandSheetBucket::NeedsClarification->value => array_map(
                    static fn (DemandExportRow $row): array => $row->toArray(),
                    $rows['needs_clarification'],
                ),
                DemandSheetBucket::Sources->value => $sources,
            ],
        ];

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function exportLedgerToXlsxBinary(DemandLedger $ledger, ?User $actor = null, ?bool $allowDocumentTitles = null): string
    {
        $canViewTitles = $allowDocumentTitles ?? $this->canViewDocumentTitles($actor);
        $rows = $this->buildLineRows($ledger, $actor, $canViewTitles);
        $sources = $this->buildSourceRows($ledger, $canViewTitles);

        $spreadsheet = new Spreadsheet;

        $confirmedSheet = $spreadsheet->getActiveSheet();
        $this->populateLineSheet($confirmedSheet, DemandSheetBucket::Confirmed->sheetTitle(), $rows['confirmed']);

        $normativeSheet = $spreadsheet->createSheet();
        $this->populateLineSheet($normativeSheet, DemandSheetBucket::NormativeResources->sheetTitle(), $rows['normative_resources']);

        $clarificationSheet = $spreadsheet->createSheet();
        $this->populateLineSheet($clarificationSheet, DemandSheetBucket::NeedsClarification->sheetTitle(), $rows['needs_clarification']);

        $sourcesSheet = $spreadsheet->createSheet();
        $this->populateSourceSheet($sourcesSheet, DemandSheetBucket::Sources->sheetTitle(), $sources);

        $writer = new Xlsx($spreadsheet);
        try {
            ob_start();
            try {
                $writer->save('php://output');
                $binary = (string) ob_get_clean();
            } catch (\Throwable $failure) {
                ob_end_clean();

                throw $failure;
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $binary;
    }

    /**
     * @param  list<DemandExportRow>  $rows
     */
    private function populateLineSheet(Worksheet $sheet, string $title, array $rows): void
    {
        $sheet->setTitle($title);
        $this->writeStringRow($sheet, 1, self::LINE_SHEET_HEADERS);

        foreach ($rows as $index => $row) {
            $this->writeStringRow($sheet, $index + 2, $row->toSpreadsheetCells());
        }
    }

    /**
     * @param  list<array{
     *     estimate_id: int,
     *     estimate_number: ?string,
     *     title: string,
     *     estimate_level: string,
     *     source_format: string,
     *     format_priority: int,
     *     cluster_key: string,
     *     cluster_status: string,
     *     canonical_estimate_id: ?int,
     *     duplicate_of_estimate_id: ?int,
     *     dispute_reason: ?string,
     *     document_id: ?int,
     *     document_title: ?string,
     *     currency: string,
     *     total_amount: ?string,
     *     included_in_lsr_money_total: bool,
     *     items_count: int,
     *     resources_count: int,
     * }>  $sources
     */
    private function populateSourceSheet(Worksheet $sheet, string $title, array $sources): void
    {
        $sheet->setTitle($title);
        $this->writeStringRow($sheet, 1, self::SOURCE_SHEET_HEADERS);

        foreach ($sources as $index => $source) {
            $this->writeStringRow($sheet, $index + 2, [
                (string) $source['estimate_id'],
                $source['estimate_number'] ?? '',
                $source['title'],
                $source['estimate_level'],
                $source['source_format'],
                (string) $source['format_priority'],
                $source['cluster_key'],
                $source['cluster_status'],
                $source['canonical_estimate_id'] !== null ? (string) $source['canonical_estimate_id'] : '',
                $source['duplicate_of_estimate_id'] !== null ? (string) $source['duplicate_of_estimate_id'] : '',
                $source['dispute_reason'] ?? '',
                $source['document_id'] !== null ? (string) $source['document_id'] : '',
                $source['document_title'] ?? '',
                $source['currency'],
                $source['total_amount'] ?? '',
                $source['included_in_lsr_money_total'] ? 'Да' : 'Нет',
                (string) $source['items_count'],
                (string) $source['resources_count'],
            ]);
        }
    }

    /**
     * @param  list<string>  $cells
     */
    private function writeStringRow(Worksheet $sheet, int $rowNumber, array $cells): void
    {
        foreach ($cells as $colIndex => $value) {
            $colLetter = Coordinate::stringFromColumnIndex($colIndex + 1);
            $sheet->setCellValueExplicit($colLetter.$rowNumber, $value, DataType::TYPE_STRING);
        }
    }

    /**
     * @return list<array{
     *     estimate_id: int,
     *     estimate_number: ?string,
     *     title: string,
     *     estimate_level: string,
     *     source_format: string,
     *     format_priority: int,
     *     cluster_key: string,
     *     cluster_status: string,
     *     canonical_estimate_id: ?int,
     *     duplicate_of_estimate_id: ?int,
     *     dispute_reason: ?string,
     *     document_id: ?int,
     *     document_title: ?string,
     *     currency: string,
     *     total_amount: ?string,
     *     included_in_lsr_money_total: bool,
     *     items_count: int,
     *     resources_count: int,
     * }>
     */
    private function buildSourceRows(DemandLedger $ledger, bool $allowDocumentTitles): array
    {
        $rows = [];
        foreach ($ledger->sources as $source) {
            $rows[] = $this->formatSourceRow($ledger, $source, $allowDocumentTitles);
        }

        return $rows;
    }

    /**
     * @return array{
     *     estimate_id: int,
     *     estimate_number: ?string,
     *     title: string,
     *     estimate_level: string,
     *     source_format: string,
     *     format_priority: int,
     *     cluster_key: string,
     *     cluster_status: string,
     *     canonical_estimate_id: ?int,
     *     duplicate_of_estimate_id: ?int,
     *     dispute_reason: ?string,
     *     document_id: ?int,
     *     document_title: ?string,
     *     currency: string,
     *     total_amount: ?string,
     *     included_in_lsr_money_total: bool,
     *     items_count: int,
     *     resources_count: int,
     * }
     */
    private function formatSourceRow(DemandLedger $ledger, DemandEstimateRecord $source, bool $allowDocumentTitles): array
    {
        $cluster = $ledger->clusterForEstimate($source->id);
        $clusterStatus = $cluster !== null ? $cluster->statusFor($source->id) : DuplicateClusterStatus::Canonical;
        $includedInMoney = $clusterStatus === DuplicateClusterStatus::Canonical
            && $source->estimateLevel === EstimateLevel::Local
            && ! DemandLedgerBuilder::isOfferExampleEstimate($source)
            && $source->totalAmount !== null;

        return [
            'estimate_id' => $source->id,
            'estimate_number' => $source->estimateNumber,
            'title' => $source->title,
            'estimate_level' => $source->estimateLevel->value,
            'source_format' => $source->sourceFormat->value,
            'format_priority' => $source->sourceFormat->priority(),
            'cluster_key' => $cluster !== null ? $cluster->clusterKey : $source->estimateLevel->value.':canonical:'.$source->id,
            'cluster_status' => $clusterStatus->value,
            'canonical_estimate_id' => $cluster?->canonicalEstimateId,
            'duplicate_of_estimate_id' => $source->duplicateOfEstimateId,
            'dispute_reason' => $cluster?->disputeReason,
            'document_id' => $source->documentId,
            'document_title' => $allowDocumentTitles ? $source->documentTitle : null,
            'currency' => $source->currency,
            'total_amount' => $source->totalAmount,
            'included_in_lsr_money_total' => $includedInMoney,
            'items_count' => $source->effectiveItemCount(),
            'resources_count' => $source->totalResourceCount(),
        ];
    }

    /**
     * @throws AuthorizationException
     */
    private function authorize(Procurement $procurement): void
    {
        if (! ProcurementResource::canView($procurement) || ! EstimateResource::canViewAny()) {
            throw new AuthorizationException('Недостаточно прав для экспорта ведомости потребности закупки.');
        }
    }
}
