<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Strategies;

use App\Actions\Procurement\Document\ExpandArchiveEntryAction;
use App\Actions\Procurement\Document\MarkDocumentUnprocessableAction;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Prepare\Gsfx\GsfxChapter;
use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument as GsfxDocumentDto;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\PreparationResult;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\RepresentationStoreRepository;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;
use App\Services\Procurement\Prepare\Gsfx\GsfxUnreadableException;
use App\Services\Procurement\Prepare\RepresentationWriter;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\IsolatedPhpRunner;
use App\Services\Procurement\Prepare\Tools\PreparedRepresentationHelper;
use App\Services\Storage\FileLocationResolver;
use App\Support\Config\TypedConfig;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Numbers\DecimalNormalizer;
use App\Support\Time\Monotonic;
use BackedEnum;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * `.gsfx` — контейнер ГрандСметы: ZIP с `Properties.txt` (паспорт) + `Data.xml`
 * (позиции/ресурсы/разделы/начисления) в `windows-1251`. Производит ДВА представления —
 * `structured_xml` (вход детерминированного gold-парсера) и `text` (человекочитаемая
 * выжимка). Вложения контейнера (`Attachments/**`) используют общий bounded archive contract:
 * полный listing валидируется до фильтрации, а lineage/event/after-commit принадлежат Action.
 *
 * Битый ZIP, отсутствующий `Data.xml`, нечитаемый XML — `unprocessable(unreadable_format)`
 * (ожидаемый исход недоверенного входа, не программная ошибка). Превышение лимитов
 * `ai.prepare.archive.*` на вложениях — `unprocessable(zip_bomb)`, та же защита, что в
 * `ArchiveStrategy`.
 */
