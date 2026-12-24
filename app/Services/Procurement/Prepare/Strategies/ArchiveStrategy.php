<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Strategies;

use App\Actions\Procurement\Document\ExpandArchiveEntryAction;
use App\Actions\Procurement\Document\MarkDocumentUnprocessableAction;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\PreparationResult;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\Storage\ArchiveEntryRepository;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Archive\ArchiveDepthExceededException;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Tools\PreparedRepresentationHelper;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Storage\FileLocationResolver;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Files\PipelineTemporaryFile;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Validates and extracts archives strictly entry-by-entry into a single temp file
 * with immediate unlink(), sequential $childOrdinal, and junk filtering before extraction.
 */
final readonly class ArchiveStrategy implements PreparationStrategy
{
    private const array DEFAULT_SKIP_EXTENSIONS = ['sig', 'p7s', 'dwg', 'dxf', 'exe', 'dll', 'lnk'];

    private const array DEFAULT_SKIP_PATTERNS = ['desktop.ini', 'Thumbs.db', '.DS_Store', '__MACOSX/*'];

    public function __construct(
        private ExpandArchiveEntryAction $expandArchiveEntry,
        private MarkDocumentUnprocessableAction $markUnprocessable,
        private ArchiveExtractor $extractor,
        private ArchiveEntryValidator $entryValidator,
        private FileLocationResolver $locationResolver,
        private ?ProcessTransaction $transactions = null,
    ) {}

    public function process(Document $document, DocumentVersion $version, ?float $deadlineAt = null): PreparationResult
    {
        $settings = $this->settings();
        $budget = $this->effectiveBudget($document, $version, $settings);
        if ($budget === null) {
            PreparedRepresentationHelper::markUnprocessable(
                $this->markUnprocessable,
                $document,
                UnprocessableReason::ArchiveDepthExceeded,
                'превышена допустимая глубина вложенности архивов',
            );

            return PreparationResult::Unprocessable;
        }

        $location = $this->locationResolver->forDocumentVersion($version);
        $workspaceDirectory = PipelineTemporaryFile::createDirectory(prefix: 'archive_ws_');
        $extension = preg_replace('/[^a-z0-9]+/i', '', (string) $version->extension) ?: 'bin';
        $localArchive = $workspaceDirectory.'/source.'.$extension;
        $extractPath = $workspaceDirectory.'/extract';
        if (! mkdir($extractPath, 0700, true) && ! is_dir($extractPath)) {
            PipelineTemporaryFile::deleteDirectory($workspaceDirectory);

            throw new \RuntimeException("не удалось создать временную директорию: {$extractPath}");
        }
        $cleanupConfirmed = true;

        try {
            try {
                ArchiveWorkspaceHelper::copyToLocal(Storage::disk($location->disk), $location->path, $localArchive, $budget, $deadlineAt);
                $expanded = $this->expandLocalArchive(
                    document: $document,
                    version: $version,
                    localArchive: $localArchive,
                    archiveFormat: $version->extension,
                    extractDirectory: $extractPath,
                    deadlineAt: $deadlineAt,
                    workspaceDirectory: $workspaceDirectory,
                );
                // The legacy interface cannot represent a partial inventory.
                if (array_any($expanded['exclusions'], static fn (array $entry): bool => isset($entry['reason']))) {
                    throw new ArchiveValidationException('crc_mismatch', ArchiveViolation::CorruptMetadata);
                }
            } catch (ToolCleanupUnconfirmed $exception) {
                $cleanupConfirmed = false;

                throw $exception;
            } catch (ArchiveDepthExceededException $exception) {
                PreparedRepresentationHelper::markUnprocessable($this->markUnprocessable, $document, UnprocessableReason::ArchiveDepthExceeded, $exception->getMessage());

                return PreparationResult::Unprocessable;
            } catch (ArchivePasswordProtectedException $exception) {
                PreparedRepresentationHelper::markUnprocessable($this->markUnprocessable, $document, UnprocessableReason::PasswordProtected, $exception->getMessage());

                return PreparationResult::Unprocessable;
            } catch (ArchiveUnsupportedException $exception) {
                PreparedRepresentationHelper::markUnprocessable($this->markUnprocessable, $document, UnprocessableReason::ArchiveUnsupported, $exception->getMessage());

                return PreparationResult::Unprocessable;
            } catch (ArchiveValidationException $exception) {
                PreparedRepresentationHelper::markUnprocessable($this->markUnprocessable, $document, $exception->violation->unprocessableReason(), $exception->getMessage());

                return PreparationResult::Unprocessable;
            }
        } finally {
            if ($cleanupConfirmed && ! PrepareWorkspace::directoryHasActiveTools($workspaceDirectory)) {
                PipelineTemporaryFile::deleteDirectory($workspaceDirectory);
            }
        }

        $this->expandArchiveEntry->markParentExpanded($document);

        return PreparationResult::ExpandedContainer;
    }

    /**
     * Entry-by-entry archive expansion inside a caller-owned workspace directory (e.g. PrepareWorkspace under flock()).
     *
     * @param  (Closure(int, ContentHash): void)|null  $onEntryCompleted
     * @return array{childDocumentIds: list<int>, skippedEntries: int, exclusions: list<array{path_sha256:string, bytes:int,reason?:string}>, expectedFiles:int, entries:list<ArchiveEntry>}
     */
    public function expandLocalArchive(
        Document $document,
        DocumentVersion $version,
        string $localArchive,
        string $archiveFormat,
        string $extractDirectory,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
        ?string $workspaceDirectory = null,
        int $startOrdinal = 0,
        ?Closure $onEntryCompleted = null,
        ?ContentHash $expectedRulesHash = null,
    ): array {
        if ($startOrdinal < 0) {
            throw new \InvalidArgumentException('Archive start ordinal must be non-negative.');
        }
        $settings = $this->settings();
        $rootBudget = ArchiveBudget::resolve($settings);
        $budget = $this->effectiveBudget($document, $version, $settings);
        if ($budget === null) {
            throw new ArchiveDepthExceededException('превышена допустимая глубина вложенности архивов');
        }
        $rootVersionId = ArchiveWorkspaceHelper::rootVersionId($version);

        $validated = $this->validatedEntries($localArchive, $archiveFormat, $budget, $deadlineAt, $workspaceDirectory, $execution);

        [$skipExtensions, $skipPatterns] = $this->skipRules($settings);
        $rulesHash = $this->effectiveSkipRulesHash($skipExtensions, $skipPatterns);
        $extractable = [];
        $nonExtractableReservations = [];
        $skippedEntries = 0;
        $exclusions = [];

        foreach ($validated as $entry) {
            if ($entry->isDirectory) {
                $nonExtractableReservations[] = [
                    'isDirectory' => true,
                    'memberKey' => $entry->path,
                    'reservedBytes' => 0,
                ];

                continue;
            }
            if ($this->shouldSkipEntry($entry->path, $skipExtensions, $skipPatterns)) {
                $skippedEntries++;
                $exclusions[] = ['path_sha256' => hash('sha256', $entry->path), 'bytes' => $entry->declaredSize];
                $nonExtractableReservations[] = [
                    'isDirectory' => false,
                    'memberKey' => $entry->path,
                    'reservedBytes' => 0,
                ];

                continue;
            }
            $extractable[] = $entry;
        }

        if ($nonExtractableReservations !== []) {
            $this->reserveRootMembers($version->id, $rootVersionId, $rootBudget, $nonExtractableReservations);
        }

        if ($skippedEntries > 0) {
            LogChannel::Process->info('archive_entries_skipped', [
                'document_id' => $document->id,
                'document_version_id' => $version->id,
                'skipped_entries' => $skippedEntries,
            ]);
        }

        if (! is_dir($extractDirectory) && ! mkdir($extractDirectory, 0700, true) && ! is_dir($extractDirectory)) {
            throw new \RuntimeException("не удалось создать временную директорию: {$extractDirectory}");
        }

        $committedRows = ArchiveEntryRepository::orderedChildren($version->id);

        $committedByPath = [];
        $maxCommittedOrdinal = -1;
        $committedTotalBytes = 0;
        /** @var list<int> $childDocumentIds */
        $childDocumentIds = [];
        foreach ($committedRows as $committedRow) {
            $docId = $committedRow->int('document_id');
            $childDocumentIds[] = $docId;
            $ordinal = $committedRow->int('child_ordinal');
            if ($ordinal > $maxCommittedOrdinal) {
                $maxCommittedOrdinal = $ordinal;
            }
            $committedTotalBytes += $committedRow->int('size_bytes');
            $normPath = $committedRow->string('normalized_entry_path');
            $committedByPath[$normPath] = $ordinal;
        }

        $prefixMatches = $startOrdinal > 0
            && ($expectedRulesHash === null || $expectedRulesHash == $rulesHash)
            && count($extractable) >= $startOrdinal;
        if ($prefixMatches) {
            for ($i = 0; $i < $startOrdinal; $i++) {
                $prefixEntry = $extractable[$i] ?? throw new \LogicException("Missing extractable entry at prefix index {$i}.");
                $prefixPath = $prefixEntry->path;
                if (($committedByPath[$prefixPath] ?? null) !== $i) {
                    $prefixMatches = false;

                    break;
                }
            }
        }

        if ($prefixMatches) {
            $totalBytes = 0;
            foreach (array_slice($extractable, 0, $startOrdinal) as $priorEntry) {
                $totalBytes += $priorEntry->declaredSize;
            }
            $childOrdinal = $startOrdinal;
            $remainingEntries = array_slice($extractable, $startOrdinal);
        } elseif ($committedRows === [] && $startOrdinal === 0) {
            $totalBytes = 0;
            $childOrdinal = 0;
            $remainingEntries = $extractable;
        } else {
            // Skip-rules changed mid-retry or checkpoint prefix mismatched: resume by stable member identity
            // so no unprocessed member is ever silently skipped.
            $totalBytes = $committedTotalBytes;
            $childOrdinal = $maxCommittedOrdinal + 1;
            $remainingEntries = array_values(array_filter(
                $extractable,
                static fn (ArchiveEntry $entry): bool => ! isset($committedByPath[$entry->path]),
            ));
        }

        $errors = [];
        $targetPath = rtrim($extractDirectory, '/').'/entry.bin';

        $this->extractor->extractEntries(
            archivePath: $localArchive,
            format: $archiveFormat,
            entries: $remainingEntries,
            onEntry: function (ArchiveEntry $entry, Closure $extractTo) use (
                $document,
                $version,
                $rootVersionId,
                $targetPath,
                $execution,
                $rootBudget,
                $rulesHash,
                $onEntryCompleted,
                &$errors,
                &$childOrdinal,
                &$childDocumentIds,
            ): void {
                $execution?->tick();
                $this->reserveRootMembers(
                    parentVersionId: $version->id,
                    rootVersionId: $rootVersionId,
                    rootBudget: $rootBudget,
                    members: [[
                        'isDirectory' => false,
                        'memberKey' => $entry->path,
                        'reservedBytes' => $entry->declaredSize,
                    ]],
                );
                if (is_file($targetPath)) {
                    @unlink($targetPath);
                }

                try {
                    try {
                        $extractTo($targetPath);
                    } catch (ArchiveValidationException $error) {
                        if ($error->violation !== ArchiveViolation::CorruptMetadata || $error->getMessage() !== 'crc_mismatch') {
                            throw $error;
                        }
                        // Do not publish a bad member. Keep the parent and continue
                        // checking independent, already validated entries.
                        $errors[] = ['path_sha256' => hash('sha256', $entry->path),
                            'bytes' => $entry->declaredSize, 'reason' => 'crc_mismatch'];

                        return;
                    }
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
                    if ($onEntryCompleted !== null) {
                        $onEntryCompleted($childOrdinal, $rulesHash);
                    }
                } finally {
                    if (is_file($targetPath)) {
                        @unlink($targetPath);
                    }
                }
            },
            budget: $budget,
            totalBytes: $totalBytes,
            deadlineAt: $deadlineAt,
            workspaceDirectory: $workspaceDirectory,
            execution: $execution,
        );

        return [
            'childDocumentIds' => array_values(array_unique($childDocumentIds)),
            'skippedEntries' => $skippedEntries + count($errors),
            'exclusions' => [...$exclusions, ...$errors],
            'entries' => $validated,
            'expectedFiles' => count($extractable) - count($errors),
        ];
    }

    public function currentSkipRulesHash(): ContentHash
    {
        [$skipExtensions, $skipPatterns] = $this->skipRules($this->settings());

        return $this->effectiveSkipRulesHash($skipExtensions, $skipPatterns);
    }

    /**
     * @param  list<string>  $skipExtensions
     * @param  list<string>  $skipPatterns
     */
    private function effectiveSkipRulesHash(array $skipExtensions, array $skipPatterns): ContentHash
    {
        $exts = $skipExtensions;
        $patterns = $skipPatterns;
        sort($exts, SORT_STRING);
        sort($patterns, SORT_STRING);

        return ContentHash::of(json_encode([$exts, $patterns], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<array{isDirectory: bool, memberKey: string, reservedBytes: int}>  $members
     */
    private function reserveRootMembers(int $parentVersionId, int $rootVersionId, ArchiveBudget $rootBudget, array $members): void
    {
        $transactions = $this->transactions ?? app(ProcessTransaction::class);
        $transactions->run(static function () use ($rootVersionId, $parentVersionId, $rootBudget, $members): void {
            ArchiveWorkspaceHelper::reserveRootMembersLocked($rootVersionId, $parentVersionId, $rootBudget, $members);
        });
    }

    /** @return list<ArchiveEntry> */
    private function validatedEntries(string $localArchive, string $archiveFormat, ArchiveBudget $budget, ?float $deadlineAt,
        ?string $workspaceDirectory, ?ExecutionContext $execution): array
    {
        $archiveSize = @filesize($localArchive);
        $listed = $this->extractor->listEntries(
            archivePath: $localArchive,
            format: $archiveFormat,
            deadlineAt: $deadlineAt,
            workspaceDirectory: $workspaceDirectory,
            maxEntries: $budget->maxEntries,
            execution: $execution,
        );

        return $this->entryValidator->validate(
            entries: $listed,
            budget: $budget,
            archiveSizeBytes: $archiveSize === false ? null : $archiveSize,
        );
    }

    /** Restore an existing member without allocating new entries or reactivating removed siblings. */
    public function extractExistingMember(DocumentVersion $version, string $path, string $format, string $workspace,
        string $member, int $size, float $deadline, ?ExecutionContext $execution, ?DocumentAcquisitionSettings $retentionSettings = null): string
    {
        $parent = $version->document ?? throw new ArchiveValidationException('Archive restore parent unavailable.', ArchiveViolation::CorruptMetadata);
        $settings = $retentionSettings ?? $this->settings();
        $budget = $this->effectiveBudget($parent, $version, $settings);
        if ($budget === null) {
            throw new ArchiveValidationException('Archive restore depth is unsupported.', ArchiveViolation::NestingTooDeep);
        }
        if (! in_array($format, ['zip', '7z', 'rar'], true)) {
            throw new ArchiveValidationException('Archive restore format is unsupported.', ArchiveViolation::CorruptMetadata);
        }
        if ($retentionSettings !== null) {
            // Validate current policy without reserving or publishing entries. A previously
            // expanded tree can exceed the current budget after a settings change.
            [$extensions, $patterns] = $this->skipRules($settings);
            [$count, $bytes] = ArchiveWorkspaceHelper::treeUsage(ArchiveWorkspaceHelper::rootVersionId($version));
            if ($count > $budget->maxEntries || $bytes > $budget->maxTotalBytes
                || $version->size_bytes > $budget->maxTotalBytes) {
                throw new ArchiveValidationException('Archive member exceeds current preparation budget.', ArchiveViolation::ResourceLimit);
            }
            if ($this->shouldSkipEntry($member, $extensions, $patterns)) {
                throw new ArchiveValidationException('Archive member is outside current preparation policy.', ArchiveViolation::UnsafePath);
            }
        }
        $entries = $this->validatedEntries($path, $format, $budget, $deadline, $workspace, $execution);
        $matches = array_values(array_filter($entries, static fn (ArchiveEntry $entry): bool => ! $entry->isDirectory && $entry->path === $member));
        if (count($matches) !== 1 || $matches[0]->declaredSize !== $size) {
            throw new ArchiveValidationException('Original archive member was not found.', ArchiveViolation::CorruptMetadata);
        }
        $total = 0;
        $output = $workspace.'/entry.bin';
        $this->extractor->extractEntry($path, $format, $matches[0], $output, $budget, $total, $deadline, $workspace, $execution);

        return $output;
    }

    private function effectiveBudget(Document $document, DocumentVersion $version, ?DocumentAcquisitionSettings $settings): ?ArchiveBudget
    {
        $budget = ArchiveBudget::resolve($settings);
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

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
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
