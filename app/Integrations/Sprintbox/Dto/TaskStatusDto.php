<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

use App\Integrations\Sprintbox\Enums\SprintboxErrorReason;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;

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
        $id = trim(DtoCast::str($data['id'] ?? null));
        $status = trim(DtoCast::str($data['status'] ?? null));
        if ($id === '' || $status === '') {
            throw new SprintboxException(
                'Sprintbox task status response is missing id or status.',
                reason: SprintboxErrorReason::InvalidResponse,
            );
        }

        return new self(
            id: $id,
            status: $status,
            error: $error,
            raw: $data,
        );
    }
}
