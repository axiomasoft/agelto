<?php

declare(strict_types=1);

namespace App\Dto\Llm\AgentHub;

use Illuminate\Support\Str;

final readonly class AsyncOperationAck
{
    public const array ACTIVE = ['queued', 'ingesting', 'running', 'validating', 'repairing'];

    public const array TERMINAL = ['completed', 'failed', 'validation_failed', 'cancelled', 'unknown_outcome'];

    public function __construct(public string $jobId, public string $status)
    {
        if (! Str::isUuid($jobId) || ! in_array($status, [...self::ACTIVE, ...self::TERMINAL], true)) {
            throw new \InvalidArgumentException('Invalid AgentHub job metadata.');
        }
    }

    /** @param array<string,mixed> $metadata */
    public static function fromMetadata(array $metadata): self
    {
        return new self(is_string($metadata['job_id'] ?? null) ? $metadata['job_id'] : '',
            is_string($metadata['status'] ?? null) ? strtolower($metadata['status']) : '');
    }
}
