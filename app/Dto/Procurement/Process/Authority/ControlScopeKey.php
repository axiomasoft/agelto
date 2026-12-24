<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Authority;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ScopeKind;

/** Built-in control keys. The materialized catalog still decides which actions are allowed. */
final readonly class ControlScopeKey
{
    public const string MONITORING = 'monitoring';

    private function __construct(public ScopeKind $kind, public string $value, public ?string $parent) {}

    public static function root(ScopeKind $root): self
    {
        return match ($root) {
            ScopeKind::System => new self($root, $root->value, null),
            ScopeKind::Acquisition, ScopeKind::Documents => new self($root, $root->value, ScopeKind::System->value),
            default => throw new \InvalidArgumentException('Invalid control root.'),
        };
    }

    public static function monitoring(): self
    {
        return new self(ScopeKind::Stage, self::MONITORING, ScopeKind::System->value);
    }

    public static function purpose(StageCode $stage): ScopeKind
    {
        return match ($stage) {
            StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh => ScopeKind::Acquisition,
            StageCode::Download, StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication => ScopeKind::Documents,
        };
    }

    public static function stage(StageCode $stage): self
    {
        $root = self::purpose($stage)->value;

        return new self(ScopeKind::Stage, $root.':stage:'.$stage->value, $root);
    }

    public static function platform(ScopeKind $purpose, string|int $platform): self
    {
        if ($purpose !== ScopeKind::Acquisition && $purpose !== ScopeKind::Documents) {
            throw new \InvalidArgumentException('Invalid platform control root.');
        }

        return new self(ScopeKind::Platform, $purpose->value.':platform:'.$platform, $purpose->value);
    }

    public static function cohort(StageCode $stage, string $cohort): self
    {
        $purpose = self::purpose($stage);
        $platform = CohortKey::platformCode($cohort);

        return $platform === null
            ? new self(ScopeKind::Cohort, $purpose->value.':cohort:'.CohortKey::MANUAL, $purpose->value)
            : self::platform($purpose, $platform);
    }

    public static function provider(string $key): self
    {
        return new self(ScopeKind::Provider, 'provider:'.$key, ScopeKind::System->value);
    }

    public static function cohortFrom(string $key): ?string
    {
        if (preg_match('/^(acquisition|documents):cohort:manual$/', $key) === 1) {
            return CohortKey::MANUAL;
        }

        return preg_match('/^(acquisition|documents):platform:(.+)$/', $key, $matches) === 1
            ? CohortKey::platform($matches[2]) : null;
    }

    public function definition(): ScopeDefinition
    {
        return new ScopeDefinition($this->kind, $this->value, $this->parent);
    }
}
