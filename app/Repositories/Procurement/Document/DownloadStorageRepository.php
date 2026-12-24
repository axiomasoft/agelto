<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DownloadReservations;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Network\CallerOwnerType;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class DownloadStorageRepository
{
    public function __construct(private AuthorityRepository $authority, private StorageCapacityRepository $capacity,
        private ProcessTransaction $transactions, private DownloadPolicy $policy, private SubjectLockResolver $subjects) {}

    public function reserve(ExecutionLease $lease): DownloadReservations|StageBlocked|null
    {
        $snapshot = $this->authority->readAuthoritySnapshot($lease->workId);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw new LeaseLost('Missing download authority.');
        }
        $restore = ArtifactRepairRepository::restoreAuthorization($lease->workId->value, $lease->generation)?->blob;
        $domain = $restore->domainId ?? $this->domain($this->policy->durableDomain);
        $tmp = $this->domain($this->policy->temporaryDomain);
        $reservations = new DownloadReservations(
            new StorageReservationRequest(new ProcessUuid((string) Str::uuid()), $domain, $lease->token, $lease->generation,
                $this->policy->maxBytes, StoragePhase::Download, $restore->disk ?? $this->policy->disk, $lease->workId->value, $lease->attemptId),
            // cURL sink + transport artifact + verified upload spool; conservative combined ceiling.
            new StorageReservationRequest(new ProcessUuid((string) Str::uuid()), $tmp, $lease->token, $lease->generation,
                $this->policy->maxBytes * 3, StoragePhase::Download, $this->policy->temporaryDisk, $lease->workId->value, $lease->attemptId));
        try {
            return $this->transactions->run(function () use ($snapshot, $lease, $reservations, $domain, $tmp): DownloadReservations|StageBlocked {
                $prefix = $this->authority->lockPrefix($snapshot, false, storageDomains: [$domain, $tmp]);
                if ($prefix instanceof PrefixFailure || ! $prefix->intentActive
                    || $prefix->work->string('state') !== WorkState::Running->value || $prefix->work->bool('lease_expired')
                    || $prefix->work->int('generation') !== $lease->generation || $prefix->work->nullableString('owner_token') !== $lease->token->value
                    || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value)
                    || $prefix->group?->nullableString('attempt_id') !== $lease->attemptId->value
                    || $this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
                    throw new LeaseLost('Download storage reservation lost its execution fence.');
                }
                if (! $prefix->controlsEnabled) {
                    return new StageBlocked(BlockedReason::Paused);
                }
                if (! $prefix->handlerHealthy) {
                    return new StageBlocked(BlockedReason::HandlerHold);
                }
                if (! $this->capacity->reserveLocked($reservations->durable) || ! $this->capacity->reserveLocked($reservations->temporary)) {
                    throw new \OverflowException('Download storage capacity exhausted.');
                }

                return $reservations;
            });
        } catch (\OverflowException) {
            // Roll back BOTH reservations if either domain cannot fit the full ceiling.
            return null;
        }
    }

    /** Logical download and its one signed refresh share a finite physical-send ceiling. */
    public function sends(ExecutionLease $lease): int
    {
        $tables = PackageSchema::tables();
        $attemptsTable = $tables['attempts'] ?? throw new \LogicException('Missing PackageSchema attempts table.');
        $operationsTable = $tables['operations'] ?? throw new \LogicException('Missing PackageSchema operations table.');
        if (! DB::getSchemaBuilder()->hasTable($attemptsTable)) {
            return 0;
        }

        $callerOwnerTypeProcessAttempt = CallerOwnerType::ProcessAttempt->value;

        return LedgerRow::one("SELECT count(DISTINCT a.physical_attempt_id) AS sends
            FROM {$attemptsTable} a
            JOIN {$operationsTable} o ON o.id=a.operation_id AND o.tenant_key=a.tenant_key
            WHERE a.tenant_key=? AND ((o.owner_type='{$callerOwnerTypeProcessAttempt}' AND o.owner_id=? AND o.owner_generation=?) OR o.parent_attempt_id=?)",
            [TenantKey::SYSTEM, $lease->attemptId->value, $lease->generation, $lease->attemptId->value])?->int('sends') ?? 0;
    }

    public function workExists(string $workId): bool
    {
        return DB::table('prc_process_work')->where('id', $workId)->exists();
    }

    public function availableBlob(string $blobId): ?BlobReference
    {
        $blobRow = LedgerRow::one(
            "SELECT *, encode(content_hash, 'hex') AS hash
             FROM prc_document_blobs
             WHERE id = ? AND deletion_marked_at IS NULL",
            [$blobId],
        );

        return $blobRow === null ? null : ArtifactRepository::reference($blobRow);
    }

    public function platformCode(int $documentId): ?string
    {
        return LedgerRow::one(
            'SELECT pl.code FROM prc_documents d JOIN prc_platforms pl ON pl.id = d.platform_id WHERE d.id = ?',
            [$documentId],
        )?->nullableString('code');
    }

    private function domain(string $key): ProcessUuid
    {
        $row = LedgerRow::one('SELECT id FROM prc_storage_domains WHERE domain_key=?', [$key])
            ?? throw new \LogicException('Download storage domain must be explicitly provisioned.');

        return new ProcessUuid($row->string('id'));
    }
}
