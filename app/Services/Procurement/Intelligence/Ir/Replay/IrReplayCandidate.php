<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

/**
 * Кандидат replay, полученный курсором из `prc_document_versions` + `prc_documents`.
 */
final readonly class IrReplayCandidate
{
    public function __construct(
        public int $versionId,
        public int $documentId,
        public ?int $procurementId,
        public string $contentSha256,
        public ?string $extension = null,
        public ?string $filename = null,
        public ?string $mime = null,
        public ?string $documentKind = null,
    ) {}
}
