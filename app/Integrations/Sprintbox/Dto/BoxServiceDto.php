<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class BoxServiceDto
{
    public function __construct(
        public string $name,
        public int $count,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: DtoCast::str($data['name'] ?? null),
            count: DtoCast::int($data['count'] ?? null),
        );
    }
}
