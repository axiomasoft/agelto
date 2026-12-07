<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAttributes;
use App\Services\Procurement\Analyzers\Estimate\Core\UnitNormalizer;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * Normalized records with source positions; database identities are assigned by EstimateWriter.
 *
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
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
     * @param  AttachedEstimate  $estimate
     * @param  array{source_blob_sha256:string,remote_job_id:string,output_hash:string}  $source
     */
    public static function fromAttached(AnalysisRunSnapshot $run, array $estimate, array $source, ?int $procurement, ?int $platform): self
    {
        $provenance = static fn (?string $location): array => [
            'analysis_provenance' => CanonicalJson::encode([
                'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
                'recipe_hash' => $run->recipe->hash->hex, ...$source, 'source_location' => $location,
            ]),
            'analysis_provenance_schema_version' => 2,
        ];
        $sections = $subsections = $items = $resources = $totals = [];
        $section = $subsection = null;
        foreach ($estimate['rows'] as $row) {
            $index = $row['row_index'];
            if (! is_int($index)) {
                throw new \InvalidArgumentException('Canonical attached row index must be an integer.');
            }
            $evidence = $provenance($row['source_location']);
            if ($row['row_type'] === 'section_header') {
                $sections[] = ['parent_id' => null, 'position' => $index, 'title' => $row['name'], ...$evidence];
                $section = $index;
                $subsection = null;

                continue;
            }
            if ($row['row_type'] === 'subsection_header') {
                $subsections[] = ['parent_position' => $section, 'position' => $index, 'title' => $row['name'], ...$evidence];
                $subsection = $index;

                continue;
            }
            $items[] = ['row_index' => $index, 'section_position' => $subsection ?? $section, 'work_type_name' => null, 'columns' => [
                'name' => $row['name'], 'code' => $row['code'] ?? null, 'unit' => $row['unit'] ?? null,
                ...UnitNormalizer::normalize($row['unit'] ?? null),
                'quantity' => $row['quantity'] ?? null,
                'unit_price_base' => $row['unit_price_base'] ?? null, 'unit_price_curr' => $row['unit_price_curr'] ?? null,
                'total_price_base' => $row['total_price_base'] ?? null, 'total_price_curr' => $row['total_price_curr'] ?? null,
                'source_position_number' => $row['source_position_number'] ?? null, ...$evidence,
            ]];
            foreach ($row['resources'] ?? [] as $resource) {
                $resourceType = ResourceType::tryFrom($resource['resource_type'])
                    ?? throw new \InvalidArgumentException('Unsupported resource_type: '.$resource['resource_type']);
                $resources[] = ['row_index' => $index, 'resource_type' => $resourceType->value,
                    'name' => $resource['name'], 'code' => $resource['code'] ?? null, 'unit' => $resource['unit'] ?? null,
                    ...UnitNormalizer::normalize($resource['unit'] ?? null),
                    'quantity' => $resource['quantity'] ?? null,
                    'price_base' => $resource['price_base'] ?? null, 'price_curr' => $resource['price_curr'] ?? null, ...$evidence];
            }
        }
        foreach ($estimate['totals'] as $position => $node) {
            $totals[] = ['position' => $position, 'label' => $node['label'], 'amount' => $node['value'],
                'source_node_id' => $node['node_id'], 'source_parent_node_id' => $node['parent_id'], ...$provenance($node['source_location'])];
        }
        $header = [
            'uuid' => ProcessUuid::derived('published-estimate:'.$run->id->value.':'.$estimate['ordinal'])->value,
            'analysis_id' => null, 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
            'procurement_id' => $procurement, 'platform_id' => $platform,
            'ordinal' => $estimate['ordinal'], 'currency' => $estimate['currency'],
            'estimate_number' => $estimate['estimate_number'] ?? null, 'total_amount' => $estimate['total_amount'] ?? null,
            'source_sheet_name' => $estimate['source_sheet_name'] ?? null,
            'source_page_start' => $estimate['source_page_start'] ?? null, 'source_page_end' => $estimate['source_page_end'] ?? null,
            'rows_expected' => null, 'rows_extracted' => count($items), 'validation_status' => 'valid_unverified_coverage',
            'validation_notes' => CanonicalJson::encode([AttachedEstimateContract::COVERAGE_NOTE]),
            ...$provenance($estimate['rows'][0]['source_location'] ?? $estimate['totals'][0]['source_location'] ?? null),
        ];

        return new self($header, $sections, $subsections, [], $items, $resources, $totals);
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
