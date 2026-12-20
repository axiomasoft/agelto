<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Support\Json\StringKeyMap;

/**
 * Тонкий read-only адаптер над существующими методами `AnalysisInputRepository`.
 *
 * Не изменяет 36-caller `AnalysisInputRepository` и не содержит прямого SQL.
 */
final readonly class AnalysisInputFragmentMetadataReader implements FragmentMetadataReader
{
    public function __construct(
        private AnalysisInputRepository $repository = new AnalysisInputRepository,
    ) {}

    public function read(int $documentVersionId, int $representationId): ?FragmentRepresentationMetadata
    {
        $prepared = AnalysisInputRepository::preparedReference($documentVersionId, $representationId);
        if ($prepared === null) {
            return null;
        }

        $textSource = $this->repository->textSource($representationId);
        if ($textSource === null) {
            return null;
        }

        $kindRow = $this->repository->kind($representationId);
        $coverageRow = $this->repository->textCoverage($representationId);
        $metricsRow = $this->repository->screeningMetrics($representationId);

        $kind = $kindRow?->nullableString('kind')
            ?? $prepared->nullableString('kind')
            ?? $metricsRow?->nullableString('kind')
            ?? 'text';

        $coverageJson = $coverageRow?->nullableString('coverage')
            ?? $metricsRow?->nullableString('coverage_manifest');

        $coverageVersion = $coverageRow?->nullableInt('version')
            ?? $metricsRow?->nullableInt('coverage_manifest_schema_version');

        return new FragmentRepresentationMetadata(
            documentVersionId: $documentVersionId,
            representationId: $representationId,
            kind: $kind,
            contentHash: strtolower($textSource->string('hash')),
            disk: $textSource->nullableString('disk') ?? $prepared->nullableString('disk'),
            storagePath: $textSource->nullableString('storage_path') ?? $prepared->nullableString('storage_path'),
            sizeBytes: $textSource->nullableInt('size_bytes') ?? $prepared->nullableInt('size_bytes'),
            pageCount: $metricsRow?->nullableInt('page_count'),
            coverageSchemaVersion: $coverageVersion,
            coverageManifestJson: $coverageJson,
            meta: StringKeyMap::decodeOrEmpty($metricsRow?->nullableString('meta')),
        );
    }
}
