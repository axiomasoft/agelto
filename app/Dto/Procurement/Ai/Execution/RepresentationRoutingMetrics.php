<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Enums\Procurement\Document\RepresentationKind;

/** Representation features the screening-triage routing reads, from a stored or a local prepared text. */
final readonly class RepresentationRoutingMetrics
{
    public function __construct(
        public ?RepresentationKind $kind,
        public ?int $pageCount,
        public ?int $tokenEstimate,
        public ?int $sizeBytes,
        public ?string $coverageManifestJson,
        public ?string $metaJson,
    ) {}
}
