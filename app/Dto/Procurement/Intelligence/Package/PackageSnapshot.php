<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

use Carbon\CarbonImmutable;

/**
 * Типизированный снимок доступного состава пакета закупки на момент наблюдения (S02, 01.1).
 */
final readonly class PackageSnapshot
{
    /**
     * @param  list<PackageDocument>  $documents
     * @param  list<PackageExclusion>  $exclusions
     */
    public function __construct(
        public string $id,
        public SubjectRef $subject,
        public ?int $procurementId,
        public ?string $revisionRef,
        public CarbonImmutable $observedAt,
        public CarbonImmutable $asOf,
        public int $generation,
        public string $rulesVersion,
        public string $compositionKey,
        public PackageCoverage $coverage,
        public PackageCounts $counts,
        public array $documents,
        public array $exclusions,
        public PackageReadCapabilities $capabilities,
        public int $readAttempts = 1,
        public ?string $staleReason = null,
    ) {}

    public function isStale(): bool
    {
        return $this->coverage === PackageCoverage::Stale;
    }

    public function documentById(int $documentId): ?PackageDocument
    {
        foreach ($this->documents as $document) {
            if ($document->documentId === $documentId) {
                return $document;
            }
        }

        return null;
    }

    /**
     * @return list<int>
     */
    public function documentIds(): array
    {
        return array_map(
            static fn (PackageDocument $document): int => $document->documentId,
            $this->documents,
        );
    }

    /**
     * @return list<int>
     */
    public function primaryEstimateIds(): array
    {
        $ids = [];

        foreach ($this->documents as $document) {
            foreach ($document->primaryEstimateIds as $estimateId) {
                $ids[] = $estimateId;
            }
        }

        sort($ids);

        return $ids;
    }
}
