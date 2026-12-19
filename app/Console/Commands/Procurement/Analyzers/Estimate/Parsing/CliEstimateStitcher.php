<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\StructuredDisposition;

final readonly class CliEstimateStitcher
{
    public function __construct(
        private ChunkStitcher $chunkStitcher,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $chunks
     * @param  list<PageRange>|null  $windowRanges
     * @param  array<string, mixed>|null  $passportMetadata
     * @return array{0: list<AnchoredEstimateRow>, 1: list<FlatTotalNode>, 2: array<string, mixed>, 3: ?string, 4: string, 5: ?string}
     */
    public function stitchChunksForVerification(
        array $chunks,
        ?PageSourceManifest $manifest,
        ?array $windowRanges,
        ?AnalysisRecipe $recipe,
        ?array $passportMetadata = null,
    ): array {
        $normalized = [];
        $inferredRanges = [];
        $allAnchors = [];
        $mergedPassport = [];
        $totalAmount = null;
        $currency = $recipe !== null ? $recipe->currency : 'RUB';
        $estimateNumber = null;

        foreach ($chunks as $idx => $chunk) {
            if (is_array($chunk['passport'] ?? null)) {
                /** @var array<string, mixed> $chunkPassport */
                $chunkPassport = $chunk['passport'];
                $mergedPassport = array_merge($mergedPassport, array_filter($chunkPassport, static fn (mixed $v): bool => $v !== null));
            }
            if (is_string($chunk['total_amount'] ?? null)) {
                $totalAmount = $chunk['total_amount'];
            }
            if (is_string($chunk['currency'] ?? null) && $chunk['currency'] !== '') {
                $currency = $chunk['currency'];
            }
            if (is_string($chunk['estimate_number'] ?? null) && $chunk['estimate_number'] !== '') {
                $estimateNumber = $chunk['estimate_number'];
            }

            $rawRows = is_array($chunk['rows'] ?? null) ? $chunk['rows'] : [];
            $normRows = [];
            $rowPages = [];
            foreach ($rawRows as $rPos => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $isAnchored = is_array($entry['row'] ?? null);
                /** @var array<string, mixed> $rowData */
                $rowData = $isAnchored ? $entry['row'] : $entry;
                $pageIdx = is_int($entry['page_index'] ?? null) ? $entry['page_index'] : $idx;
                $lineInPage = $rPos + 1;
                $rowIndex = is_int($rowData['row_index'] ?? null) ? $rowData['row_index'] : ($pageIdx * 100000 + $lineInPage);
                $rowData['row_index'] = $rowIndex;
                $anchor = is_string($entry['source_anchor'] ?? null) && $entry['source_anchor'] !== ''
                    ? $entry['source_anchor']
                    : 'page:'.$pageIdx.':line:'.($rowIndex - $pageIdx * 100000 > 0 ? $rowIndex - $pageIdx * 100000 : $lineInPage);
                $rowData['source_location'] = is_string($rowData['source_location'] ?? null) && $rowData['source_location'] !== ''
                    ? $rowData['source_location']
                    : $anchor;
                $estimateOrd = is_int($entry['estimate_ordinal'] ?? null) ? $entry['estimate_ordinal'] : 1;

                $normEntry = [
                    'estimate_ordinal' => $estimateOrd,
                    'page_index' => $pageIdx,
                    'source_anchor' => $anchor,
                    'row' => $rowData,
                ];
                foreach (['fot_curr', 'nr_rate_base', 'nr_coeff', 'nr_rate_applied', 'nr_amount', 'nr_table_item', 'sp_rate_base', 'sp_coeff', 'sp_rate_applied', 'sp_amount'] as $optField) {
                    if (array_key_exists($optField, $entry) && $entry[$optField] !== null) {
                        $normEntry[$optField] = $entry[$optField];
                    }
                }
                $normRows[] = $normEntry;
                $rowPages[] = $pageIdx;
                $allAnchors[$anchor] = $pageIdx;
            }

            $rawTotals = is_array($chunk['totals'] ?? null) ? $chunk['totals'] : [];
            $normTotals = [];
            $defaultTotalPage = $rowPages !== [] ? max($rowPages) : $idx;
            foreach ($rawTotals as $tPos => $node) {
                if (! is_array($node)) {
                    continue;
                }
                $nodeId = is_string($node['node_id'] ?? null) && $node['node_id'] !== '' ? $node['node_id'] : 't-'.$tPos;
                $totalAnchor = is_string($node['source_anchor'] ?? null) && $node['source_anchor'] !== ''
                    ? $node['source_anchor']
                    : 't-'.$defaultTotalPage.'-'.$nodeId;
                $totalPage = is_int($node['page_index'] ?? null) ? $node['page_index'] : $defaultTotalPage;
                $allAnchors[$totalAnchor] = $totalPage;
                $normTotals[] = array_merge($node, [
                    'node_id' => $nodeId,
                    'estimate_ordinal' => is_int($node['estimate_ordinal'] ?? null) ? $node['estimate_ordinal'] : 1,
                    'page_index' => $totalPage,
                    'source_anchor' => $totalAnchor,
                    'kind' => is_string($node['kind'] ?? null) ? $node['kind'] : TotalKind::Other->value,
                ]);
            }

            $range = $windowRanges[$idx] ?? null;
            if (! $range instanceof PageRange) {
                $covered = is_array($chunk['covered_pages'] ?? null) ? array_values(array_filter($chunk['covered_pages'], 'is_int')) : [];
                $pages = $covered !== [] ? $covered : ($rowPages !== [] ? $rowPages : [$idx]);
                $minP = min($pages);
                $maxP = max($pages);
                $range = new PageRange($minP, max($minP + 1, $maxP + 1));
            }
            $coveredPages = is_array($chunk['covered_pages'] ?? null) && $chunk['covered_pages'] !== []
                ? array_values(array_filter($chunk['covered_pages'], 'is_int'))
                : range($range->start, $range->end - 1);

            $inferredRanges[] = $range;
            $normalized[] = [
                'rows' => $normRows,
                'totals' => $normTotals,
                'covered_pages' => $coveredPages,
            ];
        }

        if ($normalized === []) {
            return [[], [], $mergedPassport, $totalAmount, $currency, $estimateNumber];
        }

        $stitched = $this->tryStitchViaChunkStitcher($normalized, $inferredRanges, $allAnchors, $manifest, $recipe, $passportMetadata);
        if ($stitched !== null) {
            return [$stitched->rows, $stitched->totals, array_merge($mergedPassport, $stitched->passport ?? []), $totalAmount, $currency, $estimateNumber];
        }

        // Fallback structural deduplication for ad-hoc test slices whose ranges do not form a contiguous AnalysisWindowPlan.
        $dedupRows = [];
        $seenRowIndices = [];
        $dedupTotals = [];
        foreach ($normalized as $chunkData) {
            $output = PageExtractionOutput::from($chunkData);
            foreach ($output->rows as $row) {
                if (! isset($dedupRows[$row->source_anchor]) && ! isset($seenRowIndices[$row->row->row_index])) {
                    $dedupRows[$row->source_anchor] = $row;
                    $seenRowIndices[$row->row->row_index] = true;
                }
            }
            foreach ($output->totals as $node) {
                $dedupTotals[$node->node_id] ??= $node;
            }
        }
        $orderedRows = array_values($dedupRows);
        usort($orderedRows, static fn (AnchoredEstimateRow $a, AnchoredEstimateRow $b): int => $a->row->row_index <=> $b->row->row_index);

        return [$orderedRows, array_values($dedupTotals), $mergedPassport, $totalAmount, $currency, $estimateNumber];
    }

    /**
     * @param  list<array<string, mixed>>  $normalized
     * @param  list<PageRange>  $ranges
     * @param  array<string, int>  $allAnchors
     * @param  array<string, mixed>|null  $passportMetadata
     */
    private function tryStitchViaChunkStitcher(
        array $normalized,
        array $ranges,
        array $allAnchors,
        ?PageSourceManifest $manifest,
        ?AnalysisRecipe $recipe,
        ?array $passportMetadata = null,
    ): ?StitchedEstimate {
        if ($ranges === []) {
            return null;
        }
        try {
            $spans = [];
            $ends = [];
            foreach ($ranges as $r) {
                $spans[] = max(1, $r->end - $r->start);
                $ends[] = $r->end;
            }
            $span = max($spans);
            $overlap = count($ranges) >= 2 ? max(0, $ranges[0]->end - $ranges[1]->start) : 0;
            $requiredStart = $ranges[0]->start;
            $requiredEnd = max(1, max($ends));
            $required = new PageRange($requiredStart, $requiredEnd);

            $repHash = $manifest !== null ? $manifest->representationHash : ContentHash::of('cli-verify-rep');
            if ($manifest !== null) {
                $effectiveManifest = $manifest;
            } else {
                $manifestAnchors = $allAnchors;
                for ($p = 0; $p < $requiredEnd; $p++) {
                    $manifestAnchors['page:'.$p] = $p;
                }
                $effectiveManifest = new PageSourceManifest(
                    representationHash: $repHash,
                    pageCount: $requiredEnd,
                    anchors: $manifestAnchors,
                    blankPages: [],
                );
            }
            $coverage = new CoverageStrategy(windowSpan: $span, overlap: min($overlap, max(0, $span - 1)));
            $effectiveRecipe = $recipe ?? $this->syntheticVerificationRecipe($coverage);
            $runId = ProcessUuid::derived('cli-verify-run');
            $run = new AnalysisRunSnapshot(
                id: $runId,
                documentVersionId: 1,
                representationId: 1,
                representationHash: $repHash,
                recipe: $effectiveRecipe,
                generation: 1,
                expectedDocumentHeadGeneration: 1,
                expectedAnalysisGeneration: 1,
                requestedReason: 'cli_verify',
                source: $effectiveManifest,
            );

            $windows = [];
            $validatedChunks = [];
            foreach ($normalized as $i => $chunkData) {
                $range = $ranges[$i];
                $window = new AnalysisWindowSnapshot(
                    id: ProcessUuid::derived('cli-verify-window:'.$i),
                    run: $run,
                    windowKey: 'w'.$i,
                    range: $range,
                    estimateOrdinal: 1,
                    sourceAnchors: $effectiveManifest->anchorsFor($range),
                );
                $windows[] = $window;
                $output = PageExtractionOutput::from($chunkData);
                $encoded = CanonicalJson::encode($output->toArray());
                $validatedChunks[] = new ValidatedChunk(
                    id: ProcessUuid::derived('cli-verify-chunk:'.$i),
                    window: $window,
                    range: $range,
                    outputOrdinal: 0,
                    outputRef: new ArtifactRef('local', 'cli-chunk-'.$i, ContentHash::of($encoded)),
                    result: new StructuredResult(StructuredDisposition::Accepted, $output),
                );
            }

            $plan = new AnalysisWindowPlan($run, 1, $required, $windows);

            return $this->chunkStitcher->stitch($plan, $validatedChunks, $passportMetadata);
        } catch (\Throwable) {
            return null;
        }
    }

    private function syntheticVerificationRecipe(CoverageStrategy $coverage): AnalysisRecipe
    {
        $prompt = new PromptSnapshot('cli verify', 1);
        $schema = (new StructuredTask(
            PageExtractionOutput::class,
            $prompt,
            TaskPurpose::Rows,
            new ExtractionSemanticValidator(new PageRange(0, 1), 1, []),
            new CanonicalSchema((new JsonSchemaGenerator)->generate(PageExtractionOutput::class, canonical: true)),
        ))->schema;

        return new AnalysisRecipe(
            preparationHash: ContentHash::of('cli-verify-prep'),
            analyzerVersion: 'estimate-pages/1',
            tasks: new TaskManifest([
                new TaskSnapshot(TaskPurpose::Rows, $prompt, $schema),
            ]),
            llm: new PinnedLlmContext(BuiltinProvider::OpenAi->value, 'default', 'v1', 'gpt-6.2-sol', 'default', [], []),
            coverage: $coverage,
            currency: 'RUB',
            locale: 'ru-RU',
            arithmetic: new ExtractionArithmeticPolicy('0.01', '0.01'),
        );
    }
}
