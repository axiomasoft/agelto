<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\DocumentFormatInspector;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** Read-only recovery proof. The repository checks the immutable source identities again before claiming deletion. */
final readonly class ArchiveMemberVerification
{
    public function __construct(
        private BlobStore $blobs,
        private DocumentActionRepository $documents,
        private PreparePolicy $policy,
        private DocumentFormatInspector $inspector,
        private ArchiveStrategy $archives,
    ) {}

    public function verify(BlobRetentionCandidate $candidate): bool
    {
        TransactionGuard::forbidActive('Archive member verification');
        $archive = $candidate->archive;
        $member = $candidate->archiveMemberPath;
        $format = $candidate->archiveFormat;
        if ($archive === null || $member === null || ! in_array($format, ['zip', '7z', 'rar'], true)
            || $this->policy->settingsUnavailable || $candidate->blob->sizeBytes > $this->policy->tmpBytes - $archive->sizeBytes) {
            return false;
        }
        $settings = $this->retentionSettings();
        if ($settings === null) {
            return false;
        }
        $version = $this->documents->versionWithDocument($candidate->sourceVersionId);
        if ($version === null || $version->document_id !== $candidate->sourceDocumentId
            || $version->parent_version_id !== null || $version->document?->archive_depth !== 0
            || $version->blob_id !== $archive->id->value || $version->content_hash !== $archive->hash->hex
            || $version->size_bytes !== $archive->sizeBytes) {
            return false;
        }

        $start = microtime(true);
        $deadline = $start + $this->policy->chainSeconds;
        $workspace = PipelineTemporaryFile::createDirectory('archive_verification_');
        $cleanupConfirmed = true;
        try {
            $source = $workspace.'/source.'.$format;
            $this->stage($archive, $source, $start + $this->policy->setupSeconds);
            $evidence = $this->inspector->inspect($version, localPath: $source);
            if ($evidence->reason !== null || $evidence->format?->value !== $format) {
                return false;
            }
            $output = $this->archives->extractExistingMember($version, $source, $format, $workspace,
                $member, $candidate->blob->sizeBytes, $deadline, execution: null, retentionSettings: $settings);

            return $this->matches($output, $candidate->blob, $deadline)
                && ! PrepareWorkspace::directoryHasActiveTools($workspace)
                && $settings->toArray() === $this->retentionSettings()?->toArray();
        } catch (ToolCleanupUnconfirmed $failure) {
            $cleanupConfirmed = false;

            throw $failure;
        } catch (ToolUnavailable $error) {
            Log::warning('cleanup.archive_verification_unavailable', [
                'blob_id' => $candidate->blob->id->value,
                'reason' => $error->getMessage() === 'tool_supervisor_unavailable' ? 'tool_supervisor_unavailable' : 'archive_tool_unavailable',
            ]);

            return false;
        } catch (ArchiveValidationException|ArchiveUnsupportedException|ArchivePasswordProtectedException|OperationBudgetExceeded|BoundedStreamException|PolicyUnavailableException|MissingSettings|QueryException) {
            return false;
        } finally {
            if ($cleanupConfirmed && ! PrepareWorkspace::directoryHasActiveTools($workspace)) {
                PipelineTemporaryFile::deleteDirectory($workspace);
            }
        }
    }

    /** Long-running sweepers must read the live limits and must never fall back to deployment defaults. */
    private function retentionSettings(): ?DocumentAcquisitionSettings
    {
        try {
            $settings = clone app(DocumentAcquisitionSettings::class);
            $settings->refresh();

            return Validator::make($settings->toArray(), DocumentAcquisitionSettings::rules())->passes() ? $settings : null;
        } catch (\Exception|\TypeError) {
            return null;
        }
    }

    private function stage(BlobReference $archive, string $path, float $deadline): void
    {
        $file = fopen($path, 'xb');
        if ($file === false) {
            throw new ArtifactUnavailable('Archive verification workspace unavailable.');
        }
        try {
            // The inspected and extracted bytes must be the same stream whose SHA-256 was verified.
            $this->blobs->verifyBlobReference($archive, observe: static function (string $chunk) use ($file, $deadline): void {
                if (microtime(true) >= $deadline) {
                    throw OperationBudgetExceeded::forOperation('archive verification', 0, 1);
                }
                if (fwrite($file, $chunk) !== strlen($chunk)) {
                    throw new ArtifactUnavailable('Archive verification write failed.');
                }
            });
            if (! fflush($file)) {
                throw new ArtifactUnavailable('Archive verification flush failed.');
            }
        } finally {
            fclose($file);
        }
    }

    private function matches(string $path, BlobReference $expected, float $deadline): bool
    {
        ArchiveWorkspaceHelper::assertWithinDeadline($deadline);
        if (! is_file($path) || is_link($path)) {
            return false;
        }
        $file = fopen($path, 'rb');
        if ($file === false) {
            return false;
        }
        try {
            $actual = BoundedStreamHasher::process($file, $expected->sizeBytes, capReadLength: true,
                onTick: static function () use ($deadline): void {
                    ArchiveWorkspaceHelper::assertWithinDeadline($deadline);
                });

            return $actual->bytes === $expected->sizeBytes && hash_equals($expected->hash->hex, $actual->sha256);
        } finally {
            fclose($file);
        }
    }
}
