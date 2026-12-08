<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use Closure;

/** Adapter metadata/byte stream only: security policy lives in ArchiveEntryValidator. */
final readonly class ArchiveExtractor
{
    /** @var array<string, ArchiveFormatAdapter> */
    private array $adapters;

    public function __construct(
        BoundedToolProcess $tools,
        ?ArchiveFormatAdapter $zip = null,
        ?ArchiveFormatAdapter $sevenZip = null,
        ?ArchiveFormatAdapter $rar = null,
    ) {
        $this->adapters = [
            'zip' => $zip ?? new ZipArchiveAdapter($tools),
            '7z' => $sevenZip ?? new SevenZipArchiveAdapter($tools),
            'rar' => $rar ?? new RarArchiveAdapter($tools),
        ];
    }

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, string $format, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
    {
        return $this->adapterFor($format)->listEntries($archivePath, $deadlineAt, $workspaceDirectory, $maxEntries, $execution);
    }

    /**
     * Writes precisely one validated entry and verifies actual bytes against metadata.
     *
     * @param  int  $totalBytes  actual aggregate, maintained by caller for one archive
     */
    public function extractEntry(
        string $archivePath,
        string $format,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void {
        $this->adapterFor($format)->extractEntry($archivePath, $entry, $targetPath, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
    }

    /**
     * Streams validated entries one by one through $onEntry using a single archive session where supported.
     *
     * @param  list<ArchiveEntry>  $entries
     * @param  Closure(ArchiveEntry, Closure(string): void): void  $onEntry
     * @param  int  $totalBytes  actual aggregate, maintained by caller for one archive
     */
    public function extractEntries(
        string $archivePath,
        string $format,
        array $entries,
        Closure $onEntry,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void {
        $this->adapterFor($format)->extractEntries($archivePath, $entries, $onEntry, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
    }

    private function adapterFor(string $format): ArchiveFormatAdapter
    {
        return $this->adapters[$format]
            ?? throw new ArchiveUnsupportedException("неизвестный формат архива: {$format}");
    }
}
