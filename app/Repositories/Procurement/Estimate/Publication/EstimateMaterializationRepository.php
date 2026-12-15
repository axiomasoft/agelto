<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Publication;

use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Support\Database\PostgresBulkInserter;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type ColumnMap from PostgresBulkInserter */
final readonly class EstimateMaterializationRepository
{
    public function writeEstimate(CanonicalEstimateDocument $estimate): void
    {
        CallerTransaction::require('Estimate materialization');
        $now = DB::raw('clock_timestamp()');
        $id = DB::table('prc_estimates')->insertGetId([...$estimate->header, 'raw_result' => $estimate->rawResult, 'created_at' => $now, 'updated_at' => $now]);
        $sections = $this->insertSections(self::withEstimate($id, $estimate->sections), self::withEstimate($id, $estimate->subsections));
        $types = $this->insertWorkTypes(self::withEstimate($id, $estimate->workTypes));
        $this->insertItemsAndResources($id, $estimate, $sections, $types);
        $this->insertTotals($id, $estimate->totals);
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private static function withEstimate(int $id, array $rows): array
    {
        return array_map(static fn (array $row): array => [...$row, 'estimate_id' => $id], $rows);
    }

    /**
     * PostgreSQL может пропустить строку без исключения, если BEFORE-триггер вернул NULL.
     *
     * @param  ColumnMap  $columns
     * @param  list<array<string, mixed>>  $rows
     * @return list<object>
     */
    private function insertBatch(string $table, array $columns, array $rows, ?string $returning = null): array
    {
        $inserted = PostgresBulkInserter::bulkInsertWithCount($table, $columns, $rows, $returning);
        if ($inserted['affected'] !== count($rows)) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        return $inserted['rows'];
    }

    /** @param array<array-key, int> $ids */
    private function relatedId(array $ids, int|string $key): int
    {
        return $ids[$key] ?? throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
    }

    /**
     * @param  list<array<string, mixed>>  $sectionRows
     * @param  list<array<string, mixed>>  $subsectionRows
     * @return array<int, int>
     */
    private function insertSections(array $sectionRows, array $subsectionRows): array
    {
        $sectionColumns = ['estimate_id' => 'int8', 'parent_id' => 'int8', 'position' => 'int4', 'title' => 'text',
            'analysis_provenance' => 'jsonb', 'analysis_provenance_schema_version' => 'int2'];
        $sections = [];
        foreach ($this->insertBatch('prc_estimate_sections', $sectionColumns, $sectionRows, 'position, id') as $inserted) {
            $sections[$this->returnedInt($inserted, 'position')] = $this->returnedInt($inserted, 'id');
        }
        if (count($sections) !== count($sectionRows)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        foreach ($subsectionRows as &$subsectionRow) {
            /** @var int|null $parentPosition */
            $parentPosition = $subsectionRow['parent_position'] ?? null;
            $subsectionRow['parent_id'] = $parentPosition === null ? null : $this->relatedId($sections, $parentPosition);
            unset($subsectionRow['parent_position']);
        }
        unset($subsectionRow);
        foreach ($this->insertBatch('prc_estimate_sections', $sectionColumns, $subsectionRows, 'position, id') as $inserted) {
            $sections[$this->returnedInt($inserted, 'position')] = $this->returnedInt($inserted, 'id');
        }
        if (count($sections) !== count($sectionRows) + count($subsectionRows)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return $sections;
    }

    /**
     * @param  list<array<string, mixed>>  $workTypeRows
     * @return array<string, int>
     */
    private function insertWorkTypes(array $workTypeRows): array
    {
        $columns = [
            'estimate_id' => 'int8', 'position' => 'int4', 'title' => 'text',
            'overhead_code' => 'text', 'overhead_rate' => 'numeric', 'overhead_rate_curr' => 'numeric',
            'profit_code' => 'text', 'profit_rate' => 'numeric', 'profit_rate_curr' => 'numeric',
        ];
        $workTypes = [];
        foreach ($this->insertBatch('prc_estimate_work_types', $columns, $workTypeRows, 'title, id') as $inserted) {
            $workTypes[$this->returnedString($inserted, 'title')] = $this->returnedInt($inserted, 'id');
        }
        if (count($workTypes) !== count($workTypeRows)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return $workTypes;
    }

    /**
     * @param  array<int,int>  $sections
     * @param  array<string,int>  $workTypes
     */
    private function insertItemsAndResources(int $estimateId, CanonicalEstimateDocument $estimate, array $sections, array $workTypes): void
    {
        $itemColumns = ['estimate_id' => 'int8', 'section_id' => 'int8', 'work_type_id' => 'int8', 'row_index' => 'int4',
            'code' => 'text', 'name' => 'text', 'unit' => 'text', 'unit_base' => 'text', 'unit_multiplier' => 'numeric',
            'quantity' => 'numeric', 'unit_price_base' => 'numeric', 'unit_price_curr' => 'numeric',
            'total_price_base' => 'numeric', 'total_price_curr' => 'numeric', 'index_code' => 'text',
            'index_value' => 'numeric', 'source_position_number' => 'text', 'attributes' => 'jsonb', 'quality' => 'jsonb',
            'analysis_provenance' => 'jsonb', 'analysis_provenance_schema_version' => 'int2'];
        $items = [];
        for ($offset = 0, $count = count($estimate->items); $offset < $count; $offset += 1000) {
            $itemRows = [];
            foreach (array_slice($estimate->items, $offset, 1000) as $row) {
                $itemRows[] = [...$row['columns'], 'estimate_id' => $estimateId, 'row_index' => $row['row_index'],
                    'section_id' => $row['section_position'] === null ? null : $this->relatedId($sections, $row['section_position']),
                    'work_type_id' => $row['work_type_name'] === null || $row['work_type_name'] === '' ? null : $this->relatedId($workTypes, $row['work_type_name'])];
            }

            if ($estimate->resources === []) {
                $this->insertBatch('prc_estimate_items', $itemColumns, $itemRows);

                continue;
            }
            foreach ($this->insertBatch('prc_estimate_items', $itemColumns, $itemRows, 'row_index, id') as $inserted) {
                $items[$this->returnedInt($inserted, 'row_index')] = $this->returnedInt($inserted, 'id');
            }
        }
        if ($estimate->resources !== [] && count($items) !== count($estimate->items)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        $resourceColumns = ['item_id' => 'int8', 'resource_type' => 'text', 'code' => 'text', 'name' => 'text',
            'unit' => 'text', 'unit_base' => 'text', 'unit_multiplier' => 'numeric', 'quantity' => 'numeric',
            'price_base' => 'numeric', 'price_curr' => 'numeric', 'index_code' => 'text', 'index_value' => 'numeric',
            'is_deductible' => 'bool', 'transport_cost' => 'numeric', 'zsr_cost' => 'numeric',
            'analysis_provenance' => 'jsonb', 'analysis_provenance_schema_version' => 'int2'];
        for ($offset = 0, $count = count($estimate->resources); $offset < $count; $offset += 1000) {
            $resourceRows = [];
            foreach (array_slice($estimate->resources, $offset, 1000) as $row) {
                $row['item_id'] = $this->relatedId($items, $row['row_index']);
                unset($row['row_index']);
                $resourceRows[] = $row;
            }

            $this->insertBatch('prc_estimate_resources', $resourceColumns, $resourceRows);
        }
    }

    /** @param list<array{source_node_id:string,source_parent_node_id:string|null,...<string,mixed>}> $totalRows */
    private function insertTotals(int $estimateId, array $totalRows): void
    {
        $nodes = [];
        foreach ($this->insertBatch('prc_estimate_totals', ['estimate_id' => 'int8', 'position' => 'int4', 'label' => 'text',
            'kind' => 'text', 'rate' => 'numeric', 'amount' => 'numeric', 'chapter_number' => 'int2',
            'source_node_id' => 'text', 'source_parent_node_id' => 'text',
            'analysis_provenance' => 'jsonb', 'analysis_provenance_schema_version' => 'int2'], self::withEstimate($estimateId, $totalRows), 'source_node_id, id') as $inserted) {
            $nodes[$this->returnedString($inserted, 'source_node_id')] = $this->returnedInt($inserted, 'id');
        }
        if (count($nodes) !== count($totalRows)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $childIds = $parentIds = [];
        foreach ($totalRows as $node) {
            if ($node['source_parent_node_id'] !== null) {
                if ($node['source_parent_node_id'] === $node['source_node_id']) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $childIds[] = $this->relatedId($nodes, $node['source_node_id']);
                $parentIds[] = $this->relatedId($nodes, $node['source_parent_node_id']);
            }
        }
        if ($childIds !== []) {
            $updated = DB::update('UPDATE prc_estimate_totals AS t SET parent_id = v.parent_id FROM UNNEST(?::int8[], ?::int8[]) AS v(id, parent_id) WHERE t.id = v.id AND t.estimate_id = ?',
                [PostgresBulkInserter::pgIntArray($childIds), PostgresBulkInserter::pgIntArray($parentIds), $estimateId]);
            if ($updated !== count($childIds)) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
        }
    }

    private function returnedInt(object $row, string $column): int
    {
        $value = $row->{$column} ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }

        throw new \UnexpectedValueException("Expected integer RETURNING column {$column}.");
    }

    private function returnedString(object $row, string $column): string
    {
        $value = $row->{$column} ?? null;
        if (! is_string($value)) {
            throw new \UnexpectedValueException("Expected text RETURNING column {$column}.");
        }

        return $value;
    }
}
