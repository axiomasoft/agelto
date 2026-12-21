<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

/**
 * Единый структурированный ответ read-only операций агента (S06, 05-search.md).
 */
final readonly class AgentOperationResponse
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $coverage
     * @param  array<string, mixed>  $data
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $callId,
        public string $operation,
        public AgentOperationStatus $status,
        public ?string $snapshotId,
        public ?string $selectionId,
        public string $asOf,
        public array $filters = [],
        public array $coverage = [],
        public array $data = [],
        public array $warnings = [],
        public ?string $cursor = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}

    /**
     * @return array{
     *     call_id: string,
     *     operation: string,
     *     status: string,
     *     snapshot_id: ?string,
     *     selection_id: ?string,
     *     as_of: string,
     *     filters: array<string, mixed>,
     *     coverage: array<string, mixed>,
     *     data: array<string, mixed>,
     *     warnings: list<string>,
     *     cursor: ?string,
     *     error_code: ?string,
     *     error_message: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'call_id' => $this->callId,
            'operation' => $this->operation,
            'status' => $this->status->value,
            'snapshot_id' => $this->snapshotId,
            'selection_id' => $this->selectionId,
            'as_of' => $this->asOf,
            'filters' => $this->filters,
            'coverage' => $this->coverage,
            'data' => $this->data,
            'warnings' => $this->warnings,
            'cursor' => $this->cursor,
            'error_code' => $this->errorCode,
            'error_message' => $this->errorMessage,
        ];
    }
}
