<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\MoneyDecimal;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\QuantityDecimal;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Container\Container;

/** Deterministic merge: read-only overlap context and split boundary reconciliation by (source_position_number, source_anchor). */
final class ChunkStitcher
{
    public function __construct(private AnalysisInputRepository $inputs = new AnalysisInputRepository) {}

    /**
     * @param  list<ValidatedChunk>  $chunks
     * @param  array<string, mixed>|null  $passportOverride
     * @param  list<int>|null  $pageOrder
     */
    public function stitch(AnalysisWindowPlan $plan, array $chunks, ?array $passportOverride = null, ?array $pageOrder = null): StitchedEstimate
    {
        if ($chunks === [] || count($chunks) > 4096) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        usort($chunks, static fn (ValidatedChunk $a, ValidatedChunk $b): int => ($a->range->start <=> $b->range->start)
            ?: ($a->range->end <=> $b->range->end)
            ?: strcmp($a->id->value, $b->id->value));

        $windows = [];
        foreach ($plan->windows as $window) {
            $windows[$window->id->value] = $window;
        }
        $ranges = $seen = $indices = $rows = $totals = $rowChunks = $totalChunks = $anchors = $reconciled = [];
        $estimateNumber = null;
        /** @var array<string, mixed> $mergedPassport */
        $mergedPassport = [];
        foreach ($chunks as $chunk) {
            if (($windows[$chunk->window->id->value] ?? null) != $chunk->window || $chunk->outputOrdinal !== 0 || isset($seen[$chunk->id->value])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $seen[$chunk->id->value] = true;
            $ranges[$chunk->window->id->value][] = $chunk->range;
            $anchors += $chunk->window->sourceAnchors;
            $decodedRows = json_decode($chunk->canonicalRows, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decodedRows)) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $isV2 = array_key_exists('estimate_number', $decodedRows) || array_key_exists('passport', $decodedRows);
            $outputClass = match (true) {
                $plan->run->source !== null && $isV2 => PageExtractionOutputV2::class,
                $plan->run->source !== null => PageExtractionOutput::class,
                $isV2 => ExtractionOutputV2::class,
                default => ExtractionOutput::class,
            };
            $output = $outputClass::from($decodedRows);
            if (($output instanceof PageExtractionOutputV2 || $output instanceof ExtractionOutputV2)
                && $output->estimate_number !== null && trim($output->estimate_number) !== '') {
                $candidateNumber = trim($output->estimate_number);
                if ($estimateNumber !== null && $estimateNumber !== $candidateNumber) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $estimateNumber = $candidateNumber;
            }
            if (($output instanceof PageExtractionOutputV2 || $output instanceof ExtractionOutputV2)
                && $output->passport !== null) {
                foreach ($output->passport->toArray() as $field => $value) {
                    if (! is_string($field) || $value === null) {
                        continue;
                    }
                    if (array_key_exists($field, $mergedPassport) && $mergedPassport[$field] !== $value) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $mergedPassport[$field] = $value;
                }
            }
            foreach ($output->rows as $row) {
                if ($plan->required instanceof PageRange && ($row->page_index < $chunk->range->start || $row->page_index >= $chunk->range->end)) {
                    // Page start - 1 is strictly read-only context; ignore duplicate extractions outside target [start, end).
                    continue;
                }
                $anchor = $row->source_anchor;
                if (isset($rows[$anchor])) {
                    if (CanonicalJson::encode($rows[$anchor]->toArray()) !== CanonicalJson::encode($row->toArray())) {
                        if (! $this->canReconcileBoundaryRow($rows[$anchor], $row)) {
                            throw new PublicationBlocked(BlockedReason::ChunkConflict);
                        }
                        $rows[$anchor] = $this->mergeBoundaryRows($rows[$anchor], $row);
                        $reconciled[$anchor] = true;
                    }
                } else {
                    if (isset($indices[$row->row->row_index]) && $indices[$row->row->row_index] !== $anchor) {
                        throw new PublicationBlocked(BlockedReason::ChunkConflict);
                    }
                    $rows[$anchor] = $row;
                }
                $indices[$row->row->row_index] = $anchor;
                $rowChunks[$anchor][] = $chunk->id;
            }
            /** @var array<string, string> $chunkIdRemap */
            $chunkIdRemap = [];
            /** @var array<string, bool> $chunkOwnIds */
            $chunkOwnIds = [];
            /** @var array<string, FlatTotalNode> $reservedTargets */
            $reservedTargets = $totals;
            foreach ($output->totals as $node) {
                if (isset($chunkOwnIds[$node->node_id])) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $chunkOwnIds[$node->node_id] = true;
                if (isset($totals[$node->node_id])) {
                    $existingNode = $totals[$node->node_id];
                    $sameRaw = CanonicalJson::encode($existingNode->toArray()) === CanonicalJson::encode($node->toArray());
                    // Локальные ID подытогов могут повториться даже на одной
                    // странице, когда соседние разделы обрабатываются раздельно.
                    $differentSection = $plan->required instanceof PositionRange
                        && $existingNode->source_anchor !== $node->source_anchor
                        && $existingNode->kind?->value !== 'grand_total' && $node->kind?->value !== 'grand_total';
                    if (! $sameRaw && ($differentSection || (! $this->canReconcileTotalNodeIgnoringParent($existingNode, $node)
                        && $this->isDistinctLocationSubtotal($existingNode, $node)))) {
                        $disambiguated = $this->disambiguateTotalNodeId($node, $reservedTargets);
                        $chunkIdRemap[$node->node_id] = $disambiguated;
                        $reservedTargets[$disambiguated] = $node;
                    }
                }
            }

            foreach ($output->totals as $node) {
                $effectiveId = $chunkIdRemap[$node->node_id] ?? $node->node_id;
                $effectiveParent = $node->parent_id !== null && isset($chunkIdRemap[$node->parent_id])
                    ? $chunkIdRemap[$node->parent_id]
                    : $node->parent_id;
                if ($effectiveId !== $node->node_id || $effectiveParent !== $node->parent_id) {
                    $node = new FlatTotalNode(
                        estimate_ordinal: $node->estimate_ordinal,
                        node_id: $effectiveId,
                        parent_id: $effectiveParent,
                        source_anchor: $node->source_anchor,
                        label: $node->label,
                        value: $node->value,
                        kind: $node->kind,
                        rate: $node->rate,
                        chapter_number: $node->chapter_number,
                    );
                }
                $targetId = $node->node_id;
                if (isset($totals[$targetId])) {
                    if (CanonicalJson::encode($totals[$targetId]->toArray()) !== CanonicalJson::encode($node->toArray())) {
                        if ($this->canReconcileTotalNode($totals[$targetId], $node)) {
                            $totals[$targetId] = $this->mergeTotalNodes($totals[$targetId], $node);
                            $reconciled[$node->source_anchor] = true;
                        } else {
                            throw new PublicationBlocked(BlockedReason::ChunkConflict);
                        }
                    }
                } else {
                    $totals[$targetId] = $node;
                }
                $totalChunks[$targetId][] = $chunk->id;
            }
        }
        foreach ($windows as $id => $window) {
            $parts = $ranges[$id] ?? [];
            usort($parts, static fn (RowRange|PageRange|PositionRange $a, RowRange|PageRange|PositionRange $b): int => $a->start <=> $b->start);
            $cursor = $window->range->start;
            foreach ($parts as $part) {
                if ($part->start !== $cursor || $part->end > $window->range->end) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                $cursor = $part->end;
            }
            if ($cursor !== $window->range->end) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
        }
        $ordered = array_values($rows);
        usort($ordered, static fn ($a, $b): int => $a->row->row_index <=> $b->row->row_index);
        if ($plan->required instanceof PageRange) {
            $reorderer = new ScanPageReorderer;
            $ordered = $pageOrder !== null
                ? $reorderer->reorderByPageOrder($ordered, $pageOrder)
                : $reorderer->reorderAuto($ordered)['rows'];
        }
        $nodes = array_values($totals);
        $errors = (new ExtractionSemanticValidator(
            expected: $plan->required,
            positions: $plan->run->source?->positions,
            estimateOrdinal: $plan->estimateOrdinal,
            sourceAnchors: $anchors,
            blankPages: $plan->run->source->blankPages ?? [],
            checkPositionTotals: false,
            arithmetic: $plan->run->recipe->arithmetic,
            allowEmptySubslice: false,
            validateTotalParents: true,
        ))->errors(
            $plan->run->source !== null
                ? new PageExtractionOutput($ordered, $nodes, $plan->required instanceof PageRange ? range($plan->required->start, $plan->required->end - 1) : array_values(array_unique($anchors)))
                : new ExtractionOutput($ordered, $nodes),
        );
        if (in_array('coverage_gap', $errors, true)) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        if ($errors !== []) {
            throw new PublicationBlocked(BlockedReason::SemanticReviewRequired);
        }
        if ($ordered === []) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        $mergedOverride = $passportOverride ?? [];
        if ($mergedPassport !== []) {
            $mergedOverride = [...$mergedPassport, ...$mergedOverride];
        }
        $passport = $this->resolveStitchedPassport($plan, $mergedOverride === [] ? null : $mergedOverride);
        $resolvedEstimateNumber = $estimateNumber
            ?? (is_string($passport['document_number'] ?? null) && $passport['document_number'] !== '' ? $passport['document_number'] : null);

        return new StitchedEstimate(
            plan: $plan,
            rows: $ordered,
            totals: $nodes,
            rowChunks: $rowChunks,
            totalChunks: $totalChunks,
            reconciledBoundaries: array_keys($reconciled),
            estimateNumber: $resolvedEstimateNumber,
            passport: $passport,
        );
    }

