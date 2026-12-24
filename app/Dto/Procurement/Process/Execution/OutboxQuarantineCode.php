<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Execution;

use App\Enums\Procurement\Process\Projection\ProjectionApplyStatus;

final readonly class OutboxQuarantineCode
{
    public const string PREFIX = 'quarantined_';

    public const string PAYLOAD_TOO_LARGE = 'payload_too_large';

    public const string SCHEMA_UNSUPPORTED = ProjectionApplyStatus::SchemaUnsupported->value;

    public const string PAYLOAD_INVALID = 'payload_invalid';

    public const string LANE_MISSING = 'lane_missing';

    public const string ROUTE_MISSING = 'route_missing';

    public const string APPLY_FAILED = 'apply_failed';

    private function __construct(public string $value) {}

    public static function forMessage(string $reason, bool $projection): self
    {
        return new self(self::PREFIX.($projection ? 'projection_' : '').$reason);
    }
}
