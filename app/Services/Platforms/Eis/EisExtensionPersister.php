<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Repositories\Platforms\Eis\EisDetailStoreRepository;
use App\Services\Procurement\Platform\Contracts\ExtensionPersister;

/** @implements ExtensionPersister<EisDetailExtension> */
final readonly class EisExtensionPersister implements ExtensionPersister
{
    public function __construct(private EisDetailStoreRepository $details = new EisDetailStoreRepository) {}

    public function persist(int $procurementId, object $extension): void
    {
        $this->details->write($procurementId, $extension);
    }
}
