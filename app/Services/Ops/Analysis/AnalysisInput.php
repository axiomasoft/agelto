<?php

declare(strict_types=1);

namespace App\Services\Ops\Analysis;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonSerializable;

/** The internal incident key stays local. HasUuids issues UUIDv7, the wire contract requires UUIDv4. */
final readonly class AnalysisInput implements JsonSerializable
{
    public string $analysisId;

    public string $incidentId;

    public CarbonImmutable $expiresAt;

    /**
     * @param  array<string, int>  $thresholds
     * @param  list<array{ref: string, complete: bool, ...}>  $facts
     */
    public function __construct(
        public string $internalIncidentId,
        public int $version,
        public string $rule,
        public CarbonImmutable $asOf,
        public string $scope,
        public array $thresholds,
        public array $facts,
    ) {
        $this->analysisId = (string) Str::uuid();
        $this->incidentId = (string) Str::uuid();
        $this->expiresAt = $asOf->addMinutes(5);
        if ($facts === [] || strlen($this->json()) > 32768) {
            throw new InvalidArgumentException('Invalid Ops input size.');
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'schema' => 'ops.input.v1', 'analysis_id' => $this->analysisId,
            'incident_id' => $this->incidentId, 'incident_version' => $this->version,
            'role' => 'pipeline', 'rule_id' => $this->rule, 'scope' => $this->scope,
            'as_of' => $this->asOf->toISOString(), 'expires_at' => $this->expiresAt->toISOString(),
            'thresholds' => (object) $this->thresholds, 'facts' => $this->facts,
        ];
    }

    public function json(): string
    {
        return json_encode($this, JSON_THROW_ON_ERROR);
    }
}
