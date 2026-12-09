<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class ServiceDto
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $name,
        public string $description,
        public float $fee,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: DtoCast::str($data['name'] ?? null),
            description: DtoCast::str($data['description'] ?? null),
            fee: DtoCast::float($data['fee'] ?? null),
            raw: $data,
        );
    }
}
