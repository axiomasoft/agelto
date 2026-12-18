<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Repositories\Procurement\Document\EvictedDocumentRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Support\Facades\Config;

final readonly class NonEstimateRepresentations implements CleanupHandler
{
    public function __construct(private EvictedDocumentRepository $repository, private DocumentBlobEviction $eviction) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $apply = ! $context->dryRun;
        if ($apply && (! Config::boolean('documents.retention.enabled') || ! Config::boolean('documents.retention.representations_enabled'))) {
            return new CleanupResult(reason: 'storage_disabled');
        }
        $limit = min(100, $context->limit);
        $cursor = RetentionCursor::evictedRepresentations();
        $rows = $this->repository->representations($limit, $cursor->position(), hours: $context->ttlHours);
        $failed = $evicted = $eligible = $bytes = 0;
        foreach ($rows as $id => $row) {
            if ($row === null) {
                continue;
            }
            $eligible++;
            $bytes += $row->int('size_bytes');
            if ($apply) {
                try {
                    $evicted += (int) $this->eviction->evictRepresentation($row, $context->ttlHours);
                } catch (\Throwable) {
                    $failed++;
                }
            }
        }
        if ($apply && $rows !== []) {
            $cursor->advance(array_key_last($rows));
        }

        return new CleanupResult($eligible, $evicted, failed: $failed, bytes: $bytes);
    }
}
