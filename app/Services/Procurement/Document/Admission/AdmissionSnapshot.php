<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Admission;

use App\Enums\Procurement\Document\AdmissionStopReason;
use App\Enums\Procurement\Process\Core\LaneKey;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class AdmissionSnapshot
{
    public string $id;

    public function __construct(
        public string $policyVersion,
        public ?int $dbMillis,
        public int $ttlMillis,
        public int $maxDownloaded,
        public int $maxPrepared,
        public int $downloaded,
        public int $prepared,
        public int $bytes,
        public int $downloadBytes,
        public int $prepareBytes,
        public int $operator = 0,
        public int $awaitingResume = 0,
        public ?string $automaticStop = null,
        public ?string $diskStop = null,
        public int $batchLimit = PHP_INT_MAX,
        public ?string $downloadStop = null,
        public int $initialOccupied = 0,
        public int $initialDownloads = 0,
        public int $manualDownloads = 0,
        public int $operatorBytes = 0,
        public int $awaitingBytes = 0,
        public int $recentGrants = 0,
        public bool $manualTurn = true,
        public int $initialPreparing = 0,
        public int $initialScreening = 0,
        public ?int $legacyPrepared = null,
        public int $unknownCodes = 0,
        public int $quarantineBytes = 0,
    ) {
        // Independent processes reading the same state during one feed interval agree on its ID.
        $fields = func_get_args();
        $fields[1] = $dbMillis === null ? null : intdiv($dbMillis, $ttlMillis);
        $this->id = hash('sha256', serialize($fields));
    }

    /** @return list<string> */
    public function stages(int $limit): array
    {
        return array_slice([
            ...array_fill(0, $this->initialDownloads, StageCode::Download->value),
            ...array_fill(0, $this->initialPreparing, StageCode::Prepare->value),
            ...array_fill(0, $this->initialScreening, StageCode::Screening->value),
        ], 0, max(0, $limit));
    }

    public function initialLimit(int $limit, bool $automatic, bool $competing = false, bool $manualTurn = false): int
    {
        // A slow screening still occupies a source slot, but no longer needs a transfer.
        $remaining = min(
            $limit - $this->initialOccupied,
            min($limit, $this->batchLimit) - max($this->initialDownloads, $this->recentGrants),
        );
        $free = $this->grantLimit(LaneKey::Download->value, $remaining, $this->initialDownloads, $automatic);
        if (! $competing || $free === 0) {
            return $free;
        }
        if ($free === 1) {
            return (int) ($manualTurn !== $automatic);
        }

        return $automatic ? $free : $free - 1;
    }

    public function expired(int $dbMillis): bool
    {
        return $this->dbMillis === null || $dbMillis < $this->dbMillis || $dbMillis - $this->dbMillis >= $this->ttlMillis;
    }

    public function reason(string $lane, int $outstanding = 0, bool $automatic = false): ?string
    {
        if (! in_array($lane, [LaneKey::Download->value, LaneKey::Prepare->value], true)) {
            return null;
        }
        $bytes = $lane === LaneKey::Download->value ? $this->downloadBytes : $this->prepareBytes;

        return match (true) {
            $this->diskStop !== null => $this->diskStop,
            $lane === LaneKey::Download->value && $this->downloadStop !== null => $this->downloadStop,
            $bytes > 0 && $this->bytes >= $bytes => AdmissionStopReason::Bytes->value,
            $lane === LaneKey::Download->value && $this->maxDownloaded > 0 && $this->downloaded >= $this->maxDownloaded => AdmissionStopReason::Downloaded->value,
            $this->maxPrepared > 0 && $this->prepared >= $this->maxPrepared => AdmissionStopReason::Prepared->value,
            $this->remaining($lane, $outstanding) === 0 => AdmissionStopReason::Slots->value,
            $automatic && $lane === LaneKey::Download->value => $this->automaticStop,
            default => null,
        };
    }

    public function grantLimit(string $lane, int $requested, int $outstanding, bool $automatic = false): int
    {
        if (! in_array($lane, [LaneKey::Download->value, LaneKey::Prepare->value], true)) {
            return $requested;
        }

        return $this->reason($lane, $outstanding, $automatic) === null
            ? max(0, min($requested, $this->remaining($lane, $outstanding), $this->batchLimit)) : 0;
    }

    private function remaining(string $lane, int $outstanding): int
    {
        [$limit, $depth] = $lane === LaneKey::Download->value
            ? [$this->maxDownloaded, $this->downloaded] : [$this->maxPrepared, $this->prepared];

        return $limit === 0 ? PHP_INT_MAX : max(0, $limit - $depth - max(0, $outstanding));
    }
}
