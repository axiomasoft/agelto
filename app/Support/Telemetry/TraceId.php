<?php

declare(strict_types=1);

namespace App\Support\Telemetry;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use Illuminate\Support\Facades\Context;

/**
 * Канонический 32-символьный lowercase hex идентификатор сквозной корреляции (trace_id).
 */
final class TraceId
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        if (preg_match('/^[0-9a-f]{32}$/iD', $value) === 1) {
            return strtolower($value);
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1) {
            return strtolower(str_replace('-', '', $value));
        }

        return null;
    }

    public static function fromUuid(string|ProcessUuid $uuid): string
    {
        if ($uuid instanceof ProcessUuid) {
            return str_replace('-', '', $uuid->value);
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $uuid) === 1) {
            return strtolower(str_replace('-', '', $uuid));
        }

        throw new \InvalidArgumentException('Expected a canonical UUID for trace_id.');
    }

    public static function current(): ?string
    {
        try {
            return self::normalize(Context::get('trace_id'));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }
}
