<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Ai\Reuse\EstimateSourceRows;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use ControLlm\Application\Schema\CanonicalJson;

/** Перенос одной сметы. Карты локальных ключей не переживают вызов make(). */
final readonly class ReusedEstimateFactory
{
    public const string PROVENANCE_KIND = 'reused_content_hash';

    public function __construct(
        private ProcessUuid $source,
        private int $sourceVersionId,
        private AnalysisRunSnapshot $target,
        private PreparedAnalysisCandidate $candidate,
    ) {}

    public function make(EstimateSourceRows $rows): ?CanonicalEstimateDocument
    {
        $sectionIdToPosition = ReusedEstimateLinks::sectionPositions($rows->sections);
        $totalNodes = ReusedEstimateLinks::totalNodes($rows->totals);
        if ($sectionIdToPosition === null || $totalNodes === null) {
            return null;
        }

        $sectionRows = [];
        $subsectionRows = [];
        foreach ($rows->sections as $sec) {
            $parentId = $sec->nullableInt('parent_id');
            $section = [
                'position' => $sec->int('position'),
                'title' => $sec->string('title'),
                ...$this->provenance($sec),
            ];
            if ($parentId === null) {
                $sectionRows[] = ['parent_id' => null, ...$section];
            } else {
                $subsectionRows[] = ['parent_position' => $sectionIdToPosition[$parentId], ...$section];
            }
        }

        $types = $this->workTypes($rows->workTypes);
        if ($types === null) {
            return null;
        }
        [$workTypeRows, $workTypeIdToTitle] = $types;

        $itemRows = [];
        $itemIdToRowIndex = [];
        foreach ($rows->items as $item) {
            $rowIndex = $item->int('row_index');
            if ($rows->resources !== []) {
                $itemIdToRowIndex[$item->int('id')] = $rowIndex;
            }
            $sectionId = $item->nullableInt('section_id');
            $wtId = $item->nullableInt('work_type_id');
            if (($sectionId !== null && ! isset($sectionIdToPosition[$sectionId]))
                || ($wtId !== null && ! isset($workTypeIdToTitle[$wtId]))) {
                return null;
            }
            $itemRows[] = [
                'row_index' => $rowIndex,
                'section_position' => $sectionId === null ? null : $sectionIdToPosition[$sectionId],
                'work_type_name' => $wtId === null ? null : $workTypeIdToTitle[$wtId],
                'columns' => $this->itemColumns($item),
            ];
        }

        $resourceRows = [];
        foreach ($rows->resources as $res) {
            $itemId = $res->int('item_id');
            if (! isset($itemIdToRowIndex[$itemId])) {
                return null;
            }
            $resourceRows[] = $this->resource($res, $itemIdToRowIndex[$itemId]);
        }

        $totalRows = [];
        foreach ($rows->totals as $tot) {
            $totalRows[] = [
                'position' => $tot->int('position'),
                'label' => $tot->string('label'),
                'kind' => $tot->nullableString('kind'),
                'rate' => $tot->nullableString('rate'),
                'amount' => $tot->nullableString('amount'),
                'chapter_number' => $tot->nullableInt('chapter_number'),
                ...$totalNodes[$tot->int('id')],
                ...$this->provenance($tot),
            ];
        }

        return new CanonicalEstimateDocument(
            header: $this->header($rows->header),
            sections: $sectionRows,
            subsections: $subsectionRows,
            workTypes: array_values($workTypeRows),
            items: $itemRows,
            resources: $resourceRows,
            totals: $totalRows,
            rawResult: $rows->header->nullableString('raw_result'),
        );
    }

    /** @return array<string,mixed> */
    private function header(LedgerRow $estRow): array
    {
        $ordinal = $estRow->int('ordinal');

        return [
            'uuid' => ProcessUuid::derived('reused-estimate:'.$this->target->id->value.':'.$ordinal)->value,
            'analysis_id' => null,
            'analysis_run_id' => $this->target->id->value,
            'document_version_id' => $this->target->documentVersionId,
            'procurement_id' => $this->candidate->procurementId,
            'platform_id' => $this->candidate->platformId,
            'ordinal' => $ordinal,
            'estimate_number' => $estRow->nullableString('estimate_number'),
            'currency' => $estRow->nullableString('currency'),
            'base_year' => $estRow->nullableInt('base_year'),
            'price_level' => $estRow->nullableString('price_level'),
            'regulatory_base' => $estRow->nullableString('regulatory_base'),
            'calc_method' => $estRow->nullableString('calc_method'),
            'tax_regime' => $estRow->nullableString('tax_regime'),
            'document_number' => $estRow->nullableString('document_number'),
            'document_date' => $estRow->nullableString('document_date'),
            'period_start' => $estRow->nullableString('period_start'),
            'period_end' => $estRow->nullableString('period_end'),
            'passport' => $estRow->nullableString('passport'),
            'rows_expected' => $estRow->nullableInt('rows_expected'),
            'rows_extracted' => $estRow->nullableInt('rows_extracted'),
            'validation_status' => $estRow->string('validation_status'),
            'validation_notes' => $estRow->nullableString('validation_notes'),
            'source_sheet_name' => $estRow->nullableString('source_sheet_name'),
            'source_row_start' => $estRow->nullableInt('source_row_start'),
            'source_row_end' => $estRow->nullableInt('source_row_end'),
            'source_page_start' => $estRow->nullableInt('source_page_start'),
            'source_page_end' => $estRow->nullableInt('source_page_end'),
            'raw_result_disk' => $estRow->nullableString('raw_result_disk'),
            'raw_result_ref' => $estRow->nullableString('raw_result_ref'),
            'total_amount' => $estRow->nullableString('total_amount'),
            'labor_hours_workers' => $estRow->nullableString('labor_hours_workers'),
            'labor_hours_machinists' => $estRow->nullableString('labor_hours_machinists'),
            ...$this->provenance(
                $estRow,
                $this->target->recipe->arithmetic->verifierVersion ?? EstimateArithmeticVerifier::VERSION,
            ),
        ];
    }

    /**
     * @param  list<LedgerRow>  $types
     * @return array{array<array-key,array<string,mixed>>,array<int,string>}|null
     */
    private function workTypes(array $types): ?array
    {
        $workTypeRows = [];
        $workTypeIdToTitle = [];
        foreach ($types as $wt) {
            $wtId = $wt->int('id');
            $title = $wt->string('title');
            // EstimateWriter связывает позиции с плоским списком видов работ по названию.
            if ($title === '' || isset($workTypeRows[$title]) || $wt->nullableInt('parent_id') !== null) {
                return null;
            }
            $rates = [];
            foreach (['overhead_rate', 'overhead_rate_curr', 'profit_rate', 'profit_rate_curr'] as $column) {
                $rate = $wt->nullableString($column);
                // PostgreSQL допускает NaN в numeric, пакетная запись требует десятичную строку.
                if ($rate !== null && ! is_numeric($rate)) {
                    return null;
                }
                $rates[$column] = $rate;
            }
            $workTypeIdToTitle[$wtId] = $title;
            $workTypeRows[$title] = [
                'position' => $wt->int('position'),
                'title' => $title,
                'overhead_code' => $wt->nullableString('overhead_code'),
                'profit_code' => $wt->nullableString('profit_code'),
                ...$rates,
            ];
        }

        return [$workTypeRows, $workTypeIdToTitle];
    }

    /** @return array<string,mixed> */
    private function itemColumns(LedgerRow $item): array
    {
        return [
            'code' => $item->nullableString('code'),
            'name' => $item->string('name'),
            'unit' => $item->nullableString('unit'),
            'unit_base' => $item->nullableString('unit_base'),
            'unit_multiplier' => $item->nullableString('unit_multiplier'),
            'quantity' => $item->nullableString('quantity'),
            'unit_price_base' => $item->nullableString('unit_price_base'),
            'unit_price_curr' => $item->nullableString('unit_price_curr'),
            'total_price_base' => $item->nullableString('total_price_base'),
            'total_price_curr' => $item->nullableString('total_price_curr'),
            'index_code' => $item->nullableString('index_code'),
            'index_value' => $item->nullableString('index_value'),
            'source_position_number' => $item->nullableString('source_position_number'),
            'attributes' => $item->nullableString('attributes'),
            'quality' => $item->nullableString('quality'),
            ...$this->provenance($item),
        ];
    }

    /** @return array{row_index:int, ...<string,mixed>} */
    private function resource(LedgerRow $res, int $index): array
    {
        return [
            'row_index' => $index,
            'resource_type' => $res->string('resource_type'),
            'code' => $res->nullableString('code'),
            'name' => $res->string('name'),
            'unit' => $res->nullableString('unit'),
            'unit_base' => $res->nullableString('unit_base'),
            'unit_multiplier' => $res->nullableString('unit_multiplier'),
            'quantity' => $res->nullableString('quantity'),
            'price_base' => $res->nullableString('price_base'),
            'price_curr' => $res->nullableString('price_curr'),
            'index_code' => $res->nullableString('index_code'),
            'index_value' => $res->nullableString('index_value'),
            'is_deductible' => $res->bool('is_deductible'),
            'transport_cost' => $res->nullableString('transport_cost'),
            'zsr_cost' => $res->nullableString('zsr_cost'),
            ...$this->provenance($res),
        ];
    }

    /** @return array{analysis_provenance:string,analysis_provenance_schema_version:int} */
    private function provenance(LedgerRow $source, ?string $verifierVersion = null): array
    {
        $existingJson = $source->nullableString('analysis_provenance');
        $base = $existingJson === null ? [] : get_object_vars(CanonicalJson::decodeObject($existingJson));

        $base['provenance_kind'] = self::PROVENANCE_KIND;
        $base['reused_from_run_id'] = $this->source->value;
        $base['source_document_version_id'] = $this->sourceVersionId;
        if ($verifierVersion !== null && $verifierVersion !== '') {
            $base['verifier_version'] = $verifierVersion;
        }

        return [
            'analysis_provenance' => CanonicalJson::encode($base),
            'analysis_provenance_schema_version' => $source->nullableInt('analysis_provenance_schema_version') ?? 1,
        ];
    }
}
