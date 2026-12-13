<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Dto\Procurement\Document\Storage\RepresentationRetentionCandidate;
use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Support\Database\TransactionGuard;
use Illuminate\Support\Facades\Config;

final readonly class DocumentRepresentationEviction
{
    public function __construct(private BlobStore $blobs, private RepresentationRetentionRepository $repository) {}

    public function retire(RepresentationRetentionCandidate $candidate, int $days): bool
    {
        TransactionGuard::forbidActive('Document representation retirement');
        if (! Config::boolean('documents.retention.representations_enabled') || $days !== Config::integer('documents.retention.representation_days')) {
            throw new \LogicException('Очистка представлений выключена или срок изменился.');
        }

        $this->blobs->verifyBlobReference($candidate->replacement);

        return $this->repository->retireVerified($candidate, $days);
    }
}
