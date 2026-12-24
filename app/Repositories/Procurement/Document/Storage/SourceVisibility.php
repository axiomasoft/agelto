<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;

/** Additional visibility checks after the calling reader authorizes the actor. */
final readonly class SourceVisibility
{
    public function __construct(
        private IntelTakedownRepository $takedowns,
        private DocumentIrRepository $documents,
    ) {}

    public function visible(int $version, ?int $procurementId = null, ?int $documentId = null): bool
    {
        $platform = null;
        for ($depth = 0; $depth <= 16; $depth++) {
            $head = ArchiveInventory::currentOwner($version);
            if ($head === null || ($documentId !== null && $head->int('document_id') !== $documentId)
                || ($procurementId !== null && $head->int('procurement_id') !== $procurementId)
                || ($platform !== null && $head->int('platform_id') !== $platform)) {
                return false;
            }
            $platform = $head->int('platform_id');
            $procurementId = $head->int('procurement_id');
            if ($this->takedowns->isTakedownActive($procurementId, $version)
                || ($this->documents->findMetaBySha256($head->string('sha'))['redacted'] ?? false)) {
                return false;
            }
            $documentId = $head->nullableInt('parent_document_id');
            $parentVersion = $head->nullableInt('parent_version_id');
            if ($documentId === null || $parentVersion === null) {
                return $documentId === null && $parentVersion === null;
            }
            $version = $parentVersion;
        }

        return false;
    }
}
