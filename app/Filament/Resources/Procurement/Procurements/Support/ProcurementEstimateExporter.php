<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Support;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Procurement;
use Illuminate\Auth\Access\AuthorizationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Exports canonical procurement estimate summaries to JSON and Excel (.xlsx).
 */
final readonly class ProcurementEstimateExporter
{
    public function __construct(private ProcurementEstimateSummaryService $summaries) {}

    public function toJson(Procurement $procurement): string
    {
        $this->authorize($procurement);
        $summary = $this->summaries->summarize($procurement);

        $payload = [
            'procurement' => [
                'id' => $procurement->id,
                'uuid' => $procurement->uuid,
                'source_identity_value' => $procurement->source_identity_value,
                'title' => $procurement->title,
                'currency' => $summary['currency'],
                'initial_price' => $summary['initial_price'],
            ],
            'summary' => [
                'canonical_total' => $summary['canonical_total'],
                'canonical_totals_by_currency' => $summary['canonical_totals_by_currency'],
                'incomplete_currencies' => $summary['incomplete_currencies'],
                'comparable_currency_total' => $summary['comparable_currency_total'],
                'variance_amount' => $summary['variance_amount'],
                'variance_percent' => $summary['variance_percent'],
                'included_count' => $summary['included_count'],
                'excluded_duplicate_count' => $summary['excluded_duplicate_count'],
                'excluded_vor_count' => $summary['excluded_vor_count'],
                'excluded_ks3_count' => $summary['excluded_ks3_count'],
                'discrepancy_flagged_count' => $summary['discrepancy_flagged_count'],
                'tax_regimes' => array_map(static fn (TaxRegime $regime): string => $regime->value, $summary['tax_regimes']),
                'track_counts' => $summary['track_counts'],
                'dedup_documents_count' => $summary['dedup_documents_count'],
                'reused_documents_count' => $summary['reused_documents_count'],
                'prepare_reused_documents_count' => $summary['prepare_reused_documents_count'],
                'analysis_reused_documents_count' => $summary['analysis_reused_documents_count'],
            ],
            'estimates' => $summary['estimates'],
        ];

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function toXlsxBinary(Procurement $procurement): string
    {
        $this->authorize($procurement);
        $summary = $this->summaries->summarize($procurement);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Сводка');

        $totalsByCurrency = $summary['canonical_totals_by_currency'];
        $incompleteSet = array_flip($summary['incomplete_currencies']);
        $canonicalTotalLabel = $summary['canonical_total'];
        if ($canonicalTotalLabel === null && ($totalsByCurrency !== [] || $summary['incomplete_currencies'] !== [])) {
            $parts = [];
            foreach ($totalsByCurrency as $cur => $amt) {
                $parts[] = isset($incompleteSet[$cur]) ? "{$cur}: {$amt} (неполный)" : "{$cur}: {$amt}";
            }
            foreach ($summary['incomplete_currencies'] as $cur) {
                if (! isset($totalsByCurrency[$cur])) {
                    $parts[] = "{$cur}: неполный";
                }
            }
            $canonicalTotalLabel = implode('; ', $parts);
        }

        $rows = [
            ['Закупка', $procurement->title],
            ['Реестровый номер', $procurement->source_identity_value],
            ['НМЦК ЕИС ('.$summary['currency'].')', $summary['initial_price'] ?? '—'],
            ['Итого по сметам (без дублей/ВОР/КС-3)', $canonicalTotalLabel ?? '—'],
        ];
        foreach ($totalsByCurrency as $cur => $amt) {
            $label = isset($incompleteSet[$cur]) ? "Итого по валюте ({$cur}, неполный)" : "Итого по валюте ({$cur})";
            $rows[] = [$label, $amt];
        }
        foreach ($summary['incomplete_currencies'] as $cur) {
            if (! isset($totalsByCurrency[$cur])) {
                $rows[] = ["Итого по валюте ({$cur}, неполный)", '—'];
            }
        }
        $rows = [
            ...$rows,
            ['Отклонение от НМЦК', $summary['variance_amount'] ?? '—'],
            ['Отклонение от НМЦК, %', $summary['variance_percent'] !== null ? $summary['variance_percent'].'%' : '—'],
            ['Учтено смет', $summary['included_count']],
            ['Исключено дублей', $summary['excluded_duplicate_count']],
            ['Исключено ВОР', $summary['excluded_vor_count']],
            ['Исключено КС-3', $summary['excluded_ks3_count']],
            ['Смет с расхождением арифметики', $summary['discrepancy_flagged_count']],
            ['Налоговые режимы (425-ФЗ)', implode(', ', array_map(
                static fn (TaxRegime $regime): string => AdminPresentation::label(TaxRegime::class, $regime),
                $summary['tax_regimes'],
            )) ?: '—'],
        ];

        foreach ($rows as $rowIdx => $pair) {
            $line = $rowIdx + 1;
            $sheet->setCellValueExplicit('A'.$line, (string) $pair[0], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$line, (string) $pair[1], DataType::TYPE_STRING);
        }

        $estimatesSheet = $spreadsheet->createSheet();
        $estimatesSheet->setTitle('Сметы');
        $headers = ['ID', 'Название', 'Номер сметы', 'Документ', 'Сумма', 'Валюта', 'Учтена в итоге', 'Причина исключения', 'Проверка', 'Налоговый режим'];
        foreach ($headers as $colIdx => $header) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx + 1);
            $estimatesSheet->setCellValueExplicit($colLetter.'1', $header, DataType::TYPE_STRING);
        }

        foreach ($summary['estimates'] as $idx => $est) {
            $line = $idx + 2;
            $estimatesSheet->setCellValueExplicit('A'.$line, (string) $est['id'], DataType::TYPE_NUMERIC);
            $estimatesSheet->setCellValueExplicit('B'.$line, $est['title'], DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('C'.$line, $est['estimate_number'] ?? '', DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('D'.$line, $est['document_title'] ?? '', DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('E'.$line, $est['total_amount'] ?? '', DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('F'.$line, $est['currency'], DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('G'.$line, $est['included_in_total'] ? 'Да' : 'Нет', DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('H'.$line, $est['exclusion_reason'] ?? '', DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('I'.$line, AdminPresentation::label(EstimateValidationStatus::class, $est['validation_status']), DataType::TYPE_STRING);
            $estimatesSheet->setCellValueExplicit('J'.$line, $est['tax_regime'] !== null ? AdminPresentation::label(TaxRegime::class, $est['tax_regime']) : '', DataType::TYPE_STRING);
        }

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

    private function authorize(Procurement $procurement): void
    {
        if (! ProcurementResource::canView($procurement) || ! EstimateResource::canViewAny()) {
            throw new AuthorizationException('Недостаточно прав для экспорта сводки смет закупки.');
        }
    }
}
