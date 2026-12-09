<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class ScheduledBackupDto
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $boxName,
        public bool $enabled,
        public ?int $timeOfDayStart,
        public ?int $timeOfDayEnd,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $boxName, array $data): self
    {
        return new self(
            boxName: isset($data['box_name']) && is_string($data['box_name']) ? $data['box_name'] : $boxName,
            enabled: (bool) ($data['enabled'] ?? $data['scheduled'] ?? true),
            timeOfDayStart: isset($data['time_of_day_start']) && is_numeric($data['time_of_day_start'])
                ? (int) $data['time_of_day_start']
                : null,
            timeOfDayEnd: isset($data['time_of_day_end']) && is_numeric($data['time_of_day_end'])
                ? (int) $data['time_of_day_end']
                : null,
            raw: $data,
        );
    }
}
