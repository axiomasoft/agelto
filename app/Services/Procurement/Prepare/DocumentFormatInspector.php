<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Prepare\Strategies\PreparationStrategy;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Storage\FileLocationResolver;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Files\MimeDetector;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Magic-first format inspector: identifies documents from their actual file signature
 * and container structure instead of rejecting spoofed or missing filenames.
 */
final readonly class DocumentFormatInspector
{
    private const int DEFAULT_INSPECTION_MAX_BYTES = 268_435_456;

    private const array DEFAULT_SKIP_EXTENSIONS = ['sig', 'p7s', 'dwg', 'dxf', 'exe', 'dll', 'lnk'];

    private const array SIGNATURE_EXTENSIONS = ['sig', 'p7s'];

    public function __construct(
        private DocumentFormatRegistry $registry,
        private FileLocationResolver $locations,
    ) {}

    public function inspectMetadata(DocumentVersion $version, bool $staging = false): ?DocumentFormatEvidence
    {
        $filenameExtension = strtolower(pathinfo(basename($version->filename), PATHINFO_EXTENSION));
        $settings = $this->settings();

        $skipExtensions = array_map(
            static fn (string $ext): string => ltrim(strtolower(trim($ext)), '.'),
            $settings !== null ? $settings->skip_extensions : self::DEFAULT_SKIP_EXTENSIONS,
        );
        if (! $staging && $filenameExtension !== '' && in_array($filenameExtension, $skipExtensions, true)) {
            $reason = in_array($filenameExtension, self::SIGNATURE_EXTENSIONS, true)
                ? UnprocessableReason::SignatureFile
                : UnprocessableReason::UnsupportedFormat;

            return new DocumentFormatEvidence(null, $filenameExtension, $version->mime, null, $reason, 'расширение находится в списке пропуска');
        }

        $maxBytes = $this->maxInspectionBytes($settings);
        $filenameEntry = $filenameExtension !== '' ? $this->registry->forExtension($filenameExtension) : null;

        if ($version->size_bytes > $maxBytes) {
            return new DocumentFormatEvidence($filenameEntry['format'] ?? null, $filenameExtension, $version->mime, null, UnprocessableReason::TooLarge, "размер версии превышает {$maxBytes} байт");
        }

        return null;
    }

    public function inspect(DocumentVersion $version, ?string $localPath = null): DocumentFormatEvidence
    {
        $metadataEvidence = $this->inspectMetadata($version, $localPath !== null);
        if ($metadataEvidence !== null) {
            return $metadataEvidence;
        }

        $filenameExtension = strtolower(pathinfo(basename($version->filename), PATHINFO_EXTENSION));
        $settings = $this->settings();
        $maxBytes = $this->maxInspectionBytes($settings);
        $filenameEntry = $filenameExtension !== '' ? $this->registry->forExtension($filenameExtension) : null;
        $signatureBytes = max(1, $this->positiveIntegerConfig(key: 'documents.signature_bytes', default: 8192));

        if ($localPath !== null) {
            if (! is_file($localPath)) {
                throw new DependencyUnavailable(Dependency::Storage);
            }
            $stagedSize = @filesize($localPath);
            if ($stagedSize === false) {
                throw new DependencyUnavailable(Dependency::Storage);
            }
            if ($stagedSize > $maxBytes) {
                return new DocumentFormatEvidence($filenameEntry['format'] ?? null, $filenameExtension, $version->mime, null, UnprocessableReason::TooLarge, "размер версии превышает {$maxBytes} байт");
            }
            $stream = @fopen($localPath, 'rb');
            if (! is_resource($stream)) {
                throw new DependencyUnavailable(Dependency::Storage);
            }
            try {
                $content = $this->readPrefix($stream, $signatureBytes);
                $extendedContent = $content;
                if ($this->needsContainerLookahead($content) && ! feof($stream)) {
                    $extra = $this->readPrefix($stream, 65536 - strlen($content));
                    if ($extra !== '') {
                        $extendedContent .= $extra;
                    }
                }
            } finally {
                fclose($stream);
            }

            return $this->evaluateEvidence($version, $filenameExtension, $filenameEntry, $content, $extendedContent, $localPath);
        }

        try {
            $location = $this->locations->forDocumentVersion($version);
            $disk = Storage::disk($location->disk);
            if (! $disk->fileExists($location->path)) {
                throw new DependencyUnavailable(Dependency::Storage);
            }
            $stream = $disk->readStream($location->path);
        } catch (FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            throw new DependencyUnavailable(Dependency::Storage, previous: $failure);
        }

        if (! is_resource($stream)) {
            throw new DependencyUnavailable(Dependency::Storage);
        }

        $stagedTempPath = null;
        $tooLargeDuringStage = false;
        try {
            try {
                $content = $this->readPrefix($stream, $signatureBytes);
                $extendedContent = $content;
                // Extend prefix up to 64 KiB for OLE2/ZIP containers so OOXML/Workbook markers past 8 KiB are seen.
                if ($this->needsContainerLookahead($content) && ! feof($stream)) {
                    $extra = $this->readPrefix($stream, 65536 - strlen($content));
                    if ($extra !== '') {
                        $extendedContent .= $extra;
                    }
                }
                if ($this->needsContainerLookahead($content)) {
                    if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
                        $candidate = $disk->path($location->path);
                        if (is_file($candidate)) {
                            $localPath = $candidate;
                        }
                    }
                    if ($localPath === null) {
                        $stagedTempPath = PipelineTemporaryFile::create(prefix: 'inspect_', extension: 'bin');
                        $tooLargeDuringStage = ! $this->stageContainerForInspection($extendedContent, $stream, $stagedTempPath, $maxBytes);
                        if (! $tooLargeDuringStage) {
                            $localPath = $stagedTempPath;
                        }
                    }
                }
            } finally {
                fclose($stream);
            }

            if ($tooLargeDuringStage) {
                return new DocumentFormatEvidence($filenameEntry['format'] ?? null, $filenameExtension, $version->mime, null, UnprocessableReason::TooLarge, "размер версии превышает {$maxBytes} байт");
            }

            return $this->evaluateEvidence($version, $filenameExtension, $filenameEntry, $content, $extendedContent, $localPath);
        } finally {
            if ($stagedTempPath !== null && is_file($stagedTempPath)) {
                @unlink($stagedTempPath);
            }
        }
    }

    /** @param array{format: DocumentFormat, mimes: list<string>, strategy: class-string<PreparationStrategy>}|null $filenameEntry */
    private function evaluateEvidence(
        DocumentVersion $version,
        string $filenameExtension,
        ?array $filenameEntry,
        string $content,
        string $extendedContent,
        ?string $localPath,
    ): DocumentFormatEvidence {
        $mime = MimeDetector::of($content);
        $detectedExtension = DocumentExtensionDetector::fromContent(
            mime: $mime,
            contentHead: $extendedContent,
            filename: $version->filename,
            localPath: $localPath,
        );

        $skip = $this->inspectMetadata($version);
        if ($skip !== null && ($detectedExtension === $filenameExtension || in_array($detectedExtension, [null, 'txt', 'sig', 'p7s'], true))) {
            return $skip;
        }
        if ($detectedExtension === 'txt' && $filenameEntry !== null && $filenameEntry['format'] !== DocumentFormat::Text
            && ! str_contains($content, "\n") && ! str_contains($content, "\t")) {
            $detectedExtension = null;
        }
        $detectedEntry = $detectedExtension !== null ? $this->registry->forExtension($detectedExtension) : null;
        if ($detectedEntry !== null
            && ($this->mimeMatchesDetectedExtension($mime, $detectedExtension, $detectedEntry['mimes'])
                || ($detectedExtension === 'zip' && $localPath !== null && self::nestedOfficeHeader($extendedContent, $mime)))
            && $this->probe(extension: $detectedExtension, content: $extendedContent)) {
            return new DocumentFormatEvidence(
                $detectedEntry['format'],
                $detectedExtension,
                $mime,
                $detectedEntry['strategy'],
                null,
                null,
            );
        }

        if ($skip !== null) {
            return $skip;
        }
        if ($filenameEntry !== null) {
            return new DocumentFormatEvidence(
                $filenameEntry['format'],
                $filenameExtension,
                $mime,
                null,
                UnprocessableReason::FormatMismatch,
                'extension, detected MIME или signature не совпали',
            );
        }

        return new DocumentFormatEvidence(
            null,
            $detectedExtension ?? $filenameExtension,
            $mime,
            null,
            UnprocessableReason::UnsupportedFormat,
            'формат отсутствует в закрытом registry',
        );
    }

    // libmagic may see inside an uncompressed first ZIP member. The local
    // directory must identify the outer archive, and a second ZIP header
    // must start precisely at the first member's data offset.
    private static function nestedOfficeHeader(string $content, string $mime): bool
    {
        if (! in_array($mime, [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ], true) || strlen($content) < 34 || ! str_starts_with($content, "PK\x03\x04")
            || (ord($content[6]) & 1) !== 0 || substr($content, 8, 2) !== "\0\0") {
            return false;
        }
        $offset = 30 + ord($content[26]) + 256 * ord($content[27]) + ord($content[28]) + 256 * ord($content[29]);

        return substr($content, $offset, 4) === "PK\x03\x04";
    }

    /** @param list<string> $allowedMimes */
    private function mimeMatchesDetectedExtension(string $mime, string $detectedExtension, array $allowedMimes): bool
    {
        if (in_array($mime, $allowedMimes, true)) {
            return true;
        }

        // libmagic classifies OOXML ZIP containers containing `xl/` (including .xlsb) as spreadsheetml.sheet.
        if ($detectedExtension === 'xlsb'
            && $mime === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') {
            return true;
        }

        // libmagic classifies UTF-8 BOM / leading-whitespace XML as text/html; probe() still enforces looksLikeXml().
        return in_array($detectedExtension, ['xml', 'gge'], true)
            && $mime === 'text/html';
    }

    private function probe(string $extension, string $content): bool
    {
        return match ($extension) {
            'txt','csv','tsv' => ! str_contains($content, "\0") && trim($content) !== '' && ! str_starts_with(ltrim($content), '<'),
            'pdf' => str_starts_with($content, '%PDF-'),
            'png' => str_starts_with($content, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($content, "\xff\xd8\xff"),
            'bmp' => str_starts_with($content, 'BM'),
            'tif', 'tiff' => str_starts_with($content, "II*\0") || str_starts_with($content, "MM\0*"),
            'webp' => substr($content, 0, 4) === 'RIFF' && substr($content, 8, 4) === 'WEBP',
            'rtf' => str_starts_with(ltrim($content), '{\\rtf'),
            '7z' => str_starts_with($content, "7z\xbc\xaf'\x1c"),
            'rar' => str_starts_with($content, "Rar!\x1a\x07\0") || str_starts_with($content, "Rar!\x1a\x07\x01\0"),
            'xls', 'doc' => str_starts_with($content, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"),
            'xlsx', 'xlsb', 'docx', 'odt', 'ods', 'gsfx', 'zip' => str_starts_with($content, 'PK'),
            'gge', 'xml' => DocumentExtensionDetector::looksLikeXml($content),
            'arps' => DocumentExtensionDetector::looksLikeArps($content),
            default => true,
        };
    }

    private function needsContainerLookahead(string $content): bool
    {
        return str_starts_with($content, 'PK')
            || str_starts_with($content, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1");
    }

    /** @param resource $stream */
    private function stageContainerForInspection(string $prefix, mixed $stream, string $targetPath, int $maxBytes): bool
    {
        $written = strlen($prefix);
        if ($written > $maxBytes) {
            return false;
        }
        $target = @fopen($targetPath, 'wb');
        if (! is_resource($target)) {
            throw new RuntimeException('Не удалось создать временный файл для инспекции контейнера.');
        }
        try {
            if ($prefix !== '' && fwrite($target, $prefix) !== strlen($prefix)) {
                throw new RuntimeException('Не удалось записать префикс контейнера для инспекции.');
            }
            while (! feof($stream)) {
                $chunk = fread($stream, max(1, min(65536, $maxBytes - $written + 1)));
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new RuntimeException('Не удалось прочитать контейнер для инспекции.');
                }
                if ($chunk === '') {
                    break;
                }
                $written += strlen($chunk);
                if ($written > $maxBytes) {
                    return false;
                }
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Не удалось записать контейнер для инспекции.');
                }
            }

            return true;
        } finally {
            fclose($target);
        }
    }

    /** @param resource $stream */
    private function readPrefix(mixed $stream, int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        $buffer = '';
        while (strlen($buffer) < $length && ! feof($stream)) {
            $remaining = $length - strlen($buffer);
            if ($remaining <= 0) {
                break;
            }
            $chunk = fread($stream, $remaining);
            if ($chunk === false) {
                throw new RuntimeException('Не удалось прочитать сигнатуру документа.');
            }
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function maxInspectionBytes(?DocumentAcquisitionSettings $settings): int
    {
        $configured = $this->positiveIntegerConfig(
            key: 'documents.inspection_max_bytes',
            default: self::DEFAULT_INSPECTION_MAX_BYTES,
        );
        if ($configured !== self::DEFAULT_INSPECTION_MAX_BYTES) {
            return $configured;
        }

        if ($settings !== null && $settings->download_max_mb > 0) {
            return $settings->download_max_mb * 1024 * 1024;
        }

        return $configured;
    }

    private function settings(): ?DocumentAcquisitionSettings
    {
        try {
            return app(DocumentAcquisitionSettings::class);
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }

    private function positiveIntegerConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        if (! is_int($value) || $value <= 0) {
            throw new \UnexpectedValueException("{$key} must be a positive integer.");
        }

        return $value;
    }
}
