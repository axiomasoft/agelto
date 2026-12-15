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

final readonly class SevenZipArchiveAdapter implements ArchiveFormatAdapter
{
    public function __construct(
        private BoundedToolProcess $tools,
    ) {}

    public function format(): string
    {
        return '7z';
    }

    /** @return list<ArchiveEntry> */
    public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
    {
        $entries = [];

        ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: [
                TypedConfig::nonEmptyString('ai.tools.sevenzip_bin'),
                'l',
                '-slt',
                '-y',
                '-p',
                '--',
            ],
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            consumeOutput: function ($input) use ($deadlineAt, $maxEntries, &$entries): void {
                $entries = $this->readListing($input, $deadlineAt, $maxEntries);
            },
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );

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

        ArchiveAdapterSupport::runTool(
            tools: $this->tools,
            command: [TypedConfig::nonEmptyString('ai.tools.sevenzip_bin'), 'x', '-so', '-y', '-p', '-spd', '--'],
            archivePath: $archivePath,
            deadlineAt: $deadlineAt,
            member: $entry->rawPath ?? $entry->path,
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

    /**
     * @param  resource  $input
     * @return list<ArchiveEntry>
     */
    private function readListing($input, ?float $deadlineAt, ?int $maxEntries = null): array
    {
        $entries = [];
        $fields = [];
        $readingEntries = false;

        while (($line = fgets($input)) !== false) {
            ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
            $line = rtrim($line, "\r\n");
            if (! $readingEntries) {
                if (preg_match('/^Encrypted\s*=\s*\+/', $line) === 1) {
                    throw new ArchivePasswordProtectedException('архив содержит зашифрованные заголовки');
                }
                $readingEntries = $line === '----------';

                continue;
            }
            if ($line === '') {
                $entry = $this->parseEntry($fields);
                if ($entry !== null) {
                    if ($maxEntries !== null && count($entries) >= $maxEntries) {
                        throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
                    }
                    $entries[] = $entry;
                }
                $fields = [];

                continue;
            }
            $parts = explode(' = ', $line, 2);
            if (isset($parts[1])) {
                if (array_key_exists($parts[0], $fields)) {
                    throw new ArchiveUnsupportedException('повторяющееся поле записи 7z');
                }
                $fields[$parts[0]] = $parts[1];
            }
        }

        if (! feof($input)) {
            throw new ArchiveUnsupportedException('ошибка чтения списка записей 7z');
        }
        $entry = $this->parseEntry($fields);
        if ($entry !== null) {
            if ($maxEntries !== null && count($entries) >= $maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /** @param array<string, string> $values */
    private function parseEntry(array $values): ?ArchiveEntry
    {
        if (! isset($values['Path'])) {
            return null;
        }

        $rawPath = $values['Path'];
        $path = ArchiveAdapterSupport::decodeEntryName($rawPath);

        $attributes = $values['Attributes'] ?? '';
        $modeSubject = trim($attributes.' '.($values['Mode'] ?? ''));
        $isDirectory = str_contains($attributes, 'D')
            || (($values['Folder'] ?? '') === '+')
            || preg_match('/(?:^|\s)d[rwxstST-]{9}(?:\s|$)/', $modeSubject) === 1
            || str_ends_with($path, '/')
            || str_ends_with($path, '\\');
        $isSymlink = str_contains($attributes, 'L')
            || (($values['Symbolic Link'] ?? '') !== '')
            || preg_match('/(?:^|\s)l[rwxstST-]{9}(?:\s|$)/', $modeSubject) === 1;
        $isSpecial = preg_match('/(?:^|\s)[pcbs][rwxstST-]{9}(?:\s|$)/', $modeSubject) === 1;
        $isHardLink = isset($values['Hard Link']);
        $type = match (true) {
            $isSymlink => 'symlink',
            $isSpecial => 'special',
            $isHardLink => 'hardlink',
            $isDirectory => 'directory',
            default => 'file',
        };

        $size = $this->parseNumber($values['Size'] ?? '', 'Size') ?? 0;
        $packedSize = $this->parseNumber($values['Packed Size'] ?? '', 'Packed Size');
        $block = $this->parseNumber($values['Block'] ?? '', 'Block');
        if ($type === 'file' && $size > 0 && $packedSize === null && $block === null) {
            throw new ArchiveValidationException('неизвестен solid-блок записи 7z без Packed Size', ArchiveViolation::CorruptMetadata);
        }

        return new ArchiveEntry(
            path: $path,
            declaredSize: $size,
            compressedSize: $packedSize,
            isDirectory: $isDirectory,
            isEncrypted: ($values['Encrypted'] ?? '') === '+',
            type: $type,
            compressionBlock: $block,
            rawPath: $rawPath,
        );
    }

    private function parseNumber(string $value, string $field): ?int
    {
        if ($value === '') {
            return null;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (! ctype_digit($value) || ! is_int($number)) {
            throw new ArchiveValidationException("невалидный размер или номер блока 7z ({$field})", ArchiveViolation::CorruptMetadata);
        }

        return $number;
    }
}
