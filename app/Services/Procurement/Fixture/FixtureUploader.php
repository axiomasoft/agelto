<?php

declare(strict_types=1);

namespace App\Services\Procurement\Fixture;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\GoldSource;
use App\Exceptions\Procurement\Ai\FixtureAlreadyUploaded;
use App\Models\Procurement\Ai\Fixture;
use App\Repositories\Procurement\Ai\FixtureStoreRepository;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Storage\FileLocationResolver;
use App\Support\Files\MimeDetector;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

/**
 * Загрузка эталона из FixtureResource. Модель Fixture задаёт код и путь.
 * Файл сначала пишется во временный уникальный staging-ключ, затем в транзакции БД
 * сохраняется запись и выполняется публикация в финальный путь с очисткой при откате/сбое.
 */
final readonly class FixtureUploader
{
    private const int MAX_CODE_ALLOCATION_ATTEMPTS = 50;

    /** @var list<string> */
    private const array SUPPORTED_FORMATS = ['xlsx', 'xls', 'pdf', 'gsfx', 'docx', 'jpg'];

    public function __construct(
        private FixtureStoreRepository $fixtures,
        private FileLocationResolver $locationResolver,
    ) {}

    public static function validateFileSignature(string $realPath, string $sourceFormat): ?string
    {
        $format = strtolower(trim($sourceFormat));
        if (! in_array($format, self::SUPPORTED_FORMATS, true)) {
            return "Неподдерживаемый формат файла эталона: {$sourceFormat}.";
        }

        if ($realPath === '' || ! is_file($realPath)) {
            return 'Временный файл эталона недоступен для проверки.';
        }

        $handle = @fopen($realPath, 'rb');
        if (! is_resource($handle)) {
            return 'Не удалось открыть файл эталона для проверки сигнатуры.';
        }

        try {
            $head = fread($handle, 65536);
        } finally {
            fclose($handle);
        }

        if (! is_string($head) || $head === '') {
            return 'Файл эталона пуст или не содержит данных.';
        }

        $hasExpectedMagic = match ($format) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'jpg' => str_starts_with($head, "\xff\xd8\xff"),
            'xls' => str_starts_with($head, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"),
            'xlsx', 'docx', 'gsfx' => str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06"),
        };

        if (! $hasExpectedMagic) {
            return "Содержимое файла не соответствует сигнатуре формата .{$format}.";
        }

        if (in_array($format, ['xlsx', 'docx', 'gsfx'], true)) {
            if (! self::hasValidZipContainerEntries($realPath, $format)) {
                return "Содержимое файла не соответствует структуре контейнера .{$format}.";
            }

            return null;
        }

        if ($format === 'xls') {
            if (! self::hasPositiveXlsWorkbookEvidence($realPath)) {
                return 'Содержимое OLE2-файла не подтверждает книгу Excel (.xls).';
            }

            return null;
        }

        $mime = MimeDetector::of($head);
        $detected = DocumentExtensionDetector::fromContent($mime, $head, null, $realPath);

        if ($detected !== $format) {
            return "Содержимое файла не соответствует формату .{$format} (определено: ".($detected ?? 'неизвестно').').';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $typeProfile
     * @param  list<string>  $quirks
     *
     * @throws FixtureAlreadyUploaded
     */
    public function upload(
        TemporaryUploadedFile $file,
        string $title,
        AiDocumentType $documentType,
        AiDocumentType $ownerDocumentType,
        array $typeProfile,
        ?string $notes = null,
        array $quirks = [],
        ?string $generator = null,
        ?string $clusterId = null,
    ): Fixture {
        $realPath = $file->getRealPath();
        if ($realPath === '') {
            throw new UnexpectedValueException('Fixture temporary path is unavailable.');
        }

        $sourceFormat = strtolower($file->getClientOriginalExtension());
        $signatureError = self::validateFileSignature($realPath, $sourceFormat);
        if ($signatureError !== null) {
            throw new InvalidArgumentException($signatureError);
        }

        $sha256 = (string) hash_file('sha256', $realPath);
        [$class, $form] = Fixture::resolveCoordinates($documentType, $ownerDocumentType, $typeProfile);
        $storedTypeProfile = $this->normalizeStoredTypeProfile($typeProfile, $class, $form);

        return $this->fixtures->withUploadLock(function () use (
            $file,
            $title,
            $documentType,
            $ownerDocumentType,
            $storedTypeProfile,
            $notes,
            $quirks,
            $generator,
            $clusterId,
            $sha256,
            $sourceFormat,
            $class,
            $form,
        ): Fixture {
            $existing = $this->fixtures->findBySha256($sha256);

            if ($existing !== null) {
                throw new FixtureAlreadyUploaded($existing->code);
            }

            $stagingPath = sprintf('_staging/%s/source.%s', (string) Str::uuid7(), $sourceFormat);
            $disk = $this->locationResolver->currentFixturesDisk();
            $storage = Storage::disk($disk);

            $stream = $file->readStream();

            if (! is_resource($stream)) {
                throw new UnexpectedValueException('Fixture upload stream is unavailable.');
            }

            try {
                try {
                    $written = $storage->put($stagingPath, $stream);
                } finally {
                    if (gettype($stream) === 'resource') {
                        fclose($stream);
                    }
                }

                if ($written !== true) {
                    throw new RuntimeException("Failed to write fixture upload to staging key [{$stagingPath}].");
                }

                $sizeBytes = $file->getSize();
                $mime = $file->getMimeType();
                $originalFilename = $file->getClientOriginalName();

                return $this->reserveAndPromote(
                    storage: $storage,
                    stagingPath: $stagingPath,
                    class: $class,
                    sourceFormat: $sourceFormat,
                    form: $form,
                    attributes: [
                        'source_format' => $sourceFormat,
                        'disk' => $disk,
                        'sha256' => $sha256,
                        'size_bytes' => $sizeBytes,
                        'mime' => $mime !== '' ? $mime : 'application/octet-stream',
                        'original_filename' => $originalFilename !== '' ? $originalFilename : 'source.'.$sourceFormat,
                        'generator' => $generator,
                        'cluster_id' => $clusterId,
                        'document_type' => $documentType,
                        'owner_document_type' => $ownerDocumentType,
                        'title' => $title,
                        'quirks' => $quirks,
                        'type_profile' => $storedTypeProfile,
                        'notes' => $notes,
                    ],
                );
            } catch (Throwable $e) {
                $this->deleteQuietly($storage, $stagingPath);

                throw $e;
            }
        });
    }

    private static function hasValidZipContainerEntries(string $realPath, string $format): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }

        $zip = new ZipArchive;
        if ($zip->open($realPath, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            if ($zip->numFiles < 1) {
                return false;
            }

            $hasWorkbookXml = false;
            $hasWorksheetXml = false;
            $hasWorkbookBin = false;
            $hasWordDocumentXml = false;
            $hasDataXml = false;

            $limit = min($zip->numFiles, 50000);
            for ($i = 0; $i < $limit; $i++) {
                $name = $zip->getNameIndex($i);
                if (! is_string($name)) {
                    continue;
                }

                $normalized = ltrim(strtolower(str_replace('\\', '/', $name)), '/');
                if ($normalized === 'xl/workbook.xml') {
                    $hasWorkbookXml = true;
                } elseif (str_starts_with($normalized, 'xl/worksheets/')) {
                    $hasWorksheetXml = true;
                } elseif ($normalized === 'xl/workbook.bin') {
                    $hasWorkbookBin = true;
                } elseif ($normalized === 'word/document.xml') {
                    $hasWordDocumentXml = true;
                } elseif ($normalized === 'data.xml') {
                    $hasDataXml = true;
                }
            }

            return match ($format) {
                'xlsx' => ($hasWorkbookXml || $hasWorksheetXml) && ! $hasWorkbookBin,
                'docx' => $hasWordDocumentXml,
                'gsfx' => $hasDataXml && ! $hasWorkbookXml && ! $hasWordDocumentXml,
                default => false,
            };
        } finally {
            $zip->close();
        }
    }

    private static function hasPositiveXlsWorkbookEvidence(string $realPath): bool
    {
        $handle = @fopen($realPath, 'rb');
        if (! is_resource($handle)) {
            return false;
        }

        $workbookUtf16 = "W\x00o\x00r\x00k\x00b\x00o\x00o\x00k\x00";
        $bookUtf16 = "B\x00o\x00o\x00k\x00";
        $wordDocUtf16 = "W\x00o\x00r\x00d\x00D\x00o\x00c\x00u\x00m\x00e\x00n\x00t\x00";
        $pptUtf16 = "P\x00o\x00w\x00e\x00r\x00P\x00o\x00i\x00n\x00t\x00";

        $hasWorkbook = false;
        $overlap = '';
        $bytesScanned = 0;
        $maxScanBytes = 2 * 1024 * 1024;

        try {
            while (! feof($handle) && $bytesScanned < $maxScanBytes) {
                $chunk = fread($handle, 262144);
                if (! is_string($chunk) || $chunk === '') {
                    break;
                }

                $bytesScanned += strlen($chunk);
                $buffer = $overlap.$chunk;

                if (str_contains($buffer, $wordDocUtf16) || str_contains($buffer, $pptUtf16)) {
                    return false;
                }

                if (str_contains($buffer, $workbookUtf16) || str_contains($buffer, $bookUtf16)) {
                    $hasWorkbook = true;
                }

                $overlap = strlen($buffer) >= 64 ? substr($buffer, -64) : $buffer;
            }
        } finally {
            fclose($handle);
        }

        return $hasWorkbook;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reserveAndPromote(
        Filesystem $storage,
        string $stagingPath,
        FixtureClass $class,
        string $sourceFormat,
        string $form,
        array $attributes,
    ): Fixture {
        $minSequence = 1;
        $sha256 = is_string($attributes['sha256'] ?? null) ? $attributes['sha256'] : '';

        for ($attempt = 0; $attempt < self::MAX_CODE_ALLOCATION_ATTEMPTS; $attempt++) {
            $code = Fixture::nextCodeFor($class, $sourceFormat, $form, $minSequence);
            $storagePath = Fixture::storagePathFor($code, $sourceFormat);

            if ($storage->exists($storagePath)) {
                $minSequence = $this->nextSequenceAfter($code);

                continue;
            }

            try {
                return DB::transaction(function () use ($storage, $stagingPath, $storagePath, $code, $attributes): Fixture {
                    $fixture = $this->fixtures->createNew([
                        ...$attributes,
                        'code' => $code,
                        'storage_path' => $storagePath,
                        'source_path' => $storagePath,
                    ]);

                    DB::afterRollBack(function () use ($storage, $stagingPath, $storagePath): void {
                        $this->deleteQuietly($storage, $stagingPath);
                        $this->deleteQuietly($storage, $storagePath);
                    });

                    if ($storage->move($stagingPath, $storagePath) !== true) {
                        throw new RuntimeException("Failed to promote staged fixture [{$stagingPath}] to [{$storagePath}].");
                    }

                    return $fixture;
                });
            } catch (UniqueConstraintViolationException) {
                $duplicate = $this->fixtures->findBySha256($sha256);
                if ($duplicate !== null) {
                    throw new FixtureAlreadyUploaded($duplicate->code);
                }

                $minSequence = $this->nextSequenceAfter($code);
            }
        }

        throw new RuntimeException('Unable to reserve unique fixture code and storage path after '.self::MAX_CODE_ALLOCATION_ATTEMPTS.' attempts.');
    }

    private function nextSequenceAfter(string $code): int
    {
        if (preg_match('/-(\d{3})$/', $code, $matches) === 1) {
            return (int) $matches[1] + 1;
        }

        return 1;
    }

    /**
     * @param  array<string, mixed>  $typeProfile
     * @return array<string, mixed>
     */
    private function normalizeStoredTypeProfile(array $typeProfile, FixtureClass $class, string $form): array
    {
        $normalized = $typeProfile;
        $normalized['class'] = $class->value;
        $normalized['form'] = $form;

        $rawGoldSource = $normalized['gold_source'] ?? null;
        if (! is_string($rawGoldSource) || GoldSource::tryFrom($rawGoldSource) === null) {
            $normalized['gold_source'] = GoldSource::None->value;
        }

        return $normalized;
    }

    private function deleteQuietly(object $storage, string $path): void
    {
        try {
            if ($storage instanceof Filesystem && $storage->exists($path)) {
                $storage->delete($path);
            }
        } catch (Throwable) {
            // Best-effort cleanup so original exception propagates.
        }
    }
}
