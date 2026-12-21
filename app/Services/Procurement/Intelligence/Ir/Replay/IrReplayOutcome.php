<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

/**
 * Результат выполнения одного `IrReplayAdapter` на одном слепке `document-ir/1`.
 */
final readonly class IrReplayOutcome
{
    /**
     * @param  array<string, mixed>  $metrics
     */
    public function __construct(
        public bool $processed,
        public bool $error = false,
        public ?string $reason = null,
        public array $metrics = [],
    ) {}

    /**
     * @param  array<string, mixed>  $metrics
     */
    public static function processed(array $metrics = []): self
    {
        return new self(processed: true, error: false, reason: null, metrics: $metrics);
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    public static function failed(string $reason, array $metrics = []): self
    {
        return new self(processed: false, error: true, reason: $reason, metrics: $metrics);
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    public static function skipped(string $reason, array $metrics = []): self
    {
        return new self(processed: false, error: false, reason: $reason, metrics: $metrics);
    }
}
