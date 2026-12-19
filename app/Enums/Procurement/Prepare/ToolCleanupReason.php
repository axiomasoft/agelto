<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Prepare;

enum ToolCleanupReason: string
{
    case ProcessAlive = 'process_alive';
    case ConfirmationMissing = 'confirmation_missing';
    case ConfirmationInvalid = 'confirmation_invalid';
    case MarkerActive = 'marker_active';

    /** @param  array<array-key, mixed>|null  $receipt */
    public static function detect(
        bool $running,
        bool $receiptExists,
        #[\SensitiveParameter] ?array $receipt,
        #[\SensitiveParameter] string $token,
        bool $markerActive,
    ): ?self {
        return match (true) {
            $running => self::ProcessAlive,
            ! $receiptExists => self::ConfirmationMissing,
            ($receipt['stopped'] ?? null) !== true,
            ! is_string($receipt['token'] ?? null),
            ! hash_equals($token, $receipt['token']) => self::ConfirmationInvalid,
            $markerActive => self::MarkerActive,
            default => null,
        };
    }
}
