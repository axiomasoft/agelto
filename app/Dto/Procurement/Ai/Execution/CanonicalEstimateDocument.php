<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAttributes;
use App\Services\Procurement\Analyzers\Estimate\Core\UnitNormalizer;

/** Normalized records with source positions; database identities are assigned by EstimateWriter. */
final readonly class CanonicalEstimateDocument
{
    /**
     * @param  array<string,mixed>  $header
     * @param  list<array<string,mixed>>  $sections
     * @param  list<array<string,mixed>>  $subsections
     * @param  list<array<string,mixed>>  $workTypes
     * @param  list<array{row_index:int,section_position:int|null,work_type_name:string|null,columns:array<string,mixed>}>  $items
     * @param  list<array{row_index:int, ...<string,mixed>}>  $resources
     * @param  list<array{source_node_id:string,source_parent_node_id:string|null, ...<string,mixed>}>  $totals
     */
    public function __construct(public array $header, public array $sections, public array $subsections, public array $workTypes, public array $items, public array $resources, public array $totals) {}

    public static function fromStitched(StitchedEstimate $estimate, ?int $procurementId, ?int $platformId): self
    {
        $run = $estimate->plan->run;
        $chunks = [];
        foreach ([...array_values($estimate->rowChunks), ...array_values($estimate->totalChunks)] as $ids) {
            foreach ($ids as $id) {
                $chunks[$id->value] = $id->value;
            }
        }
        $header = ['uuid' => ProcessUuid::derived('published-estimate:'.$run->id->value.':'.$estimate->plan->estimateOrdinal)->value,
            'analysis_id' => null, 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
            'procurement_id' => $procurementId, 'platform_id' => $platformId,
            'ordinal' => $estimate->plan->estimateOrdinal, 'currency' => $estimate->plan->run->recipe->currency,
            'rows_expected' => $estimate->plan->required instanceof RowRange
                ? $estimate->plan->required->end - $estimate->plan->required->start : null,
            'rows_extracted' => count(array_filter($estimate->rows, static fn ($row): bool => $row->row->row_type === RowType::Item)),
            'validation_status' => 'valid', ...self::provenance($estimate, array_values($chunks), null)];
        $sectionPosition = $subsectionPosition = null;
        $sectionRows = $subsectionRows = $resources = $itemRows = $workTypeRows = [];
        foreach ($estimate->rows as $anchored) {
            $row = $anchored->row;
            $provenance = self::provenance($estimate, array_map(static fn ($id): string => $id->value, $estimate->rowChunks[$anchored->source_anchor]), $anchored->source_anchor);
            if ($row->row_type === RowType::SectionHeader) {
                $sectionRows[] = ['parent_id' => null, 'position' => $row->row_index,
                    'title' => $row->name, ...$provenance];
                $sectionPosition = $row->row_index;
                $subsectionPosition = null;

                continue;
            }
            if ($row->row_type === RowType::SubsectionHeader) {
                $subsectionRows[] = ['parent_position' => $sectionPosition,
                    'position' => $row->row_index, 'title' => $row->name, ...$provenance];
                $subsectionPosition = $row->row_index;

                continue;
            }
            if ($row->row_type !== RowType::Item) {
                continue;
            }

            $attributes = EstimateAttributes::itemAttributes($row);
            foreach (['attributes', 'quality'] as $key) {
                if ($attributes[$key] !== null) {
                    $attributes[$key] = CanonicalJson::encode($attributes[$key]);
                }
            }
            $itemRows[] = ['columns' => [...$attributes, ...$provenance], 'row_index' => $row->row_index,
                'section_position' => $subsectionPosition ?? $sectionPosition, 'work_type_name' => $row->work_type_name];
            foreach ($row->resources as $resource) {
                $resources[] = ['row_index' => $row->row_index, 'resource_type' => $resource->resource_type->value,
                    'code' => $resource->code, 'name' => $resource->name, 'unit' => $resource->unit,
                    ...UnitNormalizer::normalize($resource->unit), 'quantity' => $resource->quantity,
                    'price_base' => $resource->price_base, 'price_curr' => $resource->price_curr,
                    'index_code' => $resource->index_code, 'index_value' => $resource->index_value, ...$provenance];
            }
            if ($row->work_type_name !== null && $row->work_type_name !== '' && ! isset($workTypeRows[$row->work_type_name])) {
                $workTypeRows[$row->work_type_name] = ['position' => $row->row_index, 'title' => $row->work_type_name];
            }
        }

        $totalRows = [];
        foreach ($estimate->totals as $position => $node) {
            $totalRows[] = ['position' => $position, 'label' => $node->label, 'amount' => $node->value, 'source_node_id' => $node->node_id, 'source_parent_node_id' => $node->parent_id,
                ...self::provenance($estimate, array_map(static fn ($id): string => $id->value, $estimate->totalChunks[$node->node_id]), $node->source_anchor)];
        }

        return new self($header, $sectionRows, $subsectionRows, array_values($workTypeRows), $itemRows, $resources, $totalRows);
    }

    /**
     * @param  list<string>  $chunks
     * @return array{analysis_provenance:string,analysis_provenance_schema_version:int}
     */
    private static function provenance(StitchedEstimate $estimate, array $chunks, ?string $anchor): array
    {
        return ['analysis_provenance' => CanonicalJson::encode(['analysis_run_id' => $estimate->plan->run->id->value,
            'document_version_id' => $estimate->plan->run->documentVersionId, 'recipe_hash' => $estimate->plan->run->recipe->hash->hex,
            'representation_hash' => $estimate->plan->run->representationHash->hex, 'chunk_ids' => $chunks, 'source_anchor' => $anchor]), 'analysis_provenance_schema_version' => 1];
    }
}