    /**
     * @param  array<string, mixed>|null  $passportOverride
     * @return array<string, mixed>|null
     */
    private function resolveStitchedPassport(AnalysisWindowPlan $plan, ?array $passportOverride): ?array
    {
        $passport = $passportOverride ?? [];

        $row = Container::getInstance()->bound('db')
            ? $this->inputs->screeningForPassport($plan->run->id->value)
            : null;
        if ($row !== null) {
            $rawScreening = $row->nullableString('screening_result');
            if (is_string($rawScreening) && $rawScreening !== '') {
                $decoded = json_decode($rawScreening, true);
                if (is_array($decoded)) {
                    $subtype = $decoded['estimate_subtype'] ?? null;
                    if (is_string($subtype) && $subtype !== '' && ! is_string($passport['estimate_subtype'] ?? null)) {
                        $passport['estimate_subtype'] = $subtype;
                    }
                    if (is_string($decoded['document_type'] ?? null) && ! is_string($passport['document_type'] ?? null)) {
                        $passport['document_type'] = $decoded['document_type'];
                    }
                }
            }
            if (! is_string($passport['analysis_track'] ?? null) && ($track = $row->nullableString('analysis_track')) !== null) {
                $passport['analysis_track'] = $track;
            }
        }

        $subtype = is_string($passport['estimate_subtype'] ?? null) && $passport['estimate_subtype'] !== ''
            ? $passport['estimate_subtype']
            : null;
        if ($subtype !== null) {
            if (! is_string($passport['estimate_type'] ?? null) || $passport['estimate_type'] === '') {
                $inferredType = VerifiableEstimate::estimateTypeFromSubtype($subtype);
                if ($inferredType !== null) {
                    $passport['estimate_type'] = $inferredType->value;
                }
            }
            if (! is_string($passport['calc_method'] ?? null) || $passport['calc_method'] === '') {
                $inferredMethod = VerifiableEstimate::calcMethodFromSubtype($subtype);
                if ($inferredMethod !== null) {
                    $passport['calc_method'] = $inferredMethod->value;
                }
            }
        }

        return $passport !== [] ? $passport : null;
    }

