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
use App\Support\Database\PostgresBulkInserter;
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
        $header = $this->header($rows->header);
        if ($header === null) {
            return null;
        }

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
                $parentPosition = $sectionIdToPosition[$parentId]
                    ?? throw new \LogicException('Missing parent section position for reused estimate.');
                $subsectionRows[] = ['parent_position' => $parentPosition, ...$section];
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
            $columns = $this->itemColumns($item);
            if ($columns === null
                || ($sectionId !== null && ! isset($sectionIdToPosition[$sectionId]))
                || ($wtId !== null && ! isset($workTypeIdToTitle[$wtId]))) {
                return null;
            }
            $itemRows[] = [
                'row_index' => $rowIndex,
                'section_position' => $sectionId === null ? null : $sectionIdToPosition[$sectionId],
                'work_type_name' => $wtId === null ? null : $workTypeIdToTitle[$wtId],
                'columns' => $columns,
            ];
        }

        $resourceRows = [];
        foreach ($rows->resources as $res) {
            $itemId = $res->int('item_id');
            if (! isset($itemIdToRowIndex[$itemId])) {
                return null;
            }
            $resource = $this->resource($res, $itemIdToRowIndex[$itemId]);
            if ($resource === null) {
                return null;
            }
            $resourceRows[] = $resource;
        }

        $totalRows = [];
        foreach ($rows->totals as $tot) {
            $numbers = $this->decimals($tot, ['rate', 'amount']);
            if ($numbers === null) {
                return null;
            }
            $totalNode = $totalNodes[$tot->int('id')]
                ?? throw new \LogicException('Missing total node mapping for reused estimate.');
            $totalRows[] = [
                'position' => $tot->int('position'),
                'label' => $tot->string('label'),
                'kind' => $tot->nullableString('kind'),
                ...$numbers,
                'chapter_number' => $tot->nullableInt('chapter_number'),
                ...$totalNode,
                ...$this->provenance($tot),
            ];
        }

        return new CanonicalEstimateDocument(
            header: $header,
            sections: $sectionRows,
            subsections: $subsectionRows,
            workTypes: array_values($workTypeRows),
            items: $itemRows,
            resources: $resourceRows,
            totals: $totalRows,
            rawResult: $rows->header->nullableString('raw_result'),
        );
    }

    /** @return array<string,mixed>|null */
    private function header(LedgerRow $estRow): ?array
    {
        $numbers = $this->decimals($estRow, ['total_amount', 'labor_hours_workers', 'labor_hours_machinists']);
        if ($numbers === null) {
            return null;
        }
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
            ...$numbers,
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
            // При записи репозиторий связывает позиции с плоским списком видов работ по названию.
            if ($title === '' || isset($workTypeRows[$title]) || $wt->nullableInt('parent_id') !== null) {
                return null;
            }
            $rates = $this->decimals($wt, ['overhead_rate', 'overhead_rate_curr', 'profit_rate', 'profit_rate_curr']);
            if ($rates === null) {
                return null;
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

    /** @return array<string,mixed>|null */
    private function itemColumns(LedgerRow $item): ?array
    {
        $numbers = $this->decimals($item, [
            'unit_multiplier', 'quantity', 'unit_price_base', 'unit_price_curr',
            'total_price_base', 'total_price_curr', 'index_value',
        ]);
        if ($numbers === null) {
            return null;
        }

        return [
            'code' => $item->nullableString('code'),
            'name' => $item->string('name'),
            'unit' => $item->nullableString('unit'),
            'unit_base' => $item->nullableString('unit_base'),
            'index_code' => $item->nullableString('index_code'),
            'source_position_number' => $item->nullableString('source_position_number'),
            'attributes' => $item->nullableString('attributes'),
            'quality' => $item->nullableString('quality'),
            ...$numbers,
            ...$this->provenance($item),
        ];
    }

    /** @return array{row_index:int, ...<string,mixed>}|null */
    private function resource(LedgerRow $res, int $index): ?array
    {
        $numbers = $this->decimals($res, [
            'unit_multiplier', 'quantity', 'price_base', 'price_curr',
            'index_value', 'transport_cost', 'zsr_cost',
        ]);
        if ($numbers === null) {
            return null;
        }

        return [
            'row_index' => $index,
            'resource_type' => $res->string('resource_type'),
            'code' => $res->nullableString('code'),
            'name' => $res->string('name'),
            'unit' => $res->nullableString('unit'),
            'unit_base' => $res->nullableString('unit_base'),
            'unit_multiplier' => $numbers['unit_multiplier'] ?? null,
            'quantity' => $numbers['quantity'] ?? null,
            'price_base' => $numbers['price_base'] ?? null,
            'price_curr' => $numbers['price_curr'] ?? null,
            'index_code' => $res->nullableString('index_code'),
            'index_value' => $numbers['index_value'] ?? null,
            'is_deductible' => $res->bool('is_deductible'),
            'transport_cost' => $numbers['transport_cost'] ?? null,
            'zsr_cost' => $numbers['zsr_cost'] ?? null,
            ...$this->provenance($res),
        ];
    }

    /**
     * PostgreSQL допускает NaN и Infinity в numeric, пакетная запись требует десятичную строку.
     *
     * @param  non-empty-list<string>  $columns
     * @return array<string, string|null>|null
     */
    private function decimals(LedgerRow $row, array $columns): ?array
    {
        $values = [];
        foreach ($columns as $column) {
            $value = $row->nullableString($column);
            if ($value !== null && ! PostgresBulkInserter::isDecimalString($value)) {
                return null;
            }
            $values[$column] = $value;
        }

        return $values;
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
