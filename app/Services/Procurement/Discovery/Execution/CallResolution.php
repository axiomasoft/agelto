<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

enum CallResolution: string
{
    case Unknown = 'unknown';
    case Submitted = 'submitted';
    case Lost = 'lost';
    case Expired = 'resolution_expired';
    case Conflict = 'receipt_conflict';
    case Released = 'released';
    case Abandoned = 'abandoned';

    public static function decide(Receipt|MissingReceipt $result, bool $expired, bool $contracted, ?string $priorHash): self
    {
        if ($result instanceof MissingReceipt) {
            return $result === MissingReceipt::NotFound && $expired && $contracted && $priorHash === null
                ? self::Lost : self::Unknown;
        }
        if ($priorHash !== null && ! hash_equals($priorHash, hash('sha256', $result->body))) {
            return self::Conflict;
        }

        return $expired ? self::Expired : self::Submitted;
    }
}