    private function canReconcileBoundaryRow(AnchoredEstimateRow $existing, AnchoredEstimateRow $incoming): bool
    {
        if ($existing->estimate_ordinal !== $incoming->estimate_ordinal
            || $existing->source_anchor !== $incoming->source_anchor
            || $existing->row->row_index !== $incoming->row->row_index) {
            return false;
        }

        $a = $existing->row;
        $b = $incoming->row;
        if ($a->row_type !== $b->row_type) {
            return false;
        }

        $posA = $a->source_position_number !== null ? trim($a->source_position_number) : '';
        $posB = $b->source_position_number !== null ? trim($b->source_position_number) : '';
        $matchingPosition = $posA !== '' && $posB !== '' && $posA === $posB;

        if (! $matchingPosition && trim($a->name) !== trim($b->name)) {
            return false;
        }
        if ($posA !== '' && $posB !== '' && $posA !== $posB) {
            return false;
        }
        $unitA = $a->unit !== null ? trim($a->unit) : '';
        $unitB = $b->unit !== null ? trim($b->unit) : '';
        if ($unitA !== '' && $unitB !== '' && $unitA !== $unitB) {
            return false;
        }
        $codeA = $a->code !== null ? trim($a->code) : '';
        $codeB = $b->code !== null ? trim($b->code) : '';
        if ($codeA !== '' && $codeB !== '' && $codeA !== $codeB) {
            return false;
        }

        foreach (['unit_price_base', 'unit_price_curr', 'total_price_base', 'total_price_curr'] as $field) {
            if (! $this->decimalsCompatible($a->{$field}, $b->{$field}, 2)) {
                return false;
            }
        }
        foreach (['quantity', 'index_value'] as $field) {
            if (! $this->decimalsCompatible($a->{$field}, $b->{$field}, 6)) {
                return false;
            }
        }

        return true;
    }

