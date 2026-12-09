<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class BackupDto
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $name,
        public string $description,
        public ?string $boxName,
        public ?int $sizeMb,
        public ?string $createdAt,
        public ?string $state,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: DtoCast::str($data['name'] ?? $data['backup_name'] ?? null),
            description: DtoCast::str($data['description'] ?? $data['backup_desc'] ?? null),
            boxName: isset($data['box_name']) && is_string($data['box_name']) ? $data['box_name'] : null,
            sizeMb: isset($data['size']) && is_numeric($data['size']) ? (int) $data['size'] : null,
            createdAt: isset($data['created_at']) && is_string($data['created_at'])
                ? $data['created_at']
                : (isset($data['date']) && is_string($data['date']) ? $data['date'] : null),
            state: isset($data['state']) && is_string($data['state']) ? $data['state'] : null,
            raw: $data,
        );
    }
}
