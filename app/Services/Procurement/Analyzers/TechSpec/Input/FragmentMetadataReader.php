<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

/**
 * Узкая граница чтения метаданных подготовленного представления (02.1).
 *
 * Позволяет использовать синтетические тестовые реализации без БД, а в production
 * делегирует чтение в существующий `AnalysisInputRepository` без его модификации.
 */
interface FragmentMetadataReader
{
    public function read(int $documentVersionId, int $representationId): ?FragmentRepresentationMetadata;
}
