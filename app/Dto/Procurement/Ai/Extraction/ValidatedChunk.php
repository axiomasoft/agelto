<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkKey;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;

final readonly class ValidatedChunk
{
    public ContentHash $subrangeKey;

    public ContentHash $outputHash;

    public string $canonicalRows;

    public ChunkKey $key;

    /** @param StructuredResult<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> $result */
    public function __construct(
        public ProcessUuid $id,
        public AnalysisWindowSnapshot $window,
        public RowRange|PageRange|PositionRange $range,
        public int $outputOrdinal,
        public ArtifactRef $outputRef,
        StructuredResult $result,
        public ?PositionRange $projectedFrom = null,
    ) {
        if ($result->disposition !== StructuredDisposition::Accepted
            || ! ($result->data instanceof ExtractionOutput
                || $result->data instanceof ExtractionOutputV2
                || $result->data instanceof PageExtractionOutput
                || $result->data instanceof PageExtractionOutputV2)
            || $outputOrdinal < 0) {
            throw new \InvalidArgumentException('Only validated output can become a chunk.');
        }
        $this->subrangeKey = $window->subrangeKey($range);
        $this->key = new ChunkKey($window->run->id, $window->windowKey, $window->run->recipe->hash, $this->subrangeKey, $outputOrdinal);
        // Includes every flat total node and the original source anchors, with no depth truncation.
        $this->canonicalRows = CanonicalJson::encode($result->data->toArray());
        $this->outputHash = ContentHash::of($this->canonicalRows);
        if ($range instanceof PositionRange && $window->run->source?->positions?->confidence === 'exact'
            && ExtractionSemanticValidator::positions($window->run->source->positions, $range, $result->data->rows)->missing !== []) {
            throw new \InvalidArgumentException('Incomplete position chunk.');
        }
        // Хеш строк защищает проекцию, sha256 объекта — весь ответ провайдера.
        if ($projectedFrom !== null) {
            $window->subrangeKey($projectedFrom);
            if (! $range instanceof PositionRange || $range->start < $projectedFrom->start || $range->end > $projectedFrom->end || $outputOrdinal !== 0) {
                throw new \InvalidArgumentException('Projection escapes receipt.');
            }
        } elseif ($outputRef->sha256 != $this->outputHash) {
            throw new \InvalidArgumentException('Validated output artifact hash mismatch.');
        }
        $snapshot = $window->run->recipe->tasks->task(TaskPurpose::Rows);
        $task = WindowExtractionTask::for($window, $range);
        if ($task->schema->hash !== $snapshot->schema->hash
            || (new StructuredTaskValidator(new CanonicalSchemaValidator))->validate($task, $this->canonicalRows, 'STOP')->disposition !== StructuredDisposition::Accepted) {
            throw new \InvalidArgumentException('Chunk contract/range/recipe drift.');
        }
    }

}