    private function mergeBoundaryRows(AnchoredEstimateRow $existing, AnchoredEstimateRow $incoming): AnchoredEstimateRow
    {
        $a = $existing->row;
        $b = $incoming->row;

        $merged = clone $a;
        $merged->row_index = $a->row_index;
        $merged->name = mb_strlen(trim($b->name)) > mb_strlen(trim($a->name)) ? $b->name : $a->name;
        $merged->section_title = $this->preferNonEmpty($a->section_title, $b->section_title);
        $merged->code = $this->preferNonEmpty($a->code, $b->code);
        $merged->unit = $this->preferNonEmpty($a->unit, $b->unit);
        $merged->quantity = $a->quantity ?? $b->quantity;
        $merged->unit_price_base = $a->unit_price_base ?? $b->unit_price_base;
        $merged->unit_price_curr = $a->unit_price_curr ?? $b->unit_price_curr;
        $merged->total_price_base = $a->total_price_base ?? $b->total_price_base;
        $merged->total_price_curr = $a->total_price_curr ?? $b->total_price_curr;
        $merged->index_code = $this->preferNonEmpty($a->index_code, $b->index_code);
        $merged->index_value = $a->index_value ?? $b->index_value;
        $merged->source_position_number = $this->preferNonEmpty($a->source_position_number, $b->source_position_number);
        $merged->work_type_name = $this->preferNonEmpty($a->work_type_name, $b->work_type_name);
        $merged->resources = $this->mergeResources($a->resources, $b->resources);
        $merged->attributes = $a->attributes ?? $b->attributes;
        $merged->quality = $a->quality ?? $b->quality;

        return new AnchoredEstimateRow(
            estimate_ordinal: $existing->estimate_ordinal,
            source_anchor: $existing->source_anchor,
            page_index: $existing->page_index,
            row: $merged,
            fot_curr: $incoming->fot_curr ?? $existing->fot_curr,
            nr_rate_base: $incoming->nr_rate_base ?? $existing->nr_rate_base,
            nr_coeff: $incoming->nr_coeff ?? $existing->nr_coeff,
            nr_rate_applied: $incoming->nr_rate_applied ?? $existing->nr_rate_applied,
            nr_amount: $incoming->nr_amount ?? $existing->nr_amount,
            nr_table_item: $incoming->nr_table_item ?? $existing->nr_table_item,
            sp_rate_base: $incoming->sp_rate_base ?? $existing->sp_rate_base,
            sp_coeff: $incoming->sp_coeff ?? $existing->sp_coeff,
            sp_rate_applied: $incoming->sp_rate_applied ?? $existing->sp_rate_applied,
            sp_amount: $incoming->sp_amount ?? $existing->sp_amount,
        );
    }

    /**
     * @template TResource
     *
     * @param  array<array-key, TResource>  $existingResources
     * @param  array<array-key, TResource>  $incomingResources
     * @return list<TResource>
     */
    private function mergeResources(array $existingResources, array $incomingResources): array
    {
        $combined = [];
        $seen = [];
        foreach ([...$existingResources, ...$incomingResources] as $resource) {
            $key = is_object($resource) && method_exists($resource, 'toArray')
                ? CanonicalJson::encode($resource->toArray())
                : CanonicalJson::encode($resource);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $combined[] = $resource;
        }

        return $combined;
    }

    private function canReconcileTotalNode(FlatTotalNode $existing, FlatTotalNode $incoming): bool
    {
        if (! $this->canReconcileTotalNodeIgnoringParent($existing, $incoming)) {
            return false;
        }
        if ($existing->parent_id !== null && $incoming->parent_id !== null && $existing->parent_id !== $incoming->parent_id) {
            return false;
        }

        return true;
    }

