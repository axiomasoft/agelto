<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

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
        return new self(
            id: DtoCast::str($data['id'] ?? null),
            raw: $data,
        );
    }
}
