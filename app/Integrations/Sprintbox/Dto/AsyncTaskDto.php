<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

use App\Integrations\Sprintbox\Enums\SprintboxErrorReason;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;

readonly class AsyncTaskDto
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = trim(DtoCast::str($data['id'] ?? null));
        if ($id === '') {
            throw new SprintboxException(
                'Sprintbox response is missing task id.',
                reason: SprintboxErrorReason::InvalidResponse,
            );
        }

        return new self(
            id: $id,
            raw: $data,
        );
    }
}
