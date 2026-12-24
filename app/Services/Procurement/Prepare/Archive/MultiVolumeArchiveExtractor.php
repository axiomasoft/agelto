<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Actions\Procurement\Document\ExpandArchiveEntryAction;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\Storage\ArchiveEntryRepository;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Config\TypedConfig;
use App\Support\Time\Monotonic;
use Closure;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Extracts multi-volume archives (`*.partN.rar`, `*.rar`+`*.r00`, `*.zip`+`*.z01`) via `7z`
 * inside BoundedToolProcess (Landlock + Seccomp). All volumes are staged inside the tool
 * workspace (`real_cwd`) preserving their sanitized original filenames so 7z locates every
 * volume without exposing host staging directories.
 */
final readonly class MultiVolumeArchiveExtractor
{
    private const array DEFAULT_SKIP_EXTENSIONS = ['sig', 'p7s', 'dwg', 'dxf', 'exe', 'dll', 'lnk'];

    private const array DEFAULT_SKIP_PATTERNS = ['desktop.ini', 'Thumbs.db', '.DS_Store', '__MACOSX/*'];

    public function __construct(
        private BoundedToolProcess $tools,
        private ArchiveEntryValidator $entryValidator,
        private ExpandArchiveEntryAction $expandArchiveEntry,
        private ?ProcessTransaction $transactions = null,
    ) {}

    /**
     * @param  array<string, string>  $volumePaths  map of sanitized original filename => staged local file path
     * @return list<ArchiveEntry>
     */
    public function listEntries(
        array $volumePaths,
        string $primaryFilename,
        int $totalVolumeBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?int $maxEntries = null,
        ?ExecutionContext $execution = null,
    ): array {
        $entries = [];
        $this->runWithStagedVolumes(
            volumePaths: $volumePaths,
            primaryFilename: $primaryFilename,
            totalVolumeBytes: $totalVolumeBytes,
            commandBuilder: static fn (string $stagedPrimary): array => [
                TypedConfig::nonEmptyString('ai.tools.sevenzip_bin', '7z'),
                'l',
                '-slt',
                '-y',
                '-p',
                '--',
                $stagedPrimary,
            ],
            deadlineAt: $deadlineAt,
            consumeOutput: function ($input) use ($deadlineAt, $maxEntries, &$entries): void {
                $entries = $this->readSevenZipListing($input, $deadlineAt, $maxEntries);
            },
            maxOutputBytes: 8_388_608,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );

        return $entries;
    }

    /**
     * @param  array<string, string>  $volumePaths
     */
    public function extractEntry(
        array $volumePaths,
        string $primaryFilename,
        ArchiveEntry $entry,
        string $targetPath,
        ArchiveBudget $budget,
        int &$totalBytes,
        int $totalVolumeBytes,
        ?float $deadlineAt = null,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
    ): void {
        $limit = min($entry->declaredSize, $budget->maxEntryBytes, $budget->maxTotalBytes - $totalBytes);
        if ($limit < 0) {
            throw new ArchiveValidationException('фактические байты записи архива превысили бюджет', ArchiveViolation::ResourceLimit);
        }

        $member = $entry->rawPath ?? $entry->path;
        $this->runWithStagedVolumes(
            volumePaths: $volumePaths,
            primaryFilename: $primaryFilename,
            totalVolumeBytes: $totalVolumeBytes,
            commandBuilder: static fn (string $stagedPrimary): array => [
                TypedConfig::nonEmptyString('ai.tools.sevenzip_bin', '7z'),
                'x',
                '-so',
                '-y',
                '-p',
                '-spd',
                '--',
                $stagedPrimary,
                $member,
            ],
            deadlineAt: $deadlineAt,
            consumeOutput: static function ($input) use ($targetPath, $entry, $budget, &$totalBytes, $deadlineAt): void {
                ArchiveAdapterSupport::copyBounded($input, $targetPath, $entry, $budget, $totalBytes, $deadlineAt);
            },
            maxOutputBytes: $limit,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );
    }

    /**
     * Entry-by-entry extraction of a complete multi-volume archive group.
     *
     * @param  array<string, string>  $volumePaths  sanitized filename => local staged path
     * @return array{childDocumentIds: list<int>, skippedEntries: int, exclusions: list<array{path_sha256:string, bytes:int}>, expectedFiles:int, entries:list<ArchiveEntry>}
     */
    public function expandGroup(
        Document $document,
        DocumentVersion $version,
        array $volumePaths,
        string $primaryFilename,
        int $totalVolumeBytes,
        string $extractDirectory,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
        ?string $workspaceDirectory = null,
    ): array {
        $settings = $this->settings();
        $rootBudget = ArchiveBudget::resolve($settings);
        $budget = $this->effectiveBudget($document, $version, $rootBudget);
        if ($budget === null) {
            throw new ArchiveDepthExceededException('превышена допустимая глубина вложенности архивов');
        }
        $rootVersionId = ArchiveWorkspaceHelper::rootVersionId($version);

        $listed = $this->listEntries(
            volumePaths: $volumePaths,
            primaryFilename: $primaryFilename,
            totalVolumeBytes: $totalVolumeBytes,
            deadlineAt: $deadlineAt,
            workspaceDirectory: $workspaceDirectory,
            maxEntries: $budget->maxEntries,
            execution: $execution,
        );
        $validated = $this->entryValidator->validate(
            entries: $listed,
            budget: $budget,
            archiveSizeBytes: $totalVolumeBytes,
        );

        [$skipExtensions, $skipPatterns] = $this->skipRules($settings);
        $extractable = [];
        $nonExtractableReservations = [];
        $skippedEntries = 0;
        $exclusions = [];

        foreach ($validated as $entry) {
            if ($entry->isDirectory) {
                $nonExtractableReservations[] = ['isDirectory' => true, 'memberKey' => $entry->path, 'reservedBytes' => 0];

                continue;
            }
            if ($this->shouldSkipEntry($entry->path, $skipExtensions, $skipPatterns)) {
                $skippedEntries++;
                $exclusions[] = ['path_sha256' => hash('sha256', $entry->path), 'bytes' => $entry->declaredSize];
                $nonExtractableReservations[] = ['isDirectory' => false, 'memberKey' => $entry->path, 'reservedBytes' => 0];

                continue;
            }
            $extractable[] = $entry;
        }

        if ($nonExtractableReservations !== []) {
            $this->reserveRootMembers($version->id, $rootVersionId, $rootBudget, $nonExtractableReservations);
        }

        if (! is_dir($extractDirectory) && ! mkdir($extractDirectory, 0700, true) && ! is_dir($extractDirectory)) {
            throw new \RuntimeException("не удалось создать временную директорию: {$extractDirectory}");
        }

        $committedRows = ArchiveEntryRepository::orderedChildren($version->id);
        $committedByPath = [];
        $maxCommittedOrdinal = -1;
        $totalBytes = 0;
        /** @var list<int> $childDocumentIds */
        $childDocumentIds = [];
        foreach ($committedRows as $committedRow) {
            $childDocumentIds[] = $committedRow->int('document_id');
            $ordinal = $committedRow->int('child_ordinal');
            if ($ordinal > $maxCommittedOrdinal) {
                $maxCommittedOrdinal = $ordinal;
            }
            $totalBytes += $committedRow->int('size_bytes');
            $committedByPath[$committedRow->string('normalized_entry_path')] = $ordinal;
        }

        $childOrdinal = $maxCommittedOrdinal + 1;
        $targetPath = rtrim($extractDirectory, '/').'/entry.bin';

        foreach ($extractable as $entry) {
            if (isset($committedByPath[$entry->path])) {
                continue;
            }
            ArchiveAdapterSupport::assertWithinDeadline($deadlineAt);
            $execution?->tick();
            $this->reserveRootMembers($version->id, $rootVersionId, $rootBudget, [[
                'isDirectory' => false,
                'memberKey' => $entry->path,
                'reservedBytes' => $entry->declaredSize,
            ]]);
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }
            try {
                $this->extractEntry(
                    volumePaths: $volumePaths,
                    primaryFilename: $primaryFilename,
                    entry: $entry,
                    targetPath: $targetPath,
                    budget: $budget,
                    totalBytes: $totalBytes,
                    totalVolumeBytes: $totalVolumeBytes,
                    deadlineAt: $deadlineAt,
                    workspaceDirectory: $workspaceDirectory,
                    execution: $execution,
                );
                $execution?->tick();
                $childVersion = $this->expandArchiveEntry->execute(
                    parent: $document,
                    parentVersion: $version,
                    entryPath: $entry->path,
                    localPath: $targetPath,
                    childOrdinal: $childOrdinal,
                    rootBudget: $rootBudget,
                );
                $childDocumentIds[] = $childVersion->document_id;
                $childOrdinal++;
            } finally {
                if (is_file($targetPath)) {
                    @unlink($targetPath);
                }
            }
        }

        return [
            'childDocumentIds' => array_values(array_unique($childDocumentIds)),
            'skippedEntries' => $skippedEntries,
            'exclusions' => $exclusions,
            'entries' => $validated,
            'expectedFiles' => count($extractable),
        ];
    }

    /**
     * Extracts one existing member from a verified multi-volume group for retention recovery verification.
     *
     * @param  array<string, string>  $volumePaths
     */
    public function extractExistingMember(
        DocumentVersion $version,
        array $volumePaths,
        string $primaryFilename,
        int $totalVolumeBytes,
        string $workspace,
        string $member,
        int $size,
        float $deadline,
        ?ExecutionContext $execution = null,
        ?DocumentAcquisitionSettings $retentionSettings = null,
    ): string {
        $parent = $version->document ?? throw new ArchiveValidationException('Archive restore parent unavailable.', ArchiveViolation::CorruptMetadata);
        $settings = $retentionSettings ?? $this->settings();
        $rootBudget = ArchiveBudget::resolve($settings);
        $budget = $this->effectiveBudget($parent, $version, $rootBudget);
        if ($budget === null) {
            throw new ArchiveValidationException('Archive restore depth is unsupported.', ArchiveViolation::NestingTooDeep);
        }
        if ($retentionSettings !== null) {
            [$extensions, $patterns] = $this->skipRules($settings);
            [$count, $bytes] = ArchiveWorkspaceHelper::treeUsage(ArchiveWorkspaceHelper::rootVersionId($version));
            if ($count > $budget->maxEntries || $bytes > $budget->maxTotalBytes || $totalVolumeBytes > $budget->maxTotalBytes) {
                throw new ArchiveValidationException('Archive member exceeds current preparation budget.', ArchiveViolation::ResourceLimit);
            }
            if ($this->shouldSkipEntry($member, $extensions, $patterns)) {
                throw new ArchiveValidationException('Archive member is outside current preparation policy.', ArchiveViolation::UnsafePath);
            }
        }

        $listed = $this->listEntries(
            volumePaths: $volumePaths,
            primaryFilename: $primaryFilename,
            totalVolumeBytes: $totalVolumeBytes,
            deadlineAt: $deadline,
            workspaceDirectory: $workspace,
            maxEntries: $budget->maxEntries,
            execution: $execution,
        );
        $entries = $this->entryValidator->validate($listed, $budget, $totalVolumeBytes);
        $matches = array_values(array_filter($entries, static fn (ArchiveEntry $entry): bool => ! $entry->isDirectory && $entry->path === $member));
        if (count($matches) !== 1 || $matches[0]->declaredSize !== $size) {
            throw new ArchiveValidationException('Original archive member was not found.', ArchiveViolation::CorruptMetadata);
        }
        $total = 0;
        $output = $workspace.'/entry.bin';
        $this->extractEntry(
            volumePaths: $volumePaths,
            primaryFilename: $primaryFilename,
            entry: $matches[0],
            targetPath: $output,
            budget: $budget,
            totalBytes: $total,
            totalVolumeBytes: $totalVolumeBytes,
            deadlineAt: $deadline,
            workspaceDirectory: $workspace,
            execution: $execution,
        );

        return $output;
    }

    /**
     * @param  array<string, string>  $volumePaths
     * @param  Closure(string): non-empty-list<string>  $commandBuilder
     * @param  Closure(resource): void  $consumeOutput
     */
    private function runWithStagedVolumes(
        array $volumePaths,
        string $primaryFilename,
        int $totalVolumeBytes,
        Closure $commandBuilder,
        ?float $deadlineAt,
        Closure $consumeOutput,
        int $maxOutputBytes,
        ?string $workspaceDirectory,
        ?ExecutionContext $execution,
    ): void {
        $safePrimary = MultiVolumeArchiveGroup::sanitizeVolumeFilename($primaryFilename);
        if (! isset($volumePaths[$safePrimary])) {
            throw new ArchiveUnsupportedException('отсутствует основной том многотомного архива');
        }
        $deadline = Monotonic::seconds() + $this->timeout($deadlineAt);

        try {
            $this->tools->inWorkspace(
                prefix: 'mv_archive_tool_',
                operation: function (string $directory) use ($volumePaths, $safePrimary, $totalVolumeBytes, $commandBuilder, $deadline, $consumeOutput, $maxOutputBytes, $workspaceDirectory, $execution): void {
                    foreach ($volumePaths as $rawName => $sourcePath) {
                        $safeName = MultiVolumeArchiveGroup::sanitizeVolumeFilename($rawName);
                        $resolved = $this->tools->inputPath($sourcePath);
                        $dest = $directory.'/'.$safeName;
                        if (! @copy($resolved, $dest)) {
                            throw new ArchiveUnsupportedException("не удалось подготовить том {$safeName} в рабочей песочнице");
                        }
                    }

                    $stagedPrimary = $directory.'/'.$safePrimary;
                    $command = $commandBuilder($stagedPrimary);
                    $toolTmpBytes = $totalVolumeBytes + $maxOutputBytes + 2_097_152;

                    $this->tools->run(
                        command: $command,
                        directory: $directory,
                        execution: $execution,
                        deadline: $deadline,
                        tmpBytes: $toolTmpBytes,
                        inputPath: $stagedPrimary,
                        consumeOutput: $consumeOutput,
                        maxOutputBytes: $maxOutputBytes,
                        reportStderr: true,
                        activeDirectory: $workspaceDirectory,
                    );
                },
            );
        } catch (ToolUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $exception) {
            if ($exception->reason === 'page_timeout') {
                if ($deadlineAt !== null && $deadlineAt - microtime(true) - $this->persistenceReserveSeconds() < 1) {
                    throw OperationBudgetExceeded::forOperation(operation: 'распаковка многотомного архива', availableSeconds: 0, requiredSeconds: 1);
                }

                throw new ArchiveValidationException('превышено время работы распаковщика', ArchiveViolation::ResourceLimit, previous: $exception);
            }
            if (in_array($exception->reason, ['tool_output_limit', 'tool_stderr_limit', 'tmp_limit'], true)) {
                throw new ArchiveValidationException('вывод распаковщика превысил бюджет', ArchiveViolation::ResourceLimit, previous: $exception);
            }

            ArchiveAdapterSupport::rejectByOutput($exception->getMessage());
        }
    }

    /**
     * @param  resource  $input
     * @return list<ArchiveEntry>
     */
    private function readSevenZipListing($input, ?float $deadlineAt, ?int $maxEntries): array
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
                $entry = $this->parseSevenZipEntry($fields);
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
                    throw new ArchiveUnsupportedException('повторяющееся поле записи многотомного архива');
                }
                $fields[$parts[0]] = $parts[1];
            }
        }

        if (! feof($input)) {
            throw new ArchiveUnsupportedException('ошибка чтения списка записей многотомного архива');
        }
        $entry = $this->parseSevenZipEntry($fields);
        if ($entry !== null) {
            if ($maxEntries !== null && count($entries) >= $maxEntries) {
                throw new ArchiveValidationException('превышен лимит числа записей архива', ArchiveViolation::ResourceLimit);
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /** @param array<string, string> $values */
    private function parseSevenZipEntry(array $values): ?ArchiveEntry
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
        $isHardLink = ($values['Hard Link'] ?? '') !== '';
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
            throw new ArchiveValidationException("невалидный размер или номер блока ({$field})", ArchiveViolation::CorruptMetadata);
        }

        return $number;
    }

    /** @param list<array{isDirectory: bool, memberKey: string, reservedBytes: int}> $members */
    private function reserveRootMembers(int $parentVersionId, int $rootVersionId, ArchiveBudget $rootBudget, array $members): void
    {
        $transactions = $this->transactions ?? app(ProcessTransaction::class);
        $transactions->run(static function () use ($rootVersionId, $parentVersionId, $rootBudget, $members): void {
            ArchiveWorkspaceHelper::reserveRootMembersLocked($rootVersionId, $parentVersionId, $rootBudget, $members);
        });
    }

    private function effectiveBudget(Document $document, DocumentVersion $version, ArchiveBudget $budget): ?ArchiveBudget
    {
        [$lineageDepth, $ancestorEntries, $ancestorBytes] = ArchiveWorkspaceHelper::lineageUsage($version);
        $depth = max((int) $document->archive_depth, $lineageDepth);
        if ($depth >= $budget->maxDepth) {
            return null;
        }
        if ($depth === 0) {
            return $budget;
        }

        return new ArchiveBudget(
            maxDepth: $budget->maxDepth,
            maxEntries: max(0, $budget->maxEntries - $ancestorEntries),
            maxEntryBytes: $budget->maxEntryBytes,
            maxTotalBytes: max(0, $budget->maxTotalBytes - $ancestorBytes),
            maxCompressionRatio: $budget->maxCompressionRatio,
            maxPathLength: $budget->maxPathLength,
        );
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function skipRules(?DocumentAcquisitionSettings $settings): array
    {
        $rawExtensions = $settings !== null ? $settings->skip_extensions : self::DEFAULT_SKIP_EXTENSIONS;
        $rawPatterns = $settings !== null ? $settings->skip_filename_patterns : self::DEFAULT_SKIP_PATTERNS;

        $extensions = array_values(array_filter(array_map(
            static fn (string $ext): string => ltrim(strtolower(trim($ext)), '.'),
            $rawExtensions,
        ), static fn (string $ext): bool => $ext !== ''));

        $patterns = array_values(array_filter(array_map(
            static fn (string $pattern): string => str_replace('\\', '/', trim($pattern)),
            $rawPatterns,
        ), static fn (string $pattern): bool => $pattern !== ''));

        return [$extensions, $patterns];
    }

    /**
     * @param  list<string>  $skipExtensions
     * @param  list<string>  $skipPatterns
     */
    private function shouldSkipEntry(string $normalizedPath, array $skipExtensions, array $skipPatterns): bool
    {
        $base = basename($normalizedPath);
        $extension = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if ($extension !== '' && in_array($extension, $skipExtensions, true)) {
            return true;
        }
        $segments = explode('/', $normalizedPath);
        foreach ($skipPatterns as $pattern) {
            if (str_contains($pattern, '/')) {
                if (fnmatch($pattern, $normalizedPath, FNM_CASEFOLD | FNM_PATHNAME)
                    || fnmatch('*/'.$pattern, $normalizedPath, FNM_CASEFOLD | FNM_PATHNAME)) {
                    return true;
                }
                if (str_ends_with($pattern, '/*')) {
                    $dirPrefix = strtolower(substr($pattern, 0, -2));
                    foreach (array_slice($segments, 0, -1) as $segment) {
                        if (strtolower($segment) === $dirPrefix) {
                            return true;
                        }
                    }
                }

                continue;
            }
            if (fnmatch($pattern, $base, FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }

    private function timeout(?float $deadlineAt): int
    {
        $configured = TypedConfig::nonNegativeInt(
            'ai.prepare.archive.timeout_seconds',
            TypedConfig::nonNegativeInt('ai.tools.default_timeout_seconds', 180),
        );
        if ($deadlineAt === null) {
            return $configured;
        }
        $remaining = (int) floor($deadlineAt - microtime(true) - $this->persistenceReserveSeconds());
        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation(operation: 'распаковка многотомного архива', availableSeconds: $remaining, requiredSeconds: 1);
        }

        return min($configured, $remaining);
    }

    private function persistenceReserveSeconds(): int
    {
        return TypedConfig::nonNegativeInt('documents.format_tools.persistence_seconds', 120);
    }

    private function settings(): ?DocumentAcquisitionSettings
    {
        try {
            return app(DocumentAcquisitionSettings::class);
        } catch (MissingSettings) {
            return null;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read archive acquisition policy from database.', previous: $failure);
        }
    }
}
