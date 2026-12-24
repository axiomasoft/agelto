<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Container\Container;

final readonly class AgentHubAttemptEvents
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private AgentHubWireCodec $codec,
        private ?AnalysisAttemptJournal $journal,
    ) {}

    public function journal(): AnalysisAttemptJournal
    {
        if ($this->journal !== null) {
            return $this->journal;
        }

        $container = Container::getInstance();

        return $container->bound(AnalysisAttemptJournal::class) || class_exists(AnalysisAttemptJournal::class)
            ? $container->make(AnalysisAttemptJournal::class)
            : new AnalysisAttemptJournal;
    }

    /** @return array{model: string, effort: ?string, provider: string} */
    public static function extractContextMeta(PinnedLlmContext $context): array
    {
        $effort = is_string($context->thinking['effort'] ?? null) && trim($context->thinking['effort']) !== ''
            ? trim($context->thinking['effort'])
            : null;
        $remoteProvider = is_string($context->options['remote_provider'] ?? null) && trim($context->options['remote_provider']) !== ''
            ? trim($context->options['remote_provider'])
            : null;
        $provider = $remoteProvider !== null && $remoteProvider !== $context->provider
            ? $context->provider.'/'.$remoteProvider
            : $context->provider;

        return [
            'model' => $context->model,
            'effort' => $effort,
            'provider' => $provider,
        ];
    }

    /**
     * @return array{
     *   remote_job_id: ?string,
     *   model: string,
     *   effort: ?string,
     *   provider: string,
     *   started_at: ?string,
     *   finished_at: string,
     *   error_code: ?string,
     *   error_summary: ?string,
     * }
     */
    public function extractReceiptMeta(ProviderCall $call, VerifiedReceipt $receipt, ?int $httpStatus = null, ?string $rawBody = null): array
    {
        $contextMeta = self::extractContextMeta($call->context);
        $jobId = null;
        $model = $contextMeta['model'];
        $effort = $contextMeta['effort'];
        $provider = $contextMeta['provider'];
        $startedAt = null;
        $finishedAt = gmdate('c');
        $errorCode = null;
        $errorSummary = null;

        try {
            $remote = $this->codec->remoteReceipt($receipt);
            if (is_string($remote['job_id'] ?? null) && $remote['job_id'] !== '') {
                $jobId = $remote['job_id'];
            }
            if (is_string($remote['reported_model'] ?? null) && trim($remote['reported_model']) !== '') {
                $model = trim($remote['reported_model']);
            } elseif (is_string($remote['requested_model'] ?? null) && trim($remote['requested_model']) !== '') {
                $model = trim($remote['requested_model']);
            }
            if (is_string($remote['requested_effort'] ?? null) && trim($remote['requested_effort']) !== '') {
                $effort = trim($remote['requested_effort']);
            }
            if (is_string($remote['provider'] ?? null) && trim($remote['provider']) !== '') {
                $remoteProv = trim($remote['provider']);
                $provider = $remoteProv !== $call->context->provider ? $call->context->provider.'/'.$remoteProv : $call->context->provider;
            }
            if (is_string($remote['created_at'] ?? null) && trim($remote['created_at']) !== '') {
                $startedAt = trim($remote['created_at']);
            }
            if (is_string($remote['finished_at'] ?? null) && trim($remote['finished_at']) !== '') {
                $finishedAt = trim($remote['finished_at']);
            }

            $attempts = is_array($remote['attempts'] ?? null) ? $remote['attempts'] : [];
            $lastKey = array_key_last($attempts);
            $lastAttempt = $lastKey !== null ? ($attempts[$lastKey] ?? null) : null;

            $attemptCode = is_array($lastAttempt) && is_string($lastAttempt['error_code'] ?? null) && trim($lastAttempt['error_code']) !== ''
                ? trim($lastAttempt['error_code'])
                : null;
            $remoteCode = is_string($remote['error_code'] ?? null) && trim($remote['error_code']) !== ''
                ? trim($remote['error_code'])
                : null;
            $errorCode = $attemptCode ?? $remoteCode;

            $attemptMsg = is_array($lastAttempt) && is_string($lastAttempt['error'] ?? null) && trim($lastAttempt['error']) !== ''
                ? trim($lastAttempt['error'])
                : null;
            $remoteMsg = is_string($remote['error'] ?? null) && trim($remote['error']) !== ''
                ? trim($remote['error'])
                : null;
            $errorSummary = $attemptMsg ?? $remoteMsg;

            if ($errorSummary === null && $errorCode !== null) {
                $statusText = is_string($remote['status'] ?? null) ? $remote['status'] : 'FAILED';
                $attemptHttp = is_array($lastAttempt) && is_int($lastAttempt['http_status'] ?? null)
                    ? ' http='.$lastAttempt['http_status']
                    : '';
                $errorSummary = 'AgentHub '.$statusText.': '.$errorCode.$attemptHttp;
            }
        } catch (\Throwable) {
            $bodyText = $rawBody ?? $receipt->body;
            $decoded = json_decode($bodyText, true);
            if (is_array($decoded)) {
                if (is_string($decoded['error_code'] ?? null) && trim($decoded['error_code']) !== '') {
                    $errorCode = trim($decoded['error_code']);
                } elseif (is_array($decoded['error'] ?? null) && is_string($decoded['error']['code'] ?? null) && trim($decoded['error']['code']) !== '') {
                    $errorCode = trim($decoded['error']['code']);
                }
                if (is_string($decoded['message'] ?? null) && trim($decoded['message']) !== '') {
                    $errorSummary = trim($decoded['message']);
                } elseif (is_array($decoded['error'] ?? null) && is_string($decoded['error']['message'] ?? null) && trim($decoded['error']['message']) !== '') {
                    $errorSummary = trim($decoded['error']['message']);
                } elseif (is_string($decoded['detail'] ?? null) && trim($decoded['detail']) !== '') {
                    $errorSummary = trim($decoded['detail']);
                }
            }
            $effectiveStatus = $httpStatus ?? $receipt->status;
            if ($errorCode === null && $effectiveStatus !== 200) {
                $errorCode = match ($effectiveStatus) {
                    422 => 'ingest_invalid_input',
                    429 => 'rate_limit',
                    402 => 'provider_budget',
                    default => 'http_'.$effectiveStatus,
                };
            }
            if ($errorSummary === null && $effectiveStatus !== 200) {
                $errorSummary = 'AgentHub HTTP '.$effectiveStatus.' ('.$errorCode.')';
            }
        }

        return [
            'remote_job_id' => $jobId,
            'model' => $model,
            'effort' => $effort,
            'provider' => $provider,
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'error_code' => $errorCode,
            'error_summary' => $errorSummary,
        ];
    }

    public function recordContextEvent(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        PinnedLlmContext $llmContext,
        string $outcome,
        ?string $purpose = null,
        ?string $physicalCallId = null,
        ?string $remoteJobId = null,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $lease = $execution->lease();
        $meta = self::extractContextMeta($llmContext);
        $this->journal()->recordSafely(
            analysisRunId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            outcome: $outcome,
            stage: $lease->stage->value,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            remoteJobId: $remoteJobId,
            model: $meta['model'],
            effort: $meta['effort'],
            provider: $meta['provider'],
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            errorCode: $errorCode,
            errorSummary: $errorSummary,
            nextAction: $nextAction,
            failoverHop: $failoverHop,
            event: $event,
        );
    }

    /**
     * @param  array{
     *   remote_job_id: ?string,
     *   model: string,
     *   effort: ?string,
     *   provider: string,
     *   started_at: ?string,
     *   finished_at: string,
     *   error_code: ?string,
     *   error_summary: ?string,
     * }  $meta
     */
    public function recordReceiptEvent(
        string $runId,
        string $workId,
        string $attemptId,
        ?string $stage,
        ?string $purpose,
        string $physicalCallId,
        array $meta,
        string $outcome,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $this->journal()->recordSafely(
            analysisRunId: $runId,
            workId: $workId,
            attemptId: $attemptId,
            outcome: $outcome,
            stage: $stage,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            remoteJobId: $meta['remote_job_id'],
            model: $meta['model'],
            effort: $meta['effort'],
            provider: $meta['provider'],
            startedAt: $meta['started_at'],
            finishedAt: $meta['finished_at'],
            errorCode: $errorCode ?? $meta['error_code'],
            errorSummary: $errorSummary ?? $meta['error_summary'],
            nextAction: $nextAction,
            failoverHop: $failoverHop,
            event: $event,
        );
    }

    public function recordRecoveryTtlExpired(ProviderCall $call, string $physical, ?string $remoteJobId): void
    {
        $link = $this->mapping->findPhysical($physical);
        if ($link === null || $link->attemptId === null) {
            return;
        }
        $meta = self::extractContextMeta($call->context);
        $this->journal()->recordSafely(
            analysisRunId: $link->analysisRunId->value,
            workId: $link->workId->value->value,
            attemptId: $link->attemptId->value,
            outcome: AnalysisAttemptOutcome::Unknown->value,
            purpose: self::callPurpose($call),
            physicalCallId: $physical,
            remoteJobId: $remoteJobId,
            model: $meta['model'],
            effort: $meta['effort'],
            provider: $meta['provider'],
            finishedAt: gmdate('c'),
            errorCode: 'recovery_ttl_expired',
            errorSummary: 'AgentHub financial recovery TTL expired',
            event: AnalysisAttemptEvent::RecoveryTtlExpired->value,
        );
    }

    public function recordRecoveredReceipt(ProviderCall $call, VerifiedReceipt $receipt): void
    {
        $link = $this->mapping->findPhysical($call->authorization->physicalCallId);
        if ($link === null || $link->attemptId === null) {
            return;
        }
        $meta = $this->extractReceiptMeta($call, $receipt);
        $outcome = match ($receipt->assessment->outcome) {
            ReceiptOutcome::Success => 'completed',
            ReceiptOutcome::BilledError => 'failed',
            ReceiptOutcome::NonbillableRetry => 'deferred',
            default => 'unknown',
        };
        $this->recordReceiptEvent(
            runId: $link->analysisRunId->value,
            workId: $link->workId->value->value,
            attemptId: $link->attemptId->value,
            stage: null,
            purpose: self::callPurpose($call),
            physicalCallId: $call->authorization->physicalCallId,
            meta: $meta,
            outcome: $outcome,
            event: AnalysisAttemptEvent::RecoveryReceiptCaptured->value,
        );
    }

    public static function callPurpose(ProviderCall $call): string
    {
        return $call->purpose->value;
    }
}
