<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Admission;

use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Enums\Procurement\Document\AdmissionStopReason;
use App\Enums\Procurement\Process\Core\LaneKey;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Process\Process;

final readonly class DiskBudget
{
    public function __construct(
        private int $minBytes,
        private int $minInodes,
        private int $percent,
        private int $resumeBytes,
        private int $resumeInodes,
        private int $reservationInodes,
    ) {
        if (min($minBytes, $minInodes, $percent, $resumeBytes, $resumeInodes, $reservationInodes) < 1 || $percent >= 100) {
            throw new \InvalidArgumentException('Missing or invalid document volume margins.');
        }
    }

    public static function configured(): self
    {
        return new self(...array_map(static fn (string $key): int => Config::integer('documents.backpressure.'.$key),
            ['min_free_bytes', 'min_free_inodes', 'min_free_percent', 'resume_bytes', 'resume_inodes', 'reservation_inodes']));
    }

    public function reason(int $size, int $free, int $inodes, int $available, int $reserved, int $requests, bool $resume,
        int $pendingBytes = 0, int $pendingRequests = 0): ?string
    {
        if (min($size, $inodes) <= 0 || min($free, $available, $reserved, $requests) < 0 || $free > $size || $available > $inodes) {
            return AdmissionStopReason::CapacityUnknown->value;
        }
        $bytes = max($this->minBytes, ceil($size * $this->percent / 100));
        $files = max($this->minInodes, ceil($inodes * $this->percent / 100));

        return match (true) {
            $free - $reserved - ($resume ? 0 : max($this->resumeBytes, $pendingBytes)) < $bytes => AdmissionStopReason::Bytes->value,
            $available - $requests * $this->reservationInodes - ($resume ? 0 : max($this->resumeInodes, $pendingRequests * $this->reservationInodes)) < $files => AdmissionStopReason::Inodes->value,
            default => null,
        };
    }

    /**
     * Active upper bounds stay charged until verified cleanup or durable commit.
     *
     * @param  array<string,array{int,int}>  $pending
     * @return array{download:?string, prepare:?string}
     */
    public function check(string $reservations, ?StorageReservationRequest $request = null, array $pending = []): array
    {
        $disks = array_map(static fn (string $key): string => Config::string('documents.'.$key),
            ['download.disk', 'download.temporary_disk', 'prepare.disk', 'prepare.temporary_disk']);

        return $this->measure($reservations, $disks, $request, $pending);
    }

    /** @param  array<string,array{int,int}>  $pending */
    public function collectionStop(string $reservations, array $pending): ?string
    {
        // Keep existing reservations charged, including work issued before the document pause.
        $disks = ['local', Config::string('acquisition.raw_html_disk'), Config::string('documents.disk'), ...array_keys($pending)];

        return $this->measure($reservations, $disks, null, $pending)[LaneKey::Download->value];
    }

    /**
     * @param  list<string>  $disks
     * @param  array<string,array{int,int}>  $pending
     * @return array{download:?string, prepare:?string}
     */
    private function measure(string $reservations, array $disks, ?StorageReservationRequest $request, array $pending): array
    {
        $unknown = [LaneKey::Download->value => AdmissionStopReason::CapacityUnknown->value, LaneKey::Prepare->value => AdmissionStopReason::CapacityUnknown->value];
        $stops = [LaneKey::Download->value => null, LaneKey::Prepare->value => null];
        $charges = json_decode($reservations, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($charges)) {
            return $unknown;
        }
        foreach ($disks as $disk) {
            $charges[$disk] ??= [0, 0];
        }
        if ($request !== null) {
            $charges[$request->disk] ??= [0, 0];
        }
        $paths = Config::array('documents.backpressure.volumes');
        $volumes = [];
        foreach ($charges as $disk => $charge) {
            $path = $paths[$disk] ?? null;
            if (! is_string($path) || ! str_starts_with($path, '/') || ! is_array($charge)
                || ! is_int($charge[0] ?? null) || ! is_int($charge[1] ?? null) || min($charge[0], $charge[1]) < 0) {
                return $unknown;
            }
            // The same long-lived worker may observe a replacement mount.
            clearstatcache(true, $path);
            $stat = @stat($path);
            if ($stat === false) {
                return $unknown;
            }
            $dev = $stat['dev'];
            $volumes[$dev] ??= [$path, 0, 0, 0, 0];
            $new = $request !== null && $request->disk === (string) $disk;
            if ($charge[0] > PHP_INT_MAX - $volumes[$dev][1] - ($new ? $request->byteUpperBound : 0)
                || $charge[1] > PHP_INT_MAX - $volumes[$dev][2] - (int) $new) {
                return $unknown;
            }
            $volumes[$dev][1] += $charge[0] + ($new ? $request->byteUpperBound : 0);
            $volumes[$dev][2] += $charge[1] + (int) $new;
            $volumes[$dev][3] += $pending[$disk][0] ?? 0;
            $volumes[$dev][4] += $pending[$disk][1] ?? 0;
        }
        foreach ($volumes as [$path,$reserved,$requests,$pendingBytes,$pendingRequests]) {
            $probe = new Process(['/usr/bin/df', '-B1', '--output=size,avail,itotal,iavail', '--', $path], env: ['LC_ALL' => 'C']);
            $probe->setTimeout(1);
            try {
                if ($probe->run() !== 0 || ! preg_match('/\n\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/D', $probe->getOutput(), $m)) {
                    return $unknown;
                }
            } catch (\RuntimeException) {
                return $unknown;
            }
            foreach ([LaneKey::Download->value, LaneKey::Prepare->value] as $lane) {
                $stops[$lane] ??= $this->reason((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], $reserved, $requests, $lane === LaneKey::Prepare->value, $pendingBytes, $pendingRequests);
            }
        }

        return $stops;
    }
}
