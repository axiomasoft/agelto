<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Enums\Cleanup\CleanupRetentionMode;
use Illuminate\Support\Facades\Validator;

final readonly class CleanupPolicy
{
    private function __construct(
        public bool $enabled,
        public string $retention_mode,
        public int $ttl_hours,
        public int $interval_minutes,
        public int $batch_limit,
    ) {}

    /** @param array<array-key, mixed> $values */
    public static function from(array $values): self
    {
        $data = Validator::make($values, [
            'enabled' => ['required', 'boolean'],
            'retention_mode' => ['required', 'string', 'in:'.implode(',', array_column(CleanupRetentionMode::cases(), 'value'))],
            'ttl_hours' => ['required', 'integer', 'between:0,876000'],
            'interval_minutes' => ['required', 'integer', 'between:1,43200'],
            'batch_limit' => ['required', 'integer', 'between:1,5000'],
        ])->validate();

        if (! is_string($data['retention_mode']) || ! is_numeric($data['ttl_hours'])
            || ! is_numeric($data['interval_minutes']) || ! is_numeric($data['batch_limit'])) {
            throw new \InvalidArgumentException('Некорректная политика очистки.');
        }

        return new self((bool) $data['enabled'], $data['retention_mode'], (int) $data['ttl_hours'], (int) $data['interval_minutes'], (int) $data['batch_limit']);
    }

    /** @return array<string,bool|int|string> */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'retention_mode' => $this->retention_mode,
            'ttl_hours' => $this->ttl_hours,
            'interval_minutes' => $this->interval_minutes,
            'batch_limit' => $this->batch_limit,
        ];
    }

    public function active(): bool
    {
        return $this->enabled && $this->retention_mode !== CleanupRetentionMode::Disabled->value;
    }

    public function hours(): int
    {
        return $this->retention_mode === CleanupRetentionMode::Immediate->value ? 0 : $this->ttl_hours;
    }
}
