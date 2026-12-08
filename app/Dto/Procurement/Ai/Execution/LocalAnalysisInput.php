<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Enums\Procurement\Document\RepresentationKind;

/** Metrics of a prepared text that has no stored representation yet (for example a CLI dry-run). */
final readonly class LocalAnalysisInput
{
    public function __construct(
        public RepresentationKind $kind,
        public int $pageCount,
        public int $sizeBytes,
        public string $coverageManifestJson,
    ) {}
}
