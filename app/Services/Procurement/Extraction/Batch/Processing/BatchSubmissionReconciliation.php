<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchPolicy;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use DateTimeImmutable;
use JsonException;

final readonly class BatchSubmissionReconciliation
{
    public function __construct(
        private DirectBatchPolicy $policy,
        private DirectBatchRepository $batches,
        private DirectBatchTransport $transport,
        private AnalysisProviderConnections $connections,
        private ProcessTransaction $transactions,
        private BatchFailureTransitions $failures,
        private BatchRetrySchedule $timing,
        private BatchSubmissionResponse $responses,
    ) {}

    public function handleSubmitReconciling(DirectBatchRecord $batch): void
    {
        if ($batch->manifestHash === null || $batch->manifestHash === '') {
            $this->failures->markBatchAmbiguousUnknown($batch, 'reconcile_missing_manifest');

            return;
        }

        try {
            $context = PinnedLlmContext::restore($batch->contextJson);
            $apiKey = $this->connections->for($context)->credential();
        } catch (OperationDenied $denied) {
            $this->handleReconcileFailure($batch, null, DirectBatchError::reconcile($denied->getMessage())->value);

            return;
        }

        $maxPages = $this->policy->reconcileMaxPages;
        $skewSeconds = $this->policy->reconcileClockSkewSeconds;
        $submitStartedTs = $batch->submitStartedAt !== null
            ? (new DateTimeImmutable($batch->submitStartedAt))->getTimestamp()
            : (new DateTimeImmutable($batch->createdAt))->getTimestamp();

        /** @var array<string, array<string, mixed>> $matches */
        $matches = [];
        $cursor = null;

        for ($page = 0; $page < $maxPages; $page++) {
            try {
                $response = $batch->provider === 'openai'
                    ? $this->transport->listOpenAiBatches($batch->origin, $apiKey, 100, $cursor)
                    : $this->transport->listGeminiBatches($batch->origin, $batch->apiVersion, $apiKey, 100, $cursor);
            } catch (OutboundUnavailable) {
                $this->handleReconcileFailure($batch, null, 'reconcile_outbound_unavailable');

                return;
            } catch (OperationDenied $denied) {
                $this->handleReconcileFailure($batch, null, DirectBatchError::reconcile($denied->getMessage())->value);

                return;
            }

            if (! $response->successful()) {
                $this->handleReconcileFailure($batch, $response->status(), DirectBatchError::reconcile('http_'.$response->status())->value);

                return;
            }

            try {
                $decoded = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_json');

                return;
            }

            if (! is_array($decoded)) {
                $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_json');

                return;
            }

            if ($batch->provider === 'openai') {
                $entries = $decoded['data'] ?? null;
                if (! is_array($entries)) {
                    $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_openai_list');

                    return;
                }

                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $remoteId = $this->matchOpenAiListEntry($entry, $batch, $submitStartedTs, $skewSeconds);
                    if ($remoteId !== null) {
                        /** @var array<string, mixed> $entry */
                        $matches[$remoteId] = $entry;
                    }
                }

                if (($decoded['has_more'] ?? false) !== true) {
                    break;
                }
                $nextCursor = $decoded['last_id'] ?? null;
                if (! is_string($nextCursor) || $nextCursor === '' || $nextCursor === $cursor) {
                    break;
                }
                $cursor = $nextCursor;
            } else {
                $entries = $decoded['operations'] ?? ($decoded['batches'] ?? []);
                if (! is_array($entries)) {
                    $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_gemini_list');

                    return;
                }

                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $remoteId = $this->matchGeminiListEntry($entry, $batch, $submitStartedTs, $skewSeconds);
                    if ($remoteId !== null) {
                        /** @var array<string, mixed> $entry */
                        $matches[$remoteId] = $entry;
                    }
                }

                $nextToken = $decoded['nextPageToken'] ?? null;
                if (! is_string($nextToken) || $nextToken === '' || $nextToken === $cursor) {
                    break;
                }
                $cursor = $nextToken;
            }
        }

        if (count($matches) === 1) {
            foreach ($matches as $remoteJobId => $matchedEntry) {
                $remoteStatus = $batch->provider === 'openai'
                    ? (is_string($matchedEntry['status'] ?? null) && $matchedEntry['status'] !== '' ? $matchedEntry['status'] : 'validating')
                    : $this->responses->extractGeminiEntryState($matchedEntry);

                $nextPollAt = $this->timing->nextBackoffAt(0);
                $adopted = $this->transactions->run(function () use ($batch, $remoteJobId, $remoteStatus, $nextPollAt): bool {
                    $locked = $this->batches->lockBatch($batch->id);
                    if ($locked === null || $locked->revision !== $batch->revision || $locked->state !== DirectBatchState::SubmitReconciling) {
                        return false;
                    }
                    if ($this->batches->existsRemoteJobBinding($batch->provider, $batch->accountId, $remoteJobId)) {
                        return false;
                    }

                    $this->batches->markPollingLocked(
                        batchId: $batch->id,
                        remoteJobId: $remoteJobId,
                        remoteStatus: $remoteStatus,
                        nextPollAt: $nextPollAt,
                        expectedRevision: $locked->revision,
                        lastHttpStatus: 200,
                        pollAttempts: 0,
                    );

                    return true;
                });

                if (! $adopted) {
                    $this->handleReconcileFailure($batch, 200, 'reconcile_binding_conflict');
                }

                return;
            }
        }

        if (count($matches) > 1) {
            $this->failures->markBatchAmbiguousUnknown($batch, 'reconcile_multiple_matches');

            return;
        }

        $this->handleReconcileFailure($batch, 200, 'reconcile_not_found');
    }

    private function handleReconcileFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->timing->isPastReconcileDeadline($batch)) {
            $this->failures->markBatchAmbiguousUnknown(
                $batch,
                $errorCode === 'reconcile_not_found' ? 'reconcile_deadline_exceeded' : $errorCode,
                $httpStatus,
            );

            return;
        }

        $nextPollAt = $this->timing->nextBackoffAt($batch->reconcileAttempts);
        $this->transactions->run(function () use ($batch, $nextPollAt, $httpStatus, $errorCode): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state !== DirectBatchState::SubmitReconciling) {
                return;
            }
            $this->batches->markSubmitReconcilingLocked(
                batchId: $batch->id,
                nextPollAt: $nextPollAt,
                expectedRevision: $locked->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
            );
        });
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function matchOpenAiListEntry(array $entry, DirectBatchRecord $batch, int $submitStartedTs, int $skewSeconds): ?string
    {
        $remoteId = $entry['id'] ?? null;
        if (! is_string($remoteId) || preg_match('/^batch[A-Za-z0-9_-]{1,160}$/D', $remoteId) !== 1) {
            return null;
        }

        $metadata = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
        $manifest = $metadata['manifest'] ?? null;
        if (! is_string($manifest) || $manifest !== $batch->manifestHash) {
            return null;
        }

        $inputFileId = $entry['input_file_id'] ?? null;
        if (! is_string($inputFileId) || $inputFileId !== $batch->remoteInputFileId) {
            return null;
        }

        if (is_int($entry['created_at'] ?? null) && $entry['created_at'] < ($submitStartedTs - $skewSeconds)) {
            return null;
        }

        if ($this->batches->existsRemoteJobBinding($batch->provider, $batch->accountId, $remoteId)) {
            return null;
        }

        return $remoteId;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function matchGeminiListEntry(array $entry, DirectBatchRecord $batch, int $submitStartedTs, int $skewSeconds): ?string
    {
        $remoteId = $entry['name'] ?? null;
        if (! is_string($remoteId) || preg_match('~^batches/[A-Za-z0-9_-]{1,160}$~D', $remoteId) !== 1) {
            return null;
        }

        $metadata = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
        $rawDisplayName = $entry['displayName'] ?? ($metadata['displayName'] ?? null);
        $displayName = is_string($rawDisplayName) ? $rawDisplayName : '';
        if ($displayName !== $batch->manifestHash) {
            return null;
        }

        $entryModel = $entry['model'] ?? ($metadata['model'] ?? null);
        if (is_string($entryModel) && $entryModel !== ''
            && $entryModel !== $batch->model
            && $entryModel !== 'models/'.$batch->model) {
            return null;
        }

        $rawCreateTime = $entry['createTime'] ?? ($metadata['createTime'] ?? null);
        if (is_string($rawCreateTime) && $rawCreateTime !== '') {
            $parsedTs = strtotime($rawCreateTime);
            if ($parsedTs !== false && $parsedTs < ($submitStartedTs - $skewSeconds)) {
                return null;
            }
        }

        if ($this->batches->existsRemoteJobBinding($batch->provider, $batch->accountId, $remoteId)) {
            return null;
        }

        return $remoteId;
    }
}
