<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;

/** Одна квитанция может закрыть несколько несмежных частей одного окна. */
final readonly class PositionBatch
{
    /** @param list<PositionRange> $accepted
     * @param  list<PositionRange>  $missing
     */
    private function __construct(public array $accepted, public array $missing) {}

    /** @param list<int> $coordinates */
    public static function partition(PositionManifest $manifest, PositionRange $range, array $coordinates): self
    {
        $seen = [];
        foreach ($coordinates as $coordinate) {
            $id = $manifest->locate($coordinate);
            if ($id === null || $id < $range->start || $id >= $range->end || isset($seen[$id])) {
                throw new \InvalidArgumentException('Duplicate or foreign position.');
            }
            $seen[$id] = true;
        }

        $parts = [[], []];
        for ($i = $range->start; $i < $range->end; $i = $end) {
            $found = isset($seen[$i]);
            $end = $i + 1;
            while ($end < $range->end && isset($seen[$end]) === $found) {
                $end++;
            }
            $parts[(int) $found][] = new PositionRange($i, $end);
        }

        return new self($parts[1], $parts[0]);
    }

    /** @return array{ExtractionCheckpoint,list<ValidatedChunk>} */
    public function project(AnalysisWindowSnapshot $window, ExtractionCheckpoint $checkpoint,
        PageExtractionOutput|PageExtractionOutputV2 $output, ArtifactRef $artifact): array
    {
        $source = $checkpoint->pending[0] ?? null;
        if (! $source instanceof PositionRange || $this->accepted === [] ||
            $artifact->sha256 != ContentHash::of(CanonicalJson::encode($output->toArray()))) {
            throw new \InvalidArgumentException('Invalid source for chunk projection.');
        }
        $chunks = [];
        $references = $checkpoint->acceptedChunks;
        $remainingTotals = $output->totals;
        foreach ($this->accepted as $range) {
            $owned = $window->anchorsFor($range);
            $part = clone $output;
            $part->rows = array_values(array_filter($output->rows, static fn ($row): bool => isset($owned[$row->source_anchor])));
            // У каждого итога ровно один владелец, даже если его вернули вместе
            // с пропуском. При доборе пропуска его координаты появятся снова.
            $part->totals = [];
            foreach ($remainingTotals as $index => $node) {
                if (isset($owned[$node->source_anchor])) {
                    $part->totals[] = $node;
                    unset($remainingTotals[$index]);
                }
            }
            $part->covered_pages = array_values(array_unique($owned));
            sort($part->covered_pages, SORT_NUMERIC);
            $key = $window->subrangeKey($range)->hex;
            $id = ProcessUuid::derived('analysis-chunk:'.$window->run->id->value.':'.$window->windowKey.':'.$window->run->recipe->hash->hex.':'.$key.':0');
            $chunk = new ValidatedChunk($id, $window, $range, 0, $artifact,
                new StructuredResult(StructuredDisposition::Accepted, $part), $source);
            $chunks[] = $chunk;
            $references[] = new ChunkReference($chunk->id, $chunk->outputHash);
        }

        return [new ExtractionCheckpoint([...$this->missing, ...array_slice($checkpoint->pending, 1)], $references, $checkpoint->splitCount), $chunks];
    }
}
