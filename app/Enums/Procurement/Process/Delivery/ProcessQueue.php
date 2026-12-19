<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Delivery;

enum ProcessQueue: string
{
    case Listing = 'process-listing';
    case Acquisition = 'process-acquisition';
    case Download = 'process-download';
    case Prepare = 'process-prepare';
    case Ai = 'process-ai';
    case Publication = 'process-publication';

    public function connection(): ProcessConnection
    {
        return match ($this) {
            self::Listing, self::Prepare => ProcessConnection::Long,
            self::Acquisition, self::Publication => ProcessConnection::Short,
            self::Download => ProcessConnection::Download,
            self::Ai => ProcessConnection::Ai,
        };
    }

    /** @return array{connection: string, queue: string, job_timeout: int} */
    public function route(int $jobTimeout): array
    {
        return ['connection' => $this->connection()->value, 'queue' => $this->value, 'job_timeout' => $jobTimeout];
    }

    public function waitKey(): string
    {
        return $this->connection()->value.':'.$this->value;
    }
}