    private function canReconcileTotalNodeIgnoringParent(FlatTotalNode $existing, FlatTotalNode $incoming): bool
    {
        if ($existing->estimate_ordinal !== $incoming->estimate_ordinal
            || $existing->node_id !== $incoming->node_id
            || trim($existing->label) !== trim($incoming->label)) {
            return false;
        }
        if ($existing->kind !== null && $incoming->kind !== null && $existing->kind !== $incoming->kind) {
            return false;
        }
        if (! $this->compatibleTotalAnchor($existing->source_anchor, $incoming->source_anchor)) {
            return false;
        }
        if ($existing->chapter_number !== null && $incoming->chapter_number !== null && $existing->chapter_number !== $incoming->chapter_number) {
            return false;
        }
        if (($existing->chapter_number === null) !== ($incoming->chapter_number === null)
            && trim($existing->source_anchor) !== trim($incoming->source_anchor)) {
            return false;
        }
        if (! $this->decimalsCompatible($existing->value, $incoming->value, 2)) {
            return false;
        }
        if (! $this->decimalsCompatible($existing->rate, $incoming->rate, 6)) {
            return false;
        }

        return true;
    }

    private function compatibleTotalAnchor(string $existingAnchor, string $incomingAnchor): bool
    {
        $left = trim($existingAnchor);
        $right = trim($incomingAnchor);
        if ($left === $right) {
            return true;
        }
        $pageLeft = $this->extractPageFromAnchor($left);
        $pageRight = $this->extractPageFromAnchor($right);
        if ($pageLeft !== null && $pageRight !== null) {
            return $pageLeft === $pageRight;
        }

        return false;
    }

    private function isDistinctLocationSubtotal(FlatTotalNode $existing, FlatTotalNode $incoming): bool
    {
        if ($existing->estimate_ordinal !== $incoming->estimate_ordinal) {
            return false;
        }
        if ($incoming->kind?->value === 'grand_total' || $existing->kind?->value === 'grand_total') {
            return false;
        }
        $pageLeft = $this->extractPageFromAnchor(trim($existing->source_anchor));
        $pageRight = $this->extractPageFromAnchor(trim($incoming->source_anchor));
        if ($pageLeft !== null && $pageRight !== null && $pageLeft !== $pageRight) {
            return true;
        }

        return $existing->chapter_number !== null
            && $incoming->chapter_number !== null
            && $existing->chapter_number !== $incoming->chapter_number;
    }

    /** @param array<string, FlatTotalNode> $totals */
    private function disambiguateTotalNodeId(FlatTotalNode $node, array $totals): string
    {
        $page = $this->extractPageFromAnchor(trim($node->source_anchor));
        $suffix = $page !== null ? 'p'.$page : ($node->chapter_number !== null ? 'c'.$node->chapter_number : 'n');
        $candidate = $node->node_id.'@'.$suffix;
        $counter = 2;
        while (isset($totals[$candidate])) {
            $candidate = $node->node_id.'@'.$suffix.'_'.$counter++;
        }

        return $candidate;
    }

    private function extractPageFromAnchor(string $anchor): ?int
    {
        if (preg_match('/^page:([0-9]+)(?::line:[0-9]+)?$/D', $anchor, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('/^p([0-9]+):/D', $anchor, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    private function mergeTotalNodes(FlatTotalNode $existing, FlatTotalNode $incoming): FlatTotalNode
    {
        return new FlatTotalNode(
            estimate_ordinal: $existing->estimate_ordinal,
            node_id: $existing->node_id,
            parent_id: $incoming->parent_id ?? $existing->parent_id,
            source_anchor: $incoming->source_anchor !== '' ? $incoming->source_anchor : $existing->source_anchor,
            label: $incoming->label !== '' ? $incoming->label : $existing->label,
            value: $incoming->value ?? $existing->value,
            kind: $incoming->kind ?? $existing->kind,
            rate: $incoming->rate ?? $existing->rate,
            chapter_number: $incoming->chapter_number ?? $existing->chapter_number,
        );
    }

    private function decimalsCompatible(?string $left, ?string $right, int $scale): bool
    {
        if ($left === null || $right === null) {
            return true;
        }
        $normLeft = $scale === 6 ? (new QuantityDecimal($left))->numeric() : (new MoneyDecimal($left))->numeric();
        $normRight = $scale === 6 ? (new QuantityDecimal($right))->numeric() : (new MoneyDecimal($right))->numeric();

        return bccomp($normLeft, $normRight, $scale) === 0;
    }

    private function preferNonEmpty(?string $primary, ?string $fallback): ?string
    {
        if ($primary !== null && trim($primary) !== '') {
            return $primary;
        }

        return $fallback !== null && trim($fallback) !== '' ? $fallback : null;
    }
}
