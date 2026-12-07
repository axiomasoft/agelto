<?php

declare(strict_types=1);

namespace App\Enums\Llm;

/**
 * State of an AgentHub async operation; stored as a `text` column validated by this PHP enum.
 *
 * `uploading` and `submitting` are local steps before the hub accepts the job; the hub
 * reports every other value itself. Terminal states never change once stored.
 */
enum AsyncOperationStatus: string
{
    case Uploading = 'uploading';
    case Submitting = 'submitting';
    case Queued = 'queued';
    case Ingesting = 'ingesting';
    case Running = 'running';
    case Validating = 'validating';
    case Repairing = 'repairing';
    case Completed = 'completed';
    case Failed = 'failed';
    case ValidationFailed = 'validation_failed';
    case Cancelled = 'cancelled';
    case UnknownOutcome = 'unknown_outcome';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::Failed, self::ValidationFailed, self::Cancelled, self::UnknownOutcome => true,
            default => false,
        };
    }

    /** A state the hub can report, as opposed to a local step before it accepted the job. */
    public function isReportedByHub(): bool
    {
        return $this !== self::Uploading && $this !== self::Submitting;
    }

    /** Hub payloads carry upper-case status names. */
    public static function fromHub(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(strtolower($value)) : null;
    }

    /** @return list<string> */
    public static function terminalValues(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->isTerminal()),
        ));
    }
}
