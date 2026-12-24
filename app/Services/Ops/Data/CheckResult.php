<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonSerializable;

final readonly class CheckResult implements JsonSerializable
{
    /** @param array<string, int|float|string|bool|null> $metrics */
    public function __construct(
        public string $rule,
        public string $scope,
        public CarbonImmutable $asOf,
        public Status $status,
        public ?Severity $severity = null,
        public array $metrics = [],
        public ?string $diagnostic = null,
        public ?CarbonImmutable $windowStart = null,
        public ?string $stage = null,
        public ?int $sourceAge = null,
    ) {
        if (($status === Status::Breach) !== ($severity !== null)) {
            throw new InvalidArgumentException('Severity is required only for a breach.');
        }
    }

    public function fingerprint(string $environment): string
    {
        return hash('sha256', json_encode([
            $environment, $this->rule, null, null, $this->stage, $this->scope, null,
        ], JSON_THROW_ON_ERROR));
    }

    public function confirmations(Policy $policy): int
    {
        if ($this->rule === CheckCode::T07->value || ($this->rule === CheckCode::T04->value && $this->stage !== null) || $this->rule === CheckCode::T02->value) {
            return 2;
        }

        return $this->severity === Severity::Critical ? 1 : $policy->confirm;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'check_id' => $this->rule, 'scope' => $this->scope, 'stage' => $this->stage,
            'window_start' => $this->windowStart?->toISOString(), 'as_of' => $this->asOf->toISOString(),
            'status' => $this->status->value, 'severity' => $this->severity?->value,
            'metrics' => $this->metrics, 'evidence_refs' => [], 'source_age_s' => $this->sourceAge,
            'diagnostic_code' => $this->diagnostic,
        ];
    }
}
