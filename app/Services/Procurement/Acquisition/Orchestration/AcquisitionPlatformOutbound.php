<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Orchestration;

use App\Dto\Procurement\Acquisition\Fetch\FetchItemRejected;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Diagnostics\ResponseAssessment;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Platform\Contracts\DesktopListingTransport;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;

/** Normal physical attempts belong to Process; only an explicit canary has a probe owner. */
final class AcquisitionPlatformOutbound implements PlatformOutbound
{
    /** @var array<string,TransportSucceeded> Текстовые ответы текущего вызова до оценки адаптером. */
    private array $responses = [];

    public function __construct(private CallerOutbound $executor, private CallerGate $gate,
        private UrlPolicy $urls, private TransferBudget $budget, private ExecutionContext|OutboundExecutionContext $work,
        private ExecutionContext|OutboundExecutionContext $owner, private AcquisitionArtifacts $artifacts) {}

    public function execute(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context,
        HttpRequestPayload $payload = new HttpRequestPayload): TransportOutcome
    {
        if ($context !== $this->work || $plan->adapterClaim !== null) {
            throw new \LogicException('Acquisition cannot replace its execution owner.');
        }
        $context->tick();
        $claim = $this->owner->adapterClaim() ?? throw new \LogicException('Missing adapter admission.');
        $traffic = $context instanceof OutboundExecutionContext
            ? TrafficClass::Diagnostic : $plan->trafficClass;
        $bound = new OutboundRequestPlan($plan->physicalRequestId, $plan->targetId, $plan->method, $plan->url,
            $plan->profile, $traffic, $plan->idempotency, $plan->bodyHash, $plan->sendLimit, $claim);
        $result = $this->executor->execute($bound, $this->owner, $this->gate, $this->urls, $this->budget, $payload);
        $this->artifacts->capture($result, $plan->trafficClass);
        if ($result instanceof TransportSucceeded) {
            $this->remember($result);
        }

        return $result;
    }

    private function remember(TransportSucceeded $result): void
    {
        $this->owner->recordSuccessfulRequest($result->physicalRequestId ?? throw new \LogicException('Missing physical receipt.'));
        if ($result->response->body instanceof DecodedTextBody) {
            $this->responses[hash('sha256', $result->response->body->utf8)] = $result;
        }
    }

    public function desktopListingTransport(DesktopListingTransport $inner): DesktopListingTransport
    {
        return new readonly class($inner, $this->work, $this->remember(...)) implements DesktopListingTransport
        {
            /** @param \Closure(TransportSucceeded): void $remember */
            public function __construct(
                private DesktopListingTransport $inner,
                private ExecutionContext|OutboundExecutionContext $work,
                private \Closure $remember,
            ) {}

            public function fetch(
                OutboundRequestPlan $plan,
                ExecutionContext $context,
                string $platformCode,
                string $routeProfileKey,
                ?string $refererUrl = null,
                ?string $expectedFilename = null,
                bool $allowDirect = false,
                int $pollDeferSeconds = 30,
                int $maxAttempts = 3,
                string $taskKind = TaskKind::ListingCsv->value,
                bool $allowHtml = false,
                ?string $expectedFormat = null,
                ?string $readingKey = null,
                array $readingContext = [],
            ): TransportOutcome {
                if ($context !== $this->work) {
                    throw new \LogicException('Acquisition cannot replace its execution owner.');
                }
                $context->tick();
                $result = $this->inner->fetch(
                    plan: $plan,
                    context: $context,
                    platformCode: $platformCode,
                    routeProfileKey: $routeProfileKey,
                    refererUrl: $refererUrl,
                    expectedFilename: $expectedFilename,
                    allowDirect: $allowDirect,
                    pollDeferSeconds: $pollDeferSeconds,
                    maxAttempts: $maxAttempts,
                    taskKind: $taskKind,
                    allowHtml: $allowHtml,
                    expectedFormat: $expectedFormat,
                    readingKey: $readingKey,
                    readingContext: $readingContext,
                );
                if ($result instanceof TransportSucceeded) {
                    ($this->remember)($result);
                }

                return $result;
            }

            public function hasActiveTaskForUrl(ExecutionContext $context, string $taskKind, string $sourceUrl): bool
            {
                if ($context !== $this->work) {
                    throw new \LogicException('Acquisition cannot replace its execution owner.');
                }

                return $this->inner->hasActiveTaskForUrl($context, $taskKind, $sourceUrl);
            }

            public function reject(ProcessUuid $taskId, string $errorCode, string $detail): void
            {
                $this->inner->reject($taskId, $errorCode, $detail);
            }

            public function consume(ProcessUuid $taskId): void
            {
                $this->inner->consume($taskId);
            }
        };
    }

    public function rejection(FetchItemRejected $rejection): FetchItemRejected
    {
        if ($rejection->assessment->artifact !== null) {
            return $rejection;
        }
        $assessment = $rejection->assessment;
        $artifact = $rejection->inputEvidence === null
            ? $this->rejectedResponse($assessment)
            : $this->artifacts->rejectedInput($rejection->inputEvidence);

        return new FetchItemRejected($rejection->reason,
            new ResponseAssessment($assessment->completeness, $assessment->reason,
                $assessment->bodyHash, $assessment->confidence, $artifact, $assessment->failureScope));
    }

    private function rejectedResponse(ResponseAssessment $assessment): ArtifactRef
    {
        $response = $this->responses[$assessment->bodyHash->hex] ?? throw new \LogicException('Assessment lacks a physical response.');
        $body = $response->response->body;
        if (! $body instanceof DecodedTextBody) {
            throw new \LogicException('Item assessment requires bounded text.');
        }

        return $this->artifacts->rejected($response->physicalRequestId ?? throw new \LogicException('Missing physical identity.'), $body);
    }
}