final readonly class GsfxStrategy implements PreparationStrategy
{
    public function __construct(
        private ExpandArchiveEntryAction $expandArchiveEntry,
        private RepresentationStoreRepository $representations,
        private RepresentationWriter $writer,
        private MarkDocumentUnprocessableAction $markUnprocessable,
        private ArchiveExtractor $extractor,
        private ArchiveEntryValidator $entryValidator,
        private FileLocationResolver $locationResolver,
        private ?BoundedToolProcess $tools = null,
    ) {}

    public function process(Document $document, DocumentVersion $version, ?float $deadlineAt = null): PreparationResult
    {
        if ($this->representations->find($version, RepresentationKind::StructuredXml) !== null) {
            return PreparationResult::ReadyForScreening;
        }

        $diskName = $this->locationResolver->currentDocumentsDisk();
        $disk = Storage::disk($diskName);
        $sourceDiskName = $version->disk !== '' ? $version->disk : $diskName;
        $sourceDisk = $sourceDiskName === $diskName ? $disk : Storage::disk($sourceDiskName);
        $localZip = PipelineTemporaryFile::create(prefix: 'gsfx_', extension: 'zip');
        $cleanupConfirmed = true;

        try {
            try {
                $budget = ArchiveBudget::fromConfig();
                [$depth, $ancestorEntries, $ancestorBytes] = ArchiveWorkspaceHelper::lineageUsage($version);
                if ($depth >= $budget->maxDepth) {
                    throw new ArchiveValidationException('превышена допустимая глубина вложенности архивов', ArchiveViolation::NestingTooDeep);
                }
                if ($depth > 0) {
                    $budget = new ArchiveBudget(
                        maxDepth: $budget->maxDepth,
                        maxEntries: max(0, $budget->maxEntries - $ancestorEntries),
                        maxEntryBytes: $budget->maxEntryBytes,
                        maxTotalBytes: max(0, $budget->maxTotalBytes - $ancestorBytes),
                        maxCompressionRatio: $budget->maxCompressionRatio,
                        maxPathLength: $budget->maxPathLength,
                    );
                }

                ArchiveWorkspaceHelper::copyToLocal($sourceDisk, $version->storage_path, $localZip, $budget, $deadlineAt);
                // Полный hostile listing проходит общий gate ДО чтения Data.xml/Properties.txt.
                $archiveSize = @filesize($localZip);
                $entries = $this->entryValidator->validate(
                    entries: $this->extractor->listEntries(archivePath: $localZip, format: 'zip', deadlineAt: $deadlineAt, maxEntries: $budget->maxEntries),
                    budget: $budget,
                    archiveSizeBytes: is_int($archiveSize) ? $archiveSize : null,
                );
                $gsfxDocument = $this->readCore(archivePath: $localZip, entries: $entries, budget: $budget, deadlineAt: $deadlineAt);
                $this->extractAttachments(document: $document, version: $version, localZip: $localZip, entries: $entries, budget: $budget, deadlineAt: $deadlineAt);
            } catch (ToolCleanupUnconfirmed $exception) {
                $cleanupConfirmed = false;

                throw $exception;
            } catch (GsfxUnreadableException $exception) {
                PreparedRepresentationHelper::markUnprocessable($this->markUnprocessable, $document, UnprocessableReason::UnreadableFormat, $exception->getMessage());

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

            $this->storeRepresentations($version, $gsfxDocument, $disk, $diskName);
        } finally {
            if ($cleanupConfirmed) {
                @unlink($localZip);
            }
        }

        return PreparationResult::ReadyForScreening;
    }

    /** @param list<ArchiveEntry> $entries */
    private function readCore(string $archivePath, array $entries, ArchiveBudget $budget, ?float $deadlineAt = null): GsfxDocumentDto
    {
        ArchiveWorkspaceHelper::assertWithinDeadline($deadlineAt);
        $dataEntry = $this->findArchiveEntryCaseInsensitive($entries, 'data.xml');

        if (! $dataEntry instanceof ArchiveEntry || $dataEntry->isDirectory) {
            throw new GsfxUnreadableException('в контейнере отсутствует Data.xml');
        }

        $maxCoreBytes = TypedConfig::positiveInt('ai.prepare.gsfx_max_core_xml_mb', 16) * 1024 * 1024;

        if ($dataEntry->declaredSize > $maxCoreBytes) {
            throw new ArchiveValidationException('GSFX Data.xml превышает отдельный decoded-byte лимит', ArchiveViolation::ResourceLimit);
        }

        $workspace = PipelineTemporaryFile::createDirectory(prefix: 'gsfx_core_');
        $cleanupConfirmed = true;

        try {
            $totalBytes = 0;
            $dataPath = $workspace.'/Data.xml';
            $this->extractor->extractEntry(
                archivePath: $archivePath,
                format: 'zip',
                entry: $dataEntry,
                targetPath: $dataPath,
                budget: $budget,
                totalBytes: $totalBytes,
                deadlineAt: $deadlineAt,
            );

            $propertiesPath = $workspace.'/Properties.txt';
            $propertiesEntry = $this->findArchiveEntryCaseInsensitive($entries, 'properties.txt');

            if ($propertiesEntry instanceof ArchiveEntry && ! $propertiesEntry->isDirectory) {
                $this->extractor->extractEntry(
                    archivePath: $archivePath,
                    format: 'zip',
                    entry: $propertiesEntry,
                    targetPath: $propertiesPath,
                    budget: $budget,
                    totalBytes: $totalBytes,
                    deadlineAt: $deadlineAt,
                );
            } else {
                file_put_contents($propertiesPath, '');
            }

            $outputPath = $workspace.'/parsed.json';
            $memoryLimit = config('ai.prepare.gsfx_parse_memory_limit', '256M');
            $timeout = TypedConfig::positiveInt('ai.prepare.gsfx_parse_timeout_seconds', 60);

            if (! is_string($memoryLimit) || $memoryLimit === '') {
                throw new \UnexpectedValueException('ai.prepare.gsfx_parse_memory_limit must be a non-empty string.');
            }

            $runner = new IsolatedPhpRunner($this->tools ?? new BoundedToolProcess);
            $deadline = Monotonic::seconds() + ArchiveWorkspaceHelper::boundedTimeout($timeout, $deadlineAt);
            $script = 'require $argv[1]; exit(\App\Services\Procurement\Prepare\Strategies\GsfxStrategy::runSubprocess($argv[2], $argv[3], $argv[4]));';

            try {
                $runner->run(
                    script: $script,
                    arguments: [$propertiesPath, $dataPath, $outputPath],
                    directory: $workspace,
                    deadline: $deadline,
                    memoryLimit: $memoryLimit,
                    reportStderr: true,
                );
            } catch (ToolCleanupUnconfirmed|ToolUnavailable $exception) {
                throw $exception;
            } catch (ToolFailed $exception) {
                throw new GsfxUnreadableException('изолированный GSFX parser завершился с ошибкой: '.$exception->getMessage(), previous: $exception);
            }

            if (! is_file($outputPath)) {
                throw new GsfxUnreadableException('изолированный GSFX parser не создал выходной файл.');
            }

            $payload = json_decode((string) file_get_contents($outputPath), true, flags: JSON_THROW_ON_ERROR);

            return GsfxDocumentDto::from($payload);
        } catch (ToolCleanupUnconfirmed $exception) {
            $cleanupConfirmed = false;

            throw $exception;
        } finally {
            if ($cleanupConfirmed && ! PrepareWorkspace::directoryHasActiveTools($workspace)) {
                PipelineTemporaryFile::deleteDirectory($workspace);
            }
        }
    }

    public static function runSubprocess(string $propertiesPath, string $dataPath, string $outputPath): int
    {
        $properties = @file_get_contents($propertiesPath);
        $data = @file_get_contents($dataPath);
        if (! is_string($properties) || ! is_string($data)) {
            return 1;
        }

        $dto = (new GsfxReader)->parse($properties, $data);
        $payload = json_encode(self::encodePlain($dto), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return file_put_contents($outputPath, $payload) === false ? 1 : 0;
    }

    private static function encodePlain(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if (is_object($value)) {
            $result = [];
            foreach (get_object_vars($value) as $key => $prop) {
                $result[$key] = self::encodePlain($prop);
            }

            return $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::encodePlain($item);
            }

            return $result;
        }

        return $value;
    }

    private function storeRepresentations(DocumentVersion $version, GsfxDocumentDto $gsfxDocument, Filesystem $disk, string $diskName): void
    {
        $structuredXml = json_encode($gsfxDocument, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $text = $this->renderText($gsfxDocument);

        $positionsCount = $this->countPositions($gsfxDocument->chapters);

        $meta = [
            'tool' => 'gsfx-reader',
            'program_version' => $gsfxDocument->passport->program_version,
            'positions' => $positionsCount,
            'unmapped' => $gsfxDocument->unmapped,
        ];

        $structuredXmlPath = PreparedRepresentationHelper::preparedPathForKind($version, RepresentationKind::StructuredXml);
        $this->writer->write($disk, $version, RepresentationKind::StructuredXml, $structuredXmlPath, $structuredXml, [
            'storage_path' => $structuredXmlPath,
            'disk' => $diskName,
            'size_bytes' => strlen($structuredXml),
            'mime' => 'application/json',
            'meta' => $meta,
            'generated_at' => now(),
        ]);

        $textPath = PreparedRepresentationHelper::preparedPathForKind($version, RepresentationKind::Text);
        $this->writer->write($disk, $version, RepresentationKind::Text, $textPath, $text, [
            'storage_path' => $textPath,
            'disk' => $diskName,
            'size_bytes' => strlen($text),
            'mime' => 'text/plain',
            'meta' => $meta,
            'generated_at' => now(),
        ]);
    }

    private function renderText(GsfxDocumentDto $gsfxDocument): string
    {
        $lines = [];

        $passport = $gsfxDocument->passport;
        $lines[] = trim(($passport->object_name ?? '').' ('.($passport->loc_num ?? '—').')');
        $lines[] = 'Нормативная база: '.($passport->normative_base ?? '—');
        $lines[] = 'Метод расчёта: '.($passport->calc_method ?? '—');
        $lines[] = 'Итого: '.($passport->total ?? '—');
        $lines[] = '';

        foreach ($gsfxDocument->chapters as $chapter) {
            $this->renderChapterLines($chapter, $lines, 2);
        }

        return implode("\n", $lines);
    }

    /** @param list<GsfxChapter> $chapters */
    private function countPositions(array $chapters): int
    {
        $count = 0;
        foreach ($chapters as $chapter) {
            $count += count($chapter->positions) + $this->countPositions($chapter->chapters);
        }

        return $count;
    }

    /** @param list<string> $lines */
    private function renderChapterLines(GsfxChapter $chapter, array &$lines, int $headingLevel): void
    {
        $lines[] = str_repeat('#', min(6, $headingLevel)).' '.$chapter->caption;

        foreach ($chapter->positions as $position) {
            $unitPrice = $position->price_curr ?? $position->price_base;
            $lines[] = sprintf(
                '%s. %s [%s] — %s %s x %s = %s',
                $position->number ?? '—',
                $position->name,
                $position->code ?? '—',
                $position->quantity ?? '—',
                $position->unit ?? '',
                $unitPrice ?? '—',
                $this->calculatePositionTotal($position->quantity, $unitPrice) ?? '—',
            );
        }

        foreach ($chapter->chapters as $subChapter) {
            $this->renderChapterLines($subChapter, $lines, $headingLevel + 1);
        }
    }

    private function calculatePositionTotal(?string $quantity, ?string $unitPrice): ?string
    {
        $normalizedQuantity = DecimalNormalizer::normalize($quantity);
        $normalizedUnitPrice = DecimalNormalizer::normalize($unitPrice);

        if ($normalizedQuantity === null || $normalizedUnitPrice === null) {
            return null;
        }

        return bcround(bcmul($normalizedQuantity, $normalizedUnitPrice, scale: 3), precision: 2);
    }

    /** @param list<ArchiveEntry> $entries */
    private function findArchiveEntryCaseInsensitive(array $entries, string $targetLowerName): ?ArchiveEntry
    {
        $fallback = null;
        foreach ($entries as $entry) {
            if ($entry->isDirectory) {
                continue;
            }
            $normalizedPath = strtolower(str_replace('\\', '/', ltrim($entry->path, '/')));
            if ($normalizedPath === $targetLowerName) {
                return $entry;
            }
            if ($fallback === null && strtolower(basename($normalizedPath)) === $targetLowerName) {
                $fallback = $entry;
            }
        }

        return $fallback;
    }

    /** @param list<ArchiveEntry> $entries */
    private function extractAttachments(Document $document, DocumentVersion $version, string $localZip, array $entries, ArchiveBudget $budget, ?float $deadlineAt = null): void
    {
        $attachments = array_values(array_filter(
            $entries,
            static fn (ArchiveEntry $entry): bool => ! $entry->isDirectory && str_starts_with($entry->path, 'Attachments/'),
        ));
        $extractPath = PipelineTemporaryFile::createDirectory(prefix: 'gsfx_extract_');
        $cleanupConfirmed = true;

        try {
            $totalBytes = 0;
            foreach ($attachments as $entry) {
                ArchiveWorkspaceHelper::assertWithinDeadline($deadlineAt);
                $targetPath = $extractPath.'/'.$entry->path;
                $directory = dirname($targetPath);
                if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    throw new \RuntimeException("не удалось создать временную директорию: {$directory}");
                }

                $this->extractor->extractEntry(
                    archivePath: $localZip,
                    format: 'zip',
                    entry: $entry,
                    targetPath: $targetPath,
                    budget: $budget,
                    totalBytes: $totalBytes,
                    deadlineAt: $deadlineAt,
                );
            }

            foreach ($attachments as $index => $entry) {
                ArchiveWorkspaceHelper::assertWithinDeadline($deadlineAt);
                $this->expandArchiveEntry->execute(
                    parent: $document,
                    parentVersion: $version,
                    entryPath: $entry->path,
                    localPath: $extractPath.'/'.$entry->path,
                    childOrdinal: $index + 1,
                );
            }
        } catch (ToolCleanupUnconfirmed $exception) {
            $cleanupConfirmed = false;

            throw $exception;
        } finally {
            if ($cleanupConfirmed && ! PrepareWorkspace::directoryHasActiveTools($extractPath)) {
                PipelineTemporaryFile::deleteDirectory($extractPath);
            }
        }
    }
}
