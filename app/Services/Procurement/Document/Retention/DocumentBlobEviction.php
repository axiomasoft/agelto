<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Dto\Procurement\Document\Storage\BlobDeletion;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\EvictedDocumentRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\GarbageCollectionDisk;
use App\Support\Database\TransactionGuard;
use Illuminate\Support\Facades\Config;

final readonly class DocumentBlobEviction
{
    public function __construct(
        private BlobStore $blobs,
        private BlobRetentionRepository $repository,
        private ArchiveMemberVerification $members,
        private EvictedDocumentRepository $evicted,
        private CleanupPolicyRepository $policies,
    ) {}

    /** Called after durable screening. A missing candidate will be checked by the scheduled sweep. */
    public function afterScreening(int $versionId): void
    {
        if (! Config::boolean('documents.retention.enabled') || ! $this->enabled(RetentionMode::AfterProcessing)) {
            return;
        }
        TransactionGuard::forbidActive('Document screening retention');
        $overrides = $this->policies->overrides();
        $originals = $this->policies->get(CleanupHandlerKey::DocumentsBlobs, $overrides);
        if (! $originals->active() || $originals->hours() > 0) {
            return;
        }
        $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
        $candidate = $this->repository->forScreening($versionId, $policy);
        if ($candidate === null || ! $this->evict($candidate, $policy) || ! Config::boolean('documents.retention.representations_enabled')) {
            return;
        }
        $representations = $this->policies->get(CleanupHandlerKey::DocumentsNonEstimates, $overrides);
        if (! $representations->active() || $representations->hours() > 0) {
            return;
        }
        foreach ($this->evicted->representations(min(100, $representations->batch_limit), versionId: $versionId) as $row) {
            if ($row !== null) {
                $this->evictRepresentation($row);
            }
        }
    }

    private function enabled(RetentionMode $requested): bool
    {
        $mode = RetentionMode::tryFrom(Config::string('documents.retention.policy'));

        return $mode === $requested || ($mode === RetentionMode::Combined && $requested === RetentionMode::AfterProcessing);
    }

    /** Только ручная сверка после остановки очистки и завершения всех отправленных запросов. */
    public function reconcileStopped(BlobDeletion $ticket): void
    {
        TransactionGuard::forbidActive('Document blob reconciliation');
        if (Config::boolean('documents.retention.enabled')) {
            throw new \LogicException('Stop document retention before reconciliation.');
        }
        $blob = $ticket->blob;
        $disk = GarbageCollectionDisk::for($blob->disk);
        if ($disk->exists($blob->objectKey)) {
            $this->blobs->verifyBlobReference($blob);
            $this->repository->releaseVerified($ticket);

            return;
        }
        // Никакой повторной посылки DELETE. Ошибка проверки оставляет объект в карантине.
        $this->repository->finish($ticket);
    }

    /** false означает, что объект изменился после выборки, и мы его пропустили. */
    public function evict(BlobRetentionCandidate $candidate, BlobRetentionPolicy $policy): bool
    {
        TransactionGuard::forbidActive('Document blob eviction');
        if (! Config::boolean('documents.retention.enabled') || ! $this->enabled($policy->mode)) {
            throw new \LogicException('The requested document retention policy is not enabled.');
        }

        $blob = $candidate->blob;
        if ($candidate->representation !== null) {
            $signals = new RepresentationEstimateSignals;
            $this->blobs->verifyBlobReference($candidate->representation, observe: $signals->observe(...));
            if (! $signals->allowsRemoval($candidate->candidateDue)) {
                return false;
            }
        }
        if ($candidate->representation != $blob) {
            $this->blobs->verifyBlobReference($blob);
        }
        if ($candidate->archive !== null && ! $this->members->verify($candidate)) {
            return false;
        }
        $ticket = $this->repository->claim($candidate, $policy);

        return $ticket !== null && $this->delete($ticket);
    }

    public function evictRepresentation(LedgerRow $candidate, int $hours = 0): bool
    {
        TransactionGuard::forbidActive('Document representation eviction');
        if (! Config::boolean('documents.retention.enabled') || ! Config::boolean('documents.retention.representations_enabled')) {
            throw new \LogicException('Document representation eviction is disabled.');
        }
        $signals = new RepresentationEstimateSignals;
        $this->blobs->verifyBlobReference(ArtifactRepository::reference($candidate), observe: $signals->observe(...));
        if (! $signals->allowsRemoval($candidate->bool('verified_publication'))) {
            return false;
        }
        $ticket = $this->evicted->claimRepresentation($candidate, $hours);

        return $ticket !== null && $this->delete($ticket);
    }

    private function delete(BlobDeletion $ticket): bool
    {
        $blob = $ticket->blob;
        $disk = GarbageCollectionDisk::for($blob->disk);
        // Нельзя повторно посылать DELETE по тому же ключу после возможного восстановления.
        if (! $disk->delete($blob->objectKey) || $disk->exists($blob->objectKey)) {
            throw new \RuntimeException('Document deletion was not confirmed.');
        }
        $this->repository->finish($ticket);

        return true;
    }
}
