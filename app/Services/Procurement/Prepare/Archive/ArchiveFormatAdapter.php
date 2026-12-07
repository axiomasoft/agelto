<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use Closure;

interface ArchiveFormatAdapter
{
    public function format(): string;

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array;

    /**
     * Writes precisely one validated entry and verifies actual bytes against metadata.
     *
     * @param  int  $totalBytes  actual aggregate, maintained by caller for one archive
     */
    public function extractEntry(
        string $archivePath,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void;

    /**
     * Streams validated entries one by one through $onEntry, keeping archive handles open once where possible.
     *
     * @param  list<ArchiveEntry>  $entries
     * @param  Closure(ArchiveEntry, Closure(string): void): void  $onEntry
     * @param  int  $totalBytes  actual aggregate, maintained by caller for one archive
     */
    public function extractEntries(
        string $archivePath,
        array $entries,
        Closure $onEntry,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void;
}
