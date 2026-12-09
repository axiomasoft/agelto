<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class TaskStatusDto
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?string $error = null,
        public array $raw = [],
    ) {}

    public function isFinished(): bool
    {
        return $this->status === 'finished';
    }

    public function isFailed(): bool
    {
        return $this->status === 'error';
    }

    public function isPending(): bool
    {
        return ! $this->isFinished() && ! $this->isFailed();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?string $error = null): self
    {
        return new self(
            id: DtoCast::str($data['id'] ?? null),
            status: DtoCast::str($data['status'] ?? null),
            error: $error,
            raw: $data,
        );
    }
}
