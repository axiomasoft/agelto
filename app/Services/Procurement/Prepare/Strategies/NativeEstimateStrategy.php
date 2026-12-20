<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Strategies;

use App\Actions\Procurement\Document\MarkDocumentUnprocessableAction;
use App\Enums\Procurement\Document\PreparationResult;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\RepresentationStoreRepository;
use App\Services\Procurement\Prepare\Archive\ArchiveDepthExceededException;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Services\Procurement\Prepare\RepresentationWriter;
use App\Services\Procurement\Prepare\Tools\PreparedRepresentationHelper;
use App\Services\Storage\FileLocationResolver;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Legacy PreparationStrategy wrapper for `.gge`, `.xml` (ГГЭ/ГрандСмета), and `.arps`.
 */
final readonly class NativeEstimateStrategy implements PreparationStrategy
{
    public function __construct(
        private RepresentationStoreRepository $representations,
        private RepresentationWriter $writer,
        private MarkDocumentUnprocessableAction $markUnprocessable,
        private FileLocationResolver $locationResolver,
        private NativeEstimateParser $parser,
    ) {}

    public function process(Document $document, DocumentVersion $version, ?float $deadlineAt = null): PreparationResult
    {
        if ($this->representations->find($version, RepresentationKind::StructuredXml) !== null
            || $this->representations->find($version, RepresentationKind::Text) !== null) {
            return PreparationResult::ReadyForScreening;
        }

        $diskName = $this->locationResolver->currentDocumentsDisk();
        $disk = Storage::disk($diskName);
        $sourceDiskName = $version->disk !== '' ? $version->disk : $diskName;
        $sourceDisk = $sourceDiskName === $diskName ? $disk : Storage::disk($sourceDiskName);
        $localInput = PipelineTemporaryFile::create(prefix: 'native_', extension: $version->extension ?: 'xml');

        try {
            ArchiveWorkspaceHelper::copyToLocal($sourceDisk, $version->storage_path, $localInput, deadlineAt: $deadlineAt);

            try {
                $parsed = $this->parser->parseLocal($localInput, $version->extension, deadlineAt: $deadlineAt);
            } catch (OperationBudgetExceeded|ToolCleanupUnconfirmed|ToolUnavailable $exception) {
                throw $exception;
            } catch (ArchiveDepthExceededException $exception) {
                PreparedRepresentationHelper::markUnprocessable(
                    $this->markUnprocessable,
                    $document,
                    UnprocessableReason::ArchiveDepthExceeded,
                    $exception->getMessage(),
                );

                return PreparationResult::Unprocessable;
            } catch (ArchivePasswordProtectedException $exception) {
                PreparedRepresentationHelper::markUnprocessable(
                    $this->markUnprocessable,
                    $document,
                    UnprocessableReason::PasswordProtected,
                    $exception->getMessage(),
                );

                return PreparationResult::Unprocessable;
            } catch (ArchiveUnsupportedException $exception) {
                PreparedRepresentationHelper::markUnprocessable(
                    $this->markUnprocessable,
                    $document,
                    UnprocessableReason::ArchiveUnsupported,
                    $exception->getMessage(),
                );

                return PreparationResult::Unprocessable;
            } catch (ArchiveValidationException $exception) {
                PreparedRepresentationHelper::markUnprocessable(
                    $this->markUnprocessable,
                    $document,
                    $exception->violation->unprocessableReason(),
                    $exception->getMessage(),
                );

                return PreparationResult::Unprocessable;
            } catch (RuntimeException $exception) {
                PreparedRepresentationHelper::markUnprocessable(
                    $this->markUnprocessable,
                    $document,
                    UnprocessableReason::UnreadableFormat,
                    $exception->getMessage(),
                );

                return PreparationResult::Unprocessable;
            }

            if ($parsed['kind'] === RepresentationKind::Text) {
                $textPath = PreparedRepresentationHelper::preparedPathForKind($version, RepresentationKind::Text);
                $this->writer->write($disk, $version, RepresentationKind::Text, $textPath, $parsed['text'], [
                    'storage_path' => $textPath,
                    'disk' => $diskName,
                    'size_bytes' => strlen($parsed['text']),
                    'mime' => 'text/plain',
                    'meta' => $parsed['meta'],
                    'generated_at' => now(),
                ]);

                return PreparationResult::ReadyForScreening;
            }

            $structuredPath = PreparedRepresentationHelper::preparedPathForKind($version, RepresentationKind::StructuredXml);
            $this->writer->write($disk, $version, RepresentationKind::StructuredXml, $structuredPath, $parsed['json'], [
                'storage_path' => $structuredPath,
                'disk' => $diskName,
                'size_bytes' => strlen($parsed['json']),
                'mime' => 'application/json',
                'meta' => $parsed['meta'],
                'generated_at' => now(),
            ]);

            $textPath = PreparedRepresentationHelper::preparedPathForKind($version, RepresentationKind::Text);
            $this->writer->write($disk, $version, RepresentationKind::Text, $textPath, $parsed['text'], [
                'storage_path' => $textPath,
                'disk' => $diskName,
                'size_bytes' => strlen($parsed['text']),
                'mime' => 'text/plain',
                'meta' => $parsed['meta'],
                'generated_at' => now(),
            ]);

            return PreparationResult::ReadyForScreening;
        } finally {
            @unlink($localInput);
        }
    }
}
