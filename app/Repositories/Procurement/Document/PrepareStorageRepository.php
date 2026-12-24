<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Document\StorageReservationStatus;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Document\Workspace\WorkspaceLockHandle;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;

final readonly class PrepareStorageRepository
{
    public function __construct(private AuthorityRepository $authority, private StorageCapacityRepository $capacity,
        private ProcessTransaction $transactions, private PreparePolicy $policy, private SubjectLockResolver $subjects,
        private ArtifactGarbageCollector $gc) {}

    public function reserve(ExecutionLease $lease, ?int $sourceBytes = null): PrepareReservations|StageBlocked|null
    {
        $snapshot = $this->authority->readAuthoritySnapshot($lease->workId);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw new LeaseLost('Missing prepare authority.');
        }
        $domain = $this->domain($this->policy->durableDomain);
        $tmp = $this->domain($this->policy->temporaryDomain);
        $artifactBytes = PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy);
        $resolvedSourceBytes = max(0, $sourceBytes ?? config()->integer('documents.download.max_bytes'));
        $workspaceBytes = config()->boolean('documents.backpressure.guard_disk')
            ? $this->policy->workspaceBytes($resolvedSourceBytes,
                ArchiveBudget::resolve()->maxTotalBytes, config()->integer('documents.prepare.raster_batch_bytes'))
            : max($this->policy->tmpBytes, $resolvedSourceBytes);
        $reservations = new PrepareReservations(
            new StorageReservationRequest(new ProcessUuid((string) Str::uuid()), $domain, $lease->token, $lease->generation,
                $artifactBytes, StoragePhase::Prepare, $this->policy->disk, $lease->workId->value, $lease->attemptId),
            // Isolated upload spool; workspace has its own independent charge.
            new StorageReservationRequest(new ProcessUuid((string) Str::uuid()), $tmp, $lease->token, $lease->generation,
                $artifactBytes + PrepareWorkspace::SPOOL_PROOF_BYTES, StoragePhase::Prepare, $this->policy->temporaryDisk, $lease->workId->value, $lease->attemptId),
            new StorageReservationRequest(new ProcessUuid((string) Str::uuid()), $tmp, $lease->token, $lease->generation,
                $workspaceBytes, StoragePhase::Prepare, $this->policy->temporaryDisk, $lease->workId->value, $lease->attemptId));
        try {
            return $this->transactions->run(function () use ($snapshot, $lease, $reservations, $domain, $tmp): PrepareReservations|StageBlocked {
                $prefix = $this->authority->lockPrefix($snapshot, false, storageDomains: [$domain, $tmp]);
                if ($prefix instanceof PrefixFailure || ! $prefix->intentActive
                    || $prefix->work->string('state') !== WorkState::Running->value || $prefix->work->bool('lease_expired')
                    || $prefix->work->int('generation') !== $lease->generation || $prefix->work->nullableString('owner_token') !== $lease->token->value
                    || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value)
                    || $prefix->group?->nullableString('attempt_id') !== $lease->attemptId->value
                    || $this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
                    throw new LeaseLost('Prepare storage reservation lost its execution fence.');
                }
                if (! $prefix->controlsEnabled) {
                    return new StageBlocked(BlockedReason::Paused);
                }
                if (! $prefix->handlerHealthy) {
                    return new StageBlocked(BlockedReason::HandlerHold);
                }
                if (! $this->capacity->reserveLocked($reservations->output) || ! $this->capacity->reserveLocked($reservations->spool) || ! $this->capacity->reserveLocked($reservations->workspace)) {
                    throw new \OverflowException('Prepare storage capacity exhausted.');
                }

                return $reservations;
            });
        } catch (\OverflowException) {
            // Roll back BOTH reservations if either domain cannot fit the full ceiling.
            return null;
        }
    }

    /** Only the returning handler or reconciliation of a non-running attempt may retry an abandoned workspace. */
    public function retryTemporaryCleanup(StorageReservationRequest $request, PrepareWorkspace $workspace, bool $handlerFinished = false): bool
    {
        $row = $this->capacity->reservation($request);
        $this->capacity->assertIdentity($request, $row);
        if ($request->phase !== StoragePhase::Prepare || $request->workId === null
            || $request->disk !== $this->policy->temporaryDisk || $request->domainId != $this->domain($this->policy->temporaryDomain)) {
            throw new \LogicException('Expected a temporary prepare reservation.');
        }

        if (! $handlerFinished && $this->capacity->isLedgerOwnerActive($request)) {
            return false;
        }
        if ($row->string('status') === StorageReservationStatus::Writing->value && self::stoppedWithoutOwnerFile($request)) {
            // GC still verifies deletion and removes sidecars before returning the bytes.
            $this->capacity->finishStoppedWrite($request);

            return $this->gc->cleanup($request);
        }

        return $workspace->cleanup($request);
    }

    public static function stoppedWithoutOwnerFile(StorageReservationRequest $request): bool
    {
        $disk = Storage::disk($request->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return false;
        }
        $path = $disk->path($request->objectKey());
        $parent = dirname($path);
        clearstatcache(true);
        // A failed stat on an unavailable mount or inaccessible directory is not evidence of deletion.
        $uploads = dirname($parent);
        if (! is_dir($uploads) || ! is_readable($uploads) || ! is_executable($uploads) || is_link($parent)) {
            return false;
        }
        if (! file_exists($parent)) {
            return true;
        }
        if (! is_dir($parent) || ! is_readable($parent) || ! is_executable($parent)
            || WorkspaceLockHandle::isLocked($path.'.lock') || is_link($path)
            || file_exists($path.'.owner') || is_link($path.'.owner')) {
            return false;
        }
        if (! file_exists($path)) {
            return true;
        }

        // Partial directory deletion can leave an empty directory or the handler's stop receipt without owner.json.
        // Leave any tool evidence (including legacy receipts) to PrepareWorkspace.
        if (! is_dir($path) || ! is_readable($path) || ! is_executable($path)
            || file_exists($path.'/owner.json') || is_link($path.'/owner.json')
            || glob($path.'/tool-*') !== [] || PrepareWorkspace::directoryHasActiveTools($path)) {
            return false;
        }
        $entries = scandir($path);
        if ($entries === ['.', '..']) {
            return true;
        }

        return ! is_link($path.'/php-finished') && is_file($path.'/php-finished')
            && @file_get_contents($path.'/php-finished') === $request->id->value;
    }

    private function domain(string $key): ProcessUuid
    {
        $row = LedgerRow::one('SELECT id FROM prc_storage_domains WHERE domain_key=?', [$key])
            ?? throw new \LogicException('Prepare storage domain must be explicitly provisioned.');

        return new ProcessUuid($row->string('id'));
    }
}
