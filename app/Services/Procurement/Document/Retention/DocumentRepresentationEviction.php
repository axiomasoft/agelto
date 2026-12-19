<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Dto\Procurement\Document\Storage\RepresentationRetentionCandidate;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Support\Database\TransactionGuard;
use Illuminate\Support\Facades\Config;

final readonly class DocumentRepresentationEviction
{
    public function __construct(private BlobStore $blobs, private RepresentationRetentionRepository $repository, private CleanupPolicyRepository $policies) {}

    public function retire(RepresentationRetentionCandidate $candidate, int $days): bool
    {
        TransactionGuard::forbidActive('Document representation retirement');
        $policy = $this->policies->get(CleanupHandlerKey::DocumentsRepresentations);
        if (! Config::boolean('documents.retention.representations_enabled') || ! $policy->active() || $days !== max(1, (int) ceil($policy->hours() / 24))) {
            throw new \LogicException('Очистка представлений выключена или срок изменился.');
        }

        $this->blobs->verifyBlobReference($candidate->replacement);

        return $this->repository->retireVerified($candidate, $days);
    }
}
