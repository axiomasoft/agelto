<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\Storage;

final readonly class GenerationSourceFiles
{
    public function __construct(
        private ?PdfPageSlicer $pdfSlicer,
        private AnalysisInputRepository $inputs,
    ) {}

    public function sliceWindowPdf(
        int $documentVersionId,
        PageRange $range,
        ?int $contextPage = null,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
    ): ?InlineFileAttachment {
        $blob = $this->inputs->pdfSource($documentVersionId);
        if ($blob === null || strtolower(pathinfo($blob->string('filename'), PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }
        $disk = $blob->string('disk');
        $key = $blob->string('object_key');
        if (! Storage::disk($disk)->exists($key)) {
            return null;
        }

        TransactionGuard::forbidActive('Window PDF slice object read');
        $tmpInput = PipelineTemporaryFile::create('window_pdf_src_', 'pdf');
        $slicedPath = null;
        try {
            if (! $this->streamBlobToTempFile(
                disk: $disk,
                objectKey: $key,
                targetPath: $tmpInput,
                expectedHash: $blob->string('blob_hash'),
                requirePdfMagic: true,
                execution: $execution,
            )) {
                return null;
            }
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $zeroStart = ($contextPage !== null && $contextPage >= 0) ? min($range->start, $contextPage) : $range->start;
            $sliceStart = max(1, $zeroStart + 1);
            $sliceEnd = max($sliceStart, $range->end);
            $slicedPath = $slicer->sliceRange($tmpInput, $sliceStart, $sliceEnd, $deadlineAt, $execution);
            $sliceSize = @filesize($slicedPath);
            $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
            if (is_int($sliceSize) && $sliceSize <= InlineFileAttachment::MAX_DECODED_BYTES && $memoryLimit > 0) {
                // Reserve room for raw PDF bytes and concurrent base64, JSON and transport buffers.
                $encodedSize = 4 * intdiv($sliceSize + 2, 3);
                $required = $sliceSize + 4 * $encodedSize + 32 * 1024 * 1024;
                if ($required > $memoryLimit - memory_get_usage(true)) {
                    throw new OperationDenied('inline_pdf_memory_limit');
                }
            }
            $sliceBytes = $this->readBoundedFileBytes($slicedPath, InlineFileAttachment::MAX_DECODED_BYTES, $execution);
            if ($sliceBytes === null) {
                return null;
            }

            return InlineFileAttachment::fromBytes(
                filename: "window_{$sliceStart}_{$sliceEnd}.pdf",
                bytes: $sliceBytes,
                mimeType: 'application/pdf',
                detail: 'high',
            );
        } finally {
            if (is_string($slicedPath) && $slicedPath !== $tmpInput) {
                @unlink($slicedPath);
            }
            @unlink($tmpInput);
        }
    }

    public function slicePdfBytesForWindow(
        string $disk,
        string $objectKey,
        string $expectedHash,
        int $sliceStart,
        int $sliceEnd,
        int $maxBytes,
        ?float $deadlineAt,
        ?ExecutionContext $execution,
    ): ?string {
        if (! Storage::disk($disk)->exists($objectKey)) {
            return null;
        }
        $tmpInput = PipelineTemporaryFile::create('gem_pdf_src_', 'pdf');
        $slicedPath = null;
        try {
            if (! $this->streamBlobToTempFile(
                disk: $disk,
                objectKey: $objectKey,
                targetPath: $tmpInput,
                expectedHash: $expectedHash,
                requirePdfMagic: true,
                execution: $execution,
            )) {
                throw new OperationDenied('immutable_file_or_capability_mismatch');
            }
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $slicedPath = $slicer->sliceRange($tmpInput, $sliceStart, $sliceEnd, $deadlineAt, $execution);

            return $this->readBoundedFileBytes($slicedPath, $maxBytes, $execution);
        } finally {
            if (is_string($slicedPath) && $slicedPath !== $tmpInput) {
                @unlink($slicedPath);
            }
            @unlink($tmpInput);
        }
    }

    public function readBoundedFileBytes(string $path, int $maxBytes, ?ExecutionContext $execution = null): ?string
    {
        clearstatcache(true, $path);
        $fileSize = @filesize($path);
        if (! is_int($fileSize) || $fileSize < 1) {
            return null;
        }
        if ($fileSize > $maxBytes) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }
        $fp = @fopen($path, 'rb');
        if (! is_resource($fp)) {
            return null;
        }
        $buffer = '';
        $totalBytes = 0;
        try {
            while (! feof($fp)) {
                $execution?->tick();
                $chunk = fread($fp, 65_536);
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    continue;
                }
                $totalBytes += strlen($chunk);
                if ($totalBytes > $maxBytes) {
                    throw new OperationDenied('immutable_file_or_capability_mismatch');
                }
                $buffer .= $chunk;
            }
        } finally {
            fclose($fp);
        }

        return $totalBytes > 0 ? $buffer : null;
    }

    public function streamVerifiedBlobBytes(
        string $disk,
        string $objectKey,
        string $expectedHash,
        bool $requirePdfMagic,
        ExecutionContext $execution,
    ): ?string {
        if (! Storage::disk($disk)->exists($objectKey)) {
            return null;
        }
        $tmp = PipelineTemporaryFile::create('gemini_blob_', $requirePdfMagic ? 'pdf' : 'bin');
        try {
            if (! $this->streamBlobToTempFile($disk, $objectKey, $tmp, $expectedHash, $requirePdfMagic, $execution)) {
                throw new OperationDenied('immutable_file_or_capability_mismatch');
            }

            return $this->readBoundedFileBytes($tmp, ProviderCapabilities::MAX_ALLOWED_FILE_BYTES, $execution);
        } finally {
            @unlink($tmp);
        }
    }

    private function streamBlobToTempFile(
        string $disk,
        string $objectKey,
        string $targetPath,
        string $expectedHash,
        bool $requirePdfMagic,
        ?ExecutionContext $execution,
    ): bool {
        $stream = Storage::disk($disk)->readStream($objectKey);
        if (! is_resource($stream)) {
            return false;
        }
        $out = fopen($targetPath, 'wb');
        if (! is_resource($out)) {
            fclose($stream);

            return false;
        }
        $hashCtx = hash_init('sha256');
        $firstChunk = true;
        $totalBytes = 0;
        try {
            while (! feof($stream)) {
                $execution?->tick();
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    return false;
                }
                if ($chunk === '') {
                    continue;
                }
                if ($firstChunk) {
                    $firstChunk = false;
                    if ($requirePdfMagic && ! str_starts_with($chunk, '%PDF-')) {
                        return false;
                    }
                }
                $totalBytes += strlen($chunk);
                hash_update($hashCtx, $chunk);
                if (fwrite($out, $chunk) === false) {
                    return false;
                }
            }
        } finally {
            fclose($stream);
            fclose($out);
        }

        return ! $firstChunk && $totalBytes > 0 && hash_equals($expectedHash, hash_final($hashCtx));
    }
}
