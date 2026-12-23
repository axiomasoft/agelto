<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Intelligence\Ir\IrReceiptRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use Closure;
use RuntimeException;

/** Additional visibility checks for private readers after caller authorization. */
final readonly class CurrentDocumentIr
{
    public function __construct(
        private DocumentIrProof $proof,
        private IntelTakedownRepository $takedowns,
        private IrReceiptRepository $receipts,
    ) {}

    public function read(int $version, string $sha): ?DocumentIrEnvelope
    {
        try {
            return $this->visible($version) ? $this->proof->readableEnvelope($version, $sha) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Raw values stay in the private prepare workspace. Do not expose to
     * search, provider prompts, public IR or logs. Recheck before delivery,
     * including the first block after a consumer checkpoint.
     *
     * @param  Closure(int,string):void  $consume
     */
    public function replayCells(int $version, string $sha, string $path, int $next, Closure $consume): void
    {
        $receipt = $this->receipts->get($version, $sha);
        $ir = $this->read($version, $sha);
        if ($receipt === null || $ir === null || ! isset($ir->meta['cell_index'])) {
            throw new RuntimeException('Workbook index unavailable.');
        }
        XlsxCellIndex::replay($path, $sha, $ir->meta['cell_index'], $next, function (int $number, string $data) use ($version, $sha, $receipt, $consume): void {
            if (! $this->visible($version) || $this->receipts->get($version, $sha) !== $receipt) {
                throw new RuntimeException('Workbook receipt revoked.');
            }
            $consume($number, $data);
        });
    }

    private function visible(int $version): bool
    {
        if (! config()->boolean('intel.ir.enabled')) {
            return false;
        }
        $owner = ArchiveInventory::currentOwner($version);

        return $owner !== null && ! $this->takedowns->isTakedownActive($owner->nullableInt('procurement_id'), $version);
    }
}
