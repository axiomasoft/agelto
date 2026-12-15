<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Config\TypedConfig;
use Closure;

final readonly class RarArchiveAdapter implements ArchiveFormatAdapter
{
    public function __construct(
        private BoundedToolProcess $tools,
    ) {}

    public function format(): string
    {
        return 'rar';
    }

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
    {
        $output = ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: [TypedConfig::nonEmptyString('ai.tools.lsar_bin'), '-json', '--'],
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );
        $decoded = json_decode($output, true);
        if (! is_array($decoded) || ! is_array($decoded['lsarContents'] ?? null)) {
            ArchiveAdapterSupport::rejectByOutput($output);
        }

        if ($maxEntries !== null && count($decoded['lsarContents']) > $maxEntries) {
            throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
        }

        $entries = [];
        foreach ($decoded['lsarContents'] as $entry) {
            if (! is_array($entry)) {
                throw new ArchiveUnsupportedException('RAR metadata содержит не объект записи');
            }

            $rawPath = ArchiveAdapterSupport::requiredString($entry['XADFileName'] ?? null, 'RAR filename');
            $path = ArchiveAdapterSupport::decodeEntryName($rawPath);

            $isDirectory = $this->rarBool($entry['XADIsDirectory'] ?? false) || str_ends_with($path, '/') || str_ends_with($path, '\\');
            $isLink = $this->rarBool($entry['XADIsLink'] ?? false) || $this->rarBool($entry['XADIsHardLink'] ?? false);
            $isSpecial = $this->rarBool($entry['XADIsFIFO'] ?? false)
                || $this->rarBool($entry['XADIsCharacterDevice'] ?? false)
                || $this->rarBool($entry['XADIsBlockDevice'] ?? false)
                || $this->rarBool($entry['XADIsResourceFork'] ?? false);
            $isEncrypted = $this->rarBool($entry['XADIsEncrypted'] ?? false);

            // Solid RAR members may omit XADCompressedSize; validator falls back to physical archive size.
            $compressedSize = array_key_exists('XADCompressedSize', $entry) && $entry['XADCompressedSize'] !== null
                ? ArchiveAdapterSupport::nonNegativeInt($entry['XADCompressedSize'], 'RAR compressed size')
                : ($isDirectory ? 0 : null);
            $entryIndex = is_int($entry['XADIndex'] ?? null) && $entry['XADIndex'] >= 0
                ? $entry['XADIndex']
                : null;

            $entries[] = new ArchiveEntry(
                path: $path,
                declaredSize: ArchiveAdapterSupport::nonNegativeInt($entry['XADFileSize'] ?? ($isDirectory ? 0 : null), 'RAR size'),
                compressedSize: $compressedSize,
                isDirectory: $isDirectory,
                isEncrypted: $isEncrypted,
                type: $isLink ? 'symlink' : ($isSpecial ? 'special' : ($isDirectory ? 'directory' : 'file')),
                rawPath: $rawPath,
                entryIndex: $entryIndex,
            );
        }

        return $entries;
    }

    public function extractEntry(
        string $archivePath,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void {
        $limit = min($entry->declaredSize, $budget->maxEntryBytes, $budget->maxTotalBytes - $totalBytes);
        if ($limit < 0) {
            throw new ArchiveValidationException('фактические байты записи архива превысили бюджет', ArchiveViolation::ResourceLimit);
        }

        $command = [TypedConfig::nonEmptyString('ai.tools.unar_bin'), '-o', '-', '-D', '-q'];
        if ($entry->entryIndex !== null) {
            $command[] = '-i';
            $member = (string) $entry->entryIndex;
        } else {
            $member = $entry->rawPath ?? $entry->path;
        }
        $command[] = '--';

        ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: $command,
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            member: $member,
            consumeOutput: static function ($input) use ($targetPath, $entry, $budget, &$totalBytes, $deadlineAt): void {
                ArchiveAdapterSupport::copyBounded($input, $targetPath, $entry, $budget, $totalBytes, $deadlineAt);
            },
            maxOutputBytes: $limit,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );
    }

    /**
     * @param  list<ArchiveEntry>  $entries
     * @param  Closure(ArchiveEntry, Closure(string): void): void  $onEntry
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
    ): void {
        foreach ($entries as $entry) {
            if ($entry->isDirectory) {
                continue;
            }
            ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
            $onEntry($entry, function (string $targetPath) use ($archivePath, $entry, $budget, &$totalBytes, $deadlineAt, $workspaceDirectory, $execution): void {
                $this->extractEntry($archivePath, $entry, $targetPath, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
            });
        }
    }

    private function rarBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        throw new ArchiveUnsupportedException('RAR metadata содержит невалидные флаги записи');
    }
}
