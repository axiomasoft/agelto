<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Schema\CanonicalJson;

final readonly class AnalysisRunSnapshot
{
    public function __construct(
        public ProcessUuid $id,
        public int $documentVersionId,
        public int $representationId,
        public ContentHash $representationHash,
        public AnalysisRecipe $recipe,
        public int $generation,
        public int $expectedDocumentHeadGeneration,
        public int $expectedAnalysisGeneration,
        public string $requestedReason,
        public ?ProcessUuid $supersedesRunId = null,
        public ?PageSourceManifest $source = null,
        public AnalysisRunRole $runRole = AnalysisRunRole::Default,
        public AnalysisInputMode $inputMode = AnalysisInputMode::WindowedStructured,
        public ?ProcessUuid $basisRunId = null,
    ) {
        if (min($documentVersionId, $representationId, $generation, $expectedDocumentHeadGeneration, $expectedAnalysisGeneration) < 1 || $requestedReason === '') {
            throw new \InvalidArgumentException('Invalid analysis run identity.');
        }
    }

    public function usesPositionPlan(): bool
    {
        return $this->recipe->analyzerVersion === AnalysisRecipe::POSITION_ANALYZER;
    }

    public function screeningInputHash(): ContentHash
    {
        return new ContentHash(CanonicalJson::hash(['version' => 1, 'task_purpose' => TaskPurpose::Screening->value, 'run_id' => $this->id->value,
            'document_version_id' => $this->documentVersionId, 'representation_hash' => $this->representationHash->hex,
            'recipe_hash' => $this->recipe->hash->hex]));
    }

    public function screeningSecondOpinionInputHash(): ContentHash
    {
        return new ContentHash(CanonicalJson::hash(['version' => 1, 'task_purpose' => FailoverScope::ScreeningSecondOpinion->value, 'run_id' => $this->id->value,
            'document_version_id' => $this->documentVersionId, 'representation_hash' => $this->representationHash->hex,
            'recipe_hash' => $this->recipe->hash->hex]));
    }

    public function discoveryInputHash(PageRange $range): ContentHash
    {
        if ($this->source === null || $range->end > $this->source->pageCount) {
            throw new \InvalidArgumentException('Independent source page manifest required.');
        }

        return new ContentHash(CanonicalJson::hash(['version' => 1, 'task_purpose' => TaskPurpose::Discovery->value, 'run_id' => $this->id->value,
            'representation_hash' => $this->representationHash->hex, 'recipe_hash' => $this->recipe->hash->hex, 'range' => $range->fields()]));
    }

    /** @return non-empty-list<PageRange> */
    public function initialDiscoveryRanges(): array
    {
        $pageCount = $this->source->pageCount ?? throw new \InvalidArgumentException('Independent source page manifest required.');
        if (! $this->usesPositionPlan() && $this->recipe->analyzerVersion !== AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER) {
            return [new PageRange(0, $pageCount)];
        }

        // The serialized discovery checkpoint supports at most 256 pending ranges.
        $span = max($this->recipe->coverage->windowSpan, intdiv($pageCount + 255, 256));
        $ranges = [new PageRange(0, min($span, $pageCount))];
        for ($start = $span; $start < $pageCount; $start += $span) {
            $ranges[] = new PageRange($start, min($start + $span, $pageCount));
        }

        return $ranges;
    }

    public function techSpecProposalInputHash(): ContentHash
    {
        return new ContentHash(CanonicalJson::hash([
            'version' => 1,
            'task_purpose' => TaskPurpose::ExtractTechSpecProposal->value,
            'run_id' => $this->id->value,
            'document_version_id' => $this->documentVersionId,
            'representation_hash' => $this->representationHash->hex,
            'recipe_hash' => $this->recipe->hash->hex,
        ]));
    }

    public function columnMapperInputHash(): ContentHash
    {
        return new ContentHash(CanonicalJson::hash([
            'version' => 1,
            'task_purpose' => TaskPurpose::ColumnMapper->value,
            'run_id' => $this->id->value,
            'document_version_id' => $this->documentVersionId,
            'representation_hash' => $this->representationHash->hex,
            'recipe_hash' => $this->recipe->hash->hex,
        ]));
    }
}
