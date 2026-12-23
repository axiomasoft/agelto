<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Intelligence\Ir\IrReceiptRepository;
use App\Repositories\Procurement\Intelligence\Ir\WorkbookBlocks;
use App\Repositories\Procurement\Intelligence\Ir\WorkbookCursor;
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

    public function read(int $version, string $sha, bool $requireExact = false): ?DocumentIrEnvelope
    {
        try {
            return $this->visible($version) ? $this->proof->readableEnvelope($version, $sha, requireExact: $requireExact) : null;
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
            $this->checkReceipt($version, $sha, $receipt);
            $consume($number, $data);
        });
    }

    /** @return array{receipt:string,index:array{blocks:list<array{int,int,int,string}>,cells:int},strings:bool} */
    public function workbookPlan(int $version, string $sha): array
    {
        [$receipt, $storage] = $this->workbook($version, $sha);
        $directory = $storage->directory();

        return ['receipt' => hash('sha256', $receipt), 'index' => $directory['index'],
            'strings' => in_array('xl/sharedStrings.xml', array_column($directory['parts'], 'name'), true)];
    }

    /** Each block commits independently with the consumer's core writes. Returns true at EOF.
     *
     * @param  (Closure():bool)|null  $authorize
     * @param  Closure(int,string):void  $writeFacts
     */
    public function consumeWorkbook(int $version, string $sha, string $consumer, Closure $writeFacts, int $budget = 1, ?string $expectedReceipt = null, ?Closure $authorize = null): bool
    {
        [$receipt, $storage] = $this->workbook($version, $sha);
        if ($budget < 1 || $budget > 4096 || ($expectedReceipt !== null && hash('sha256', $receipt) !== $expectedReceipt)) {
            throw new RuntimeException('Invalid workbook plan.');
        }
        $blocks = $storage->directory()['index']['blocks'];
        $count = count($blocks);
        do {
            // AzGuard must evaluate the actor outside the cursor transaction.
            if ($authorize !== null && ! $authorize()) {
                throw new RuntimeException('Access revoked.');
            }
            $next = WorkbookCursor::advance($version, $receipt, $consumer, $count,
                function (int $number) use ($version, $sha, $receipt, $storage, $blocks, $writeFacts): void {
                    $bytes = $storage->cells($number, $blocks[$number]);
                    $this->checkReceipt($version, $sha, $receipt);
                    $writeFacts($number, $bytes);
                    $storage->assertActive();
                    $this->checkReceipt($version, $sha, $receipt);
                });
        } while ($next < $count && --$budget > 0);

        return $next === $count;
    }

    /** Private inert XML only. Never resolve external relationships.
     *
     * @return \Generator<int,string>
     */
    public function workbookXml(int $version, string $sha, string $name): \Generator
    {
        [$receipt, $storage] = $this->workbook($version, $sha);
        foreach ($storage->directory()['parts'] as $part) {
            if ($part['name'] === $name) {
                foreach ($storage->xml($part) as $chunk) {
                    $this->checkReceipt($version, $sha, $receipt);
                    yield $chunk;
                }

                return;
            }
        }
        throw new RuntimeException('Workbook part unavailable.');
    }

    /** @return array{string, WorkbookBlocks} */
    private function workbook(int $version, string $sha): array
    {
        if (! config()->boolean('intel.ir.enabled')) {
            throw new RuntimeException('Private workbook unavailable.');
        }
        $receipt = $this->receipts->get($version, $sha);
        if (! config()->boolean('intel.ir.private_workbooks') || $receipt === null || ! ($ir = $this->read($version, $sha))) {
            throw new RuntimeException('Private workbook unavailable.');
        }

        return [$receipt, WorkbookBlocks::forEnvelope($sha, $ir)];
    }

    private function checkReceipt(int $version, string $sha, string $receipt): void
    {
        if (! $this->visible($version) || $this->receipts->get($version, $sha) !== $receipt) {
            throw new RuntimeException('Workbook receipt revoked.');
        }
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
