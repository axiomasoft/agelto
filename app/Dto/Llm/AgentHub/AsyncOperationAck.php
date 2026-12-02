<?php

declare(strict_types=1);

namespace App\Dto\Llm\AgentHub;

use App\Enums\Llm\AsyncOperationStatus;
use Illuminate\Support\Str;

final readonly class AsyncOperationAck
{
    public function __construct(public string $jobId, public AsyncOperationStatus $status)
    {
        if (! Str::isUuid($jobId) || ! $status->isReportedByHub()) {
            throw new \InvalidArgumentException('Invalid AgentHub job metadata.');
        }
    }

    /** @param array<string,mixed> $metadata */
    public static function fromMetadata(array $metadata): self
    {
        $status = AsyncOperationStatus::fromHub($metadata['status'] ?? null)
            ?? throw new \InvalidArgumentException('Invalid AgentHub job metadata.');

        return new self(is_string($metadata['job_id'] ?? null) ? $metadata['job_id'] : '', $status);
    }
}
