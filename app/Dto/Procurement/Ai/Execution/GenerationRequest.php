<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use Spatie\LaravelData\Data;

/** @template T of Data */
final readonly class GenerationRequest
{
    /**
     * @param  StructuredTask<T>  $task
     * @param  array<string, mixed>  $fields
     */
    public function __construct(
        public AnalysisRunSnapshot $run,
        public ContentHash $inputHash,
        public int $ordinal,
        public StructuredTask $task,
        public ExecutionContext $context,
        public array $fields,
        public bool $requiresRawPdfVisionFlag = false,
        public ?string $taskPurpose = null,
        public ?string $targetIdentity = null,
        public ?string $contextScope = null,
    ) {}
}
