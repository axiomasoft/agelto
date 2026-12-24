<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseBody;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Llm\ProviderRequestState;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentRead;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubRequestHash;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\StandaloneOutboundRunner;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Spatie\LaravelData\Data;

/**
 * Единый standalone-исполнитель структурированных LLM-вызовов для Golden Eval и PromptCritic:
 * связывает SmartTargetResolver -> RequestLedger -> StandaloneOutboundRunner (Proxyma) -> ReceiptStore.
 */
final readonly class StandaloneLlmCallRunner
{
    private const int MAX_AGENTHUB_RECEIPT_BYTES = 1_048_576;

    public function __construct(
        private AnalysisProviderConnections $connections,
        private SourceCatalogRepository $targets,
        private FinancialReservationRepository $finance,
        private RequestLedger $ledger,
        private RequestRepository $requests,
        private StructuredCallExecutor $executor,
        private ProviderSchemaCompiler $schemaCompiler,
        private ProcessTransaction $transactions,
        private StandaloneOutboundRunner $outboundRunner,
        private CallerOutbound $callerOutbound,
        private ProfileResolver $profileResolver,
        private OutboundPolicy $outboundPolicy,
        private ?AsyncOperationRepository $asyncOperations = null,
        private ?AgeltoAgentHubClient $agentHubJobClient = null,
        private ?AgentHubWireCodec $agentHubCodec = null,
        private ?ReceiptStore $receiptStore = null,
        private EvaluationRepository $evaluation = new EvaluationRepository,
    ) {}

    /**
     * @template T of Data
     *
     * @param  StructuredTask<T>  $task
     * @param  array{filename: string, disk: string, path: string, size_bytes: int, sha256: string}|null  $attachment
     * @return array{
     *     decoded: GenerationResponse,
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     latency_ms: int,
     * }
     */
    public function execute(
        PinnedLlmContext $pinnedContext,
        ?PricingSnapshot $resolvedPricing,
        StructuredTask $task,
        string $rulesHash,
        string $userContent,
        string $correlationId,
        string $replayIntentId,
        ?int $documentVersionId = null,
        ?array $attachment = null,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('StandaloneLlmCallRunner cannot run inside an active transaction.');
        }

        $startedNs = hrtime(true);
        $connection = $this->connections->for($pinnedContext);
        $targetRow = $this->targets->targetForCall(
            platformId: null,
            providerKey: $connection->context->provider,
            capability: 'provider',
            origin: CanonicalOrigin::fromUrl($connection->origin)->value(),
        ) ?? throw new OperationDenied(OperationDenialCode::ProviderTargetMissing->value);

        $periodId = $connection->periodId !== ''
            ? $connection->periodId
            : $this->finance->currentPeriod($connection->context->account, $connection->pricing->currency);

        $resolvedReplayId = Str::isUuid($replayIntentId)
            ? strtolower($replayIntentId)
            : Uuid::uuid5(Uuid::NAMESPACE_URL, $replayIntentId)->toString();

        $attachmentFingerprint = $attachment !== null ? ':attachment:'.$attachment['sha256'] : '';
        $inputHash = ContentHash::of($correlationId.':'.$rulesHash.':'.hash('sha256', $userContent).$attachmentFingerprint);

        // For AgentHub (especially metered_api), always bind the validated AgentHubPricing cap from connection->pricing.
        $effectivePricing = $connection->context->provider === BuiltinProvider::AgentHub->value
            ? $connection->pricing
            : ($resolvedPricing ?? $connection->pricing);

        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $rulesHash,
                inputHash: $inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: $resolvedReplayId,
            ),
            context: $connection->context,
            pricing: $effectivePricing,
            consumerCorrelationId: $correlationId,
            generation: new ProviderGenerationInput(
                system: $task->prompt,
                user: $userContent,
                schema: $this->schemaCompiler->compile($task->schema),
                purpose: $task->purpose,
            ),
            spendScopeKey: $documentVersionId !== null ? DocumentSpendScope::forVersion($documentVersionId)->value : null,
        );

        // Select configured provider route profile BEFORE authorizing or claiming financial send.
        $routes = $this->profileResolver->profile(provider: true);

        $isAgentHub = $connection->context->provider === BuiltinProvider::AgentHub->value;
        $hub = null;
        if ($isAgentHub) {
            $connectionId = $connection->context->options['connection_id'] ?? null;
            if (! is_string($connectionId) || $connectionId === '') {
                throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);
            }
            $hub = AgeltoAgentHubConnection::configured($connectionId);
            if (($connection->context->options['input_mode'] ?? null) === AnalysisInputMode::AttachedDocumentDialogue->value && $attachment === null) {
                throw new OperationDenied(OperationDenialCode::EvalAttachedSourceMissing->value);
            }
        } elseif ($attachment !== null) {
            throw new OperationDenied('eval_unsupported_attachment_provider');
        }

        $asyncOps = $this->asyncRepo();

        // Check for an existing logical request BEFORE uploading attachments or authorizing a new send.
        $existingResult = $this->tryResumeExistingLogicalRequest(
            plan: $plan,
            hub: $hub,
            targetId: new ProcessUuid($targetRow->string('id')),
            routes: $routes,
            urlPolicy: $connection->urlPolicy,
            asyncOps: $asyncOps,
            startedNs: $startedNs,
            attached: $attachment !== null,
        );
        if ($existingResult !== null) {
            return $existingResult;
        }

        (new SafeLlmSettings)->assertSpendEnabled($plan->pricing->upperBound);
        $fileId = null;
        $agentHubRequestHash = null;
        if ($hub !== null) {
            $attachmentsMeta = [];
            if ($attachment !== null) {
                $fileId = $this->uploadAgentHubAttachment(
                    hub: $hub,
                    targetId: new ProcessUuid($targetRow->string('id')),
                    routes: $routes,
                    urlPolicy: $connection->urlPolicy,
                    attachment: $attachment,
                );
                $attachmentsMeta = [[$attachment['filename'], $attachment['size_bytes'], $attachment['sha256']]];
            }
            $schemaDef = $plan->generation?->schema->definition ?? [];
            $wire = $this->codec()->compile(
                plan: $plan,
                origin: $connection->origin,
                system: $task->prompt->content,
                user: $userContent,
                schema: (object) $schemaDef,
                fileId: $fileId,
            );
            $agentHubRequestHash = $this->codec()->requestHash($wire, $attachmentsMeta);
        } else {
            $wire = $this->executor->compileGeneration($plan, $connection->origin);
        }

        $safeUrl = new SafeUrl($wire->endpoint);
        if (! $connection->urlPolicy->allows($safeUrl)) {
            throw new OperationDenied('eval_url_policy_rejected');
        }

        $operation = DB::transaction(function () use ($plan, $periodId, $wire, $hub, $agentHubRequestHash, $fileId, $asyncOps) {
            $authorized = $this->ledger->authorize(
                plan: $plan,
                attempt: (string) Str::uuid(),
                generation: 1,
                periodId: $periodId,
                ids: new ProviderOperationIds(
                    logicalRequestId: (string) Str::uuid(),
                    physicalCallId: (string) Str::uuid(),
                    receiptId: (string) Str::uuid(),
                    reservationId: (string) Str::uuid(),
                    authorizationToken: (string) Str::uuid(),
                ),
                wire: $wire,
            );

            if ($hub !== null) {
                $asyncOps->create($authorized->physicalCallId, $hub->id, (string) $agentHubRequestHash, $fileId, $hub->maxWait);
            }

            return $authorized;
        });

        $claimed = $this->transactions->run(function () use ($operation, $wire): bool {
            $lockedAccount = null;
            $call = $this->requests->lock(expected: $this->requests->get($operation->physicalCallId), lockedAccount: $lockedAccount);
            if ($call->authorization != $operation || $call->wireFingerprint !== $wire->fingerprint || $call->claimed || $call->requestState !== ProviderRequestState::Sending->value) {
                return false;
            }
            $this->finance->assertSendEligible(account: $lockedAccount, newExposure: $call->upperBound, alreadyReserved: true);

            return $this->requests->claimFinancialLocked($operation, $wire->fingerprint);
        });

        if (! $claimed) {
            $this->transactions->run(fn () => $this->requests->interruptLocked($this->requests->get($operation->physicalCallId)));
            throw new OperationDenied('eval_financial_claim_rejected');
        }

        $targetId = new ProcessUuid($targetRow->string('id'));
        $headers = $wire->preparedHeaders($connection->credential(), $operation->physicalCallId);
        $payload = new HttpRequestPayload(
            headers: $headers,
            body: in_array($wire->method, ['GET', 'HEAD'], true) ? null : $wire->body,
        );
        $deadlineSeconds = min($this->outboundPolicy->standaloneMaxDeadlineSeconds, max(60, $connection->profile->totalSeconds + 45));

        $outcome = $this->outboundRunner->run(
            callerCode: OutboundCallerCode::EvalStandalone->value,
            platformId: null,
            controlScopeKeys: [ScopeKind::System->value, ControlScopeKey::provider($connection->context->provider)->value],
            deadlineSeconds: $deadlineSeconds,
            policyHash: ContentHash::of($wire->fingerprint),
            call: function (OutboundExecutionContext $context) use ($operation, $targetId, $wire, $safeUrl, $connection, $payload, $routes): TransportOutcome {
                $outboundPlan = new OutboundRequestPlan(
                    physicalRequestId: new ProcessUuid($operation->physicalCallId),
                    targetId: $targetId,
                    method: $wire->method,
                    url: $safeUrl,
                    profile: $connection->profile,
                    trafficClass: TrafficClass::Provider,
                    idempotency: $wire->method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
                    bodyHash: $wire->method === 'GET' ? null : new ContentHash($wire->bodyHash),
                    sendLimit: 1,
                );

                return $this->callerOutbound->execute(
                    $outboundPlan,
                    $context,
                    app()->makeWith(CallerGate::class, ['routes' => $this->profileResolver->outboundRoutes($routes)]),
                    $connection->urlPolicy,
                    new TransferBudget($connection->profile->maxEntityBytes, $connection->profile->maxEntityBytes),
                    $payload,
                );
            },
            providerKey: new ProviderKey($connection->context->provider),
        );

        if (! $outcome instanceof TransportSucceeded) {
            $this->transactions->run(fn () => $this->requests->interruptLocked($this->requests->get($operation->physicalCallId)));
            $reason = property_exists($outcome, 'reason') && $outcome->reason instanceof \BackedEnum
                ? $outcome->reason->value
                : $outcome::class;
            throw new OperationDenied('eval_outbound_transport_failed:'.$reason);
        }

        $bodyBytes = $this->readBoundedResponseBody(
            body: $outcome->response->body,
            maxBytes: $connection->profile->maxEntityBytes,
            physicalCallId: $operation->physicalCallId,
        );

        if ($hub !== null) {
            $receipt = $this->captureAgentHubResponse(
                hub: $hub,
                targetId: $targetId,
                routes: $routes,
                urlPolicy: $connection->urlPolicy,
                physicalCallId: $operation->physicalCallId,
                requestHash: (string) $agentHubRequestHash,
                status: $outcome->response->status,
                bodyBytes: $bodyBytes,
                headers: $outcome->response->headers,
            );
        } else {
            $receipt = $this->ledger->capture(
                $this->requests->get($operation->physicalCallId),
                $outcome->response->status,
                $bodyBytes,
                $outcome->response->headers,
            );
        }

        if ($receipt->assessment->outcome !== ReceiptOutcome::Success) {
            $call = $this->requests->get($operation->physicalCallId);
            throw new OperationDenied("eval_provider_failed: {$call->outcome}");
        }

        return $this->buildExecutionResult($receipt, $operation->reservationId, $startedNs, $attachment !== null);
    }

    /**
     * @return array{
     *     decoded: GenerationResponse,
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     latency_ms: int,
     * }|null
     */
    private function tryResumeExistingLogicalRequest(
        ProviderOperationPlan $plan,
        ?AgeltoAgentHubConnection $hub,
        ProcessUuid $targetId,
        ProfileBindings $routes,
        UrlPolicy $urlPolicy,
        AsyncOperationRepository $asyncOps,
        int|float $startedNs,
        bool $attached,
    ): ?array {
        $existingRequest = $this->evaluation->logicalRequest($plan->identity->logicalKey);
        if ($existingRequest === null) {
            return null;
        }

        if ($existingRequest->string('consumer_correlation_id') !== $plan->consumerCorrelationId) {
            throw new OperationDenied('consumer_correlation_conflict');
        }
        if ($existingRequest->string('context_json') !== $plan->context->json
            && PinnedLlmContext::restore($existingRequest->string('context_json')) != $plan->context) {
            throw new OperationDenied('pinned_context_conflict');
        }

        $priorCallRow = $this->evaluation->latestCall($existingRequest->string('logical_request_id'));
        if ($priorCallRow === null) {
            return null;
        }

        $existingCall = $this->requests->get($priorCallRow->string('physical_call_id'));

        if ($existingCall->receiptHash !== null) {
            if ($existingCall->recordedAssessment?->outcome === ReceiptOutcome::Success) {
                $receipt = $this->receiptStore()->inspect($existingCall);
                if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
                    throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
                }

                return $this->buildExecutionResult($receipt, $existingCall->authorization->reservationId, $startedNs, $attached);
            }

            if ($existingCall->recordedAssessment?->outcome === ReceiptOutcome::BilledError) {
                throw new OperationDenied("eval_provider_failed: {$existingCall->outcome}");
            }
        }

        if ($existingCall->claimed && $existingCall->receiptHash === null) {
            if ($hub === null) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }

            $existingAsync = $asyncOps->get($existingCall->authorization->physicalCallId);
            if ($existingAsync === null) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }

            $receipt = $this->pollAndCaptureAgentHubOperation(
                hub: $hub,
                targetId: $targetId,
                routes: $routes,
                urlPolicy: $urlPolicy,
                call: $existingCall,
                operation: $existingAsync,
                requestHash: $existingAsync->string('request_hash'),
            );

            if ($receipt->assessment->outcome !== ReceiptOutcome::Success) {
                $refreshed = $this->requests->get($existingCall->authorization->physicalCallId);
                throw new OperationDenied("eval_provider_failed: {$refreshed->outcome}");
            }

            return $this->buildExecutionResult($receipt, $existingCall->authorization->reservationId, $startedNs, $attached);
        }

        if ($existingRequest->string('state') === ProviderRequestState::Completed->value) {
            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
        }

        if (! $existingCall->claimed && in_array($existingCall->requestState, [ProviderRequestState::Sending->value, ProviderRequestState::Unknown->value], true)) {
            $this->transactions->run(
                fn () => $this->requests->interruptLocked($this->requests->get($existingCall->authorization->physicalCallId)),
            );
        }

        return null;
    }

    /**
     * @param  array{filename: string, disk: string, path: string, size_bytes: int, sha256: string}  $attachment
     */
    private function uploadAgentHubAttachment(
        AgeltoAgentHubConnection $hub,
        ProcessUuid $targetId,
        ProfileBindings $routes,
        UrlPolicy $urlPolicy,
        array $attachment,
    ): string {
        if ($attachment['size_bytes'] > $hub->maxUploadBytes) {
            throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
        }

        $stream = Storage::disk($attachment['disk'])->readStream($attachment['path']);
        if (! is_resource($stream)) {
            throw new OperationDenied(OperationDenialCode::EvalAttachedSourceMissing->value);
        }

        $exchange = fn (
            string $method,
            string $path,
            mixed $body = null,
            ?string $contentType = null,
            ?string $bodySha256 = null,
            ?int $bodyLength = null,
        ): Response => $this->executeAgentHubRead(
            hub: $hub,
            targetId: $targetId,
            routes: $routes,
            urlPolicy: $urlPolicy,
            physicalCallId: null,
            method: $method,
            path: $path,
            body: $body,
            contentType: $contentType,
            bodySha256: $bodySha256,
            bodyLength: $bodyLength,
            callerCode: OutboundCallerCode::EvalAgentHubUpload->value,
            trafficClass: TrafficClass::Provider,
        );

        try {
            return $this->jobClient()->uploadFileStream(
                $exchange,
                $attachment['filename'],
                $stream,
                $attachment['size_bytes'],
                $attachment['sha256'],
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array{
     *     decoded: GenerationResponse,
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     latency_ms: int,
     * }
     */
    private function buildExecutionResult(VerifiedReceipt $receipt, string $reservationId, int|float $startedNs, bool $attached): array
    {
        if ($attached && AgentHubDocumentRead::required($receipt->call->context)) {
            $operation = $this->asyncRepo()->get($receipt->call->authorization->physicalCallId);
            $remote = $this->codec()->remoteReceipt($receipt);
            $reason = AgentHubDocumentRead::rejectionFromReceipt($operation?->nullableString('remote_file_id'), $remote);
            if ($reason !== null) {
                throw new OperationDenied('ungrounded_response:'.$reason);
            }
        }
        $decoded = $this->executor->decodeGeneration($receipt);
        $usage = $receipt->assessment->usage;
        $promptTokens = $usage !== null ? ($usage->uncachedInput + $usage->cachedInput) : 0;
        $completionTokens = $usage !== null ? ($usage->output + $usage->thinking) : 0;
        $settledUsd = $this->evaluation->settledAmount($reservationId);
        $costMicros = is_string($settledUsd) && is_numeric($settledUsd)
            ? (int) bcround(bcmul($settledUsd, '1000000', 4), 0, \RoundingMode::HalfAwayFromZero)
            : 0;
        $elapsedNs = max(0, (int) (hrtime(true) - $startedNs));
        $latencyMs = intdiv($elapsedNs, 1_000_000);

        return [
            'decoded' => $decoded,
            'cost_micros' => $costMicros,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'latency_ms' => $latencyMs,
        ];
    }

    private function readBoundedResponseBody(ResponseBody $body, int $maxBytes, ?string $physicalCallId): string
    {
        $interruptIfBound = function () use ($physicalCallId): void {
            if ($physicalCallId !== null) {
                $this->transactions->run(fn () => $this->requests->interruptLocked($this->requests->get($physicalCallId)));
            }
        };

        if ($body instanceof DecodedTextBody) {
            if (strlen($body->utf8) > $maxBytes) {
                $interruptIfBound();
                throw new OperationDenied('eval_response_body_too_large');
            }

            return $body->utf8;
        }

        if (! $body instanceof BinaryBodyArtifact) {
            $interruptIfBound();
            throw new OperationDenied('eval_unsupported_response_body');
        }

        if ($body->bytes > $maxBytes) {
            $this->deleteArtifactSafely($body->artifact->disk, $body->artifact->key);
            $interruptIfBound();
            throw new OperationDenied('eval_response_body_too_large');
        }

        $stream = null;
        try {
            $stream = Storage::disk($body->artifact->disk)->readStream($body->artifact->key);
            if (! is_resource($stream)) {
                throw new OperationDenied('eval_response_artifact_unreadable');
            }

            $buffer = '';
            $readBytes = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    throw new OperationDenied('eval_response_artifact_unreadable');
                }
                if ($chunk === '') {
                    continue;
                }
                $readBytes += strlen($chunk);
                if ($readBytes > $maxBytes || $readBytes > $body->bytes) {
                    throw new OperationDenied('eval_response_body_too_large');
                }
                $buffer .= $chunk;
            }

            if ($readBytes !== $body->bytes || ! hash_equals($body->artifact->sha256->hex, hash('sha256', $buffer))) {
                throw new OperationDenied('eval_response_artifact_corrupted');
            }

            return $buffer;
        } catch (OperationDenied $denied) {
            $interruptIfBound();
            throw $denied;
        } catch (\Throwable $failure) {
            $interruptIfBound();
            throw new OperationDenied('eval_response_artifact_unreadable', previous: $failure);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->deleteArtifactSafely($body->artifact->disk, $body->artifact->key);
        }
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function captureAgentHubResponse(
        AgeltoAgentHubConnection $hub,
        ProcessUuid $targetId,
        ProfileBindings $routes,
        UrlPolicy $urlPolicy,
        string $physicalCallId,
        string $requestHash,
        int $status,
        string $bodyBytes,
        array $headers,
    ): VerifiedReceipt {
        $call = $this->requests->get($physicalCallId);
        if (AgentHubReceiptPolicy::isSubmitRejection($status, $bodyBytes)) {
            return $this->ledger->capture($call, $status, $bodyBytes, $headers);
        }

        if ($status !== 202) {
            if ($status >= 400) {
                throw new OperationDenied("eval_provider_failed: http_{$status}");
            }

            return $this->ledger->capture($call, $status, $bodyBytes, $headers);
        }

        $asyncOps = $this->asyncRepo();

        try {
            $metadata = CanonicalJson::decodeAssocObject($bodyBytes);
            if (isset($metadata['request_sha256']) && $metadata['request_sha256'] !== $requestHash) {
                $asyncOps->observe($physicalCallId, null, 202, $hub->pollInterval, 'ack_request_hash_mismatch');
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }
            $ack = AsyncOperationAck::fromMetadata($metadata);
        } catch (\InvalidArgumentException|\JsonException $e) {
            $asyncOps->observe($physicalCallId, null, 202, $hub->pollInterval, 'invalid_ack');
            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value, previous: $e);
        }

        $asyncOps->observe($physicalCallId, $ack, 202, $hub->pollInterval);
        $operation = $asyncOps->get($physicalCallId) ?? throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);

        return $this->pollAndCaptureAgentHubOperation(
            hub: $hub,
            targetId: $targetId,
            routes: $routes,
            urlPolicy: $urlPolicy,
            call: $call,
            operation: $operation,
            requestHash: $requestHash,
        );
    }

    private function pollAndCaptureAgentHubOperation(
        AgeltoAgentHubConnection $hub,
        ProcessUuid $targetId,
        ProfileBindings $routes,
        UrlPolicy $urlPolicy,
        ProviderCall $call,
        ProviderRow $operation,
        string $requestHash,
    ): VerifiedReceipt {
        $physicalCallId = $call->authorization->physicalCallId;
        $asyncOps = $this->asyncRepo();
        $jobClient = $this->jobClient();
        $codec = $this->codec();

        $exchange = fn (string $method, string $path, ?string $body = null, ?string $contentType = null): Response => $this->executeAgentHubRead(
            hub: $hub,
            targetId: $targetId,
            routes: $routes,
            urlPolicy: $urlPolicy,
            physicalCallId: $physicalCallId,
            method: $method,
            path: $path,
            body: $body,
            contentType: $contentType,
        );

        $deadlineNs = hrtime(true) + max(10, min($hub->maxWait, $this->outboundPolicy->standaloneMaxDeadlineSeconds)) * 1_000_000_000;
        $jobId = $operation->nullableString('remote_job_id');
        $remoteStatus = AsyncOperationStatus::from($operation->string('remote_status'));

        while (! $remoteStatus->isTerminal()) {
            if (hrtime(true) >= $deadlineNs) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }

            $pollResponse = $jobId === null
                ? $jobClient->lookupByIdempotencyKey($exchange, $physicalCallId)
                : $jobClient->getJob($exchange, $jobId);

            if ($pollResponse->status() === 200) {
                try {
                    $pollMeta = CanonicalJson::decodeAssocObject($pollResponse->body());
                    $pollAck = AsyncOperationAck::fromMetadata($pollMeta);
                } catch (\InvalidArgumentException|\JsonException $e) {
                    throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value, previous: $e);
                }

                if (($jobId !== null && $jobId !== $pollAck->jobId) || ($pollMeta['request_sha256'] ?? null) !== $requestHash) {
                    throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
                }

                $asyncOps->observe($physicalCallId, $pollAck, 200, $hub->pollInterval);
                $jobId = $pollAck->jobId;
                $remoteStatus = $pollAck->status;
            } elseif ($pollResponse->status() !== 404 && $pollResponse->status() < 500) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }

            if (! $remoteStatus->isTerminal()) {
                $remainingSeconds = max(0, (int) intdiv((int) max(0, $deadlineNs - hrtime(true)), 1_000_000_000));
                if ($remainingSeconds <= 0) {
                    throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
                }
                sleep(max(1, min($hub->pollInterval, $remainingSeconds, 2)));
                $operation = $asyncOps->get($physicalCallId) ?? $operation;
                $remoteStatus = AsyncOperationStatus::from($operation->string('remote_status'));
                $jobId = $operation->nullableString('remote_job_id') ?? $jobId;
            }
        }

        if ($jobId === null) {
            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
        }

        $operation = $asyncOps->get($physicalCallId) ?? $operation;
        $rawReceipt = $operation->nullableString('terminal_receipt_body');
        if ($rawReceipt === null) {
            $receiptResponse = $jobClient->getReceipt($exchange, $jobId);
            if ($receiptResponse->status() !== 200 || strlen($receiptResponse->body()) > self::MAX_AGENTHUB_RECEIPT_BYTES) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }
            $rawReceipt = $receiptResponse->body();
        }

        $receiptJson = CanonicalJson::decodeAssocObject($rawReceipt);
        $this->assertAgentHubTerminalIdentity($call, $operation, $receiptJson, $jobId, $remoteStatus);

        $verifiedResult = null;
        if ($remoteStatus === AsyncOperationStatus::Completed) {
            $asyncOps->rememberTerminalReceipt($physicalCallId, $rawReceipt);
            $output = $jobClient->getResult($exchange, $jobId);
            if ($output->status() !== 200 || ! is_string($receiptJson['result_sha256'] ?? null)) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }
            $verifiedResult = $codec->verifiedResult($output->body(), $jobId, $receiptJson['result_sha256']);
            if ($verifiedResult === null) {
                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }
        }

        $terminalBody = CanonicalJson::encode([
            'receipt' => $rawReceipt,
            'result' => $verifiedResult,
            'failover_policy' => $call->context->options['failover_policy'] ?? 'none',
        ]);

        return $this->ledger->capture($call, 200, $terminalBody);
    }

    private function executeAgentHubRead(
        AgeltoAgentHubConnection $hub,
        ProcessUuid $targetId,
        ProfileBindings $routes,
        UrlPolicy $urlPolicy,
        ?string $physicalCallId,
        string $method,
        string $path,
        mixed $body = null,
        ?string $contentType = null,
        ?string $bodySha256 = null,
        ?int $bodyLength = null,
        string $callerCode = OutboundCallerCode::EvalAgentHubRead->value,
        TrafficClass $trafficClass = TrafficClass::Diagnostic,
    ): Response {
        $profile = AgentHubNetwork::profile($hub);
        $safeUrl = new SafeUrl($hub->origin.$path);
        $headers = [
            'Authorization' => 'Bearer '.$hub->credential(),
            'Accept' => 'application/json',
            ...($contentType === null ? [] : ['Content-Type' => $contentType]),
        ];
        if (is_resource($body)) {
            $hashHex = $bodySha256 ?? AgentHubRequestHash::sha256($body);
            $bodyHash = new ContentHash($hashHex);
            $payload = new HttpRequestPayload($headers, bodyStream: $body, bodySha256: $hashHex, bodyLength: $bodyLength);
        } elseif (is_string($body)) {
            $hashHex = $bodySha256 ?? hash('sha256', $body);
            $bodyHash = new ContentHash($hashHex);
            $payload = new HttpRequestPayload($headers, body: $body, bodyLength: $bodyLength);
        } elseif ($body === null) {
            $bodyHash = null;
            $payload = new HttpRequestPayload($headers);
        } else {
            throw new \InvalidArgumentException('AgentHub request body must be a string, stream resource, or null.');
        }
        $deadlineSeconds = min($this->outboundPolicy->standaloneMaxDeadlineSeconds, max(30, $profile->totalSeconds + 35));

        $outcome = $this->outboundRunner->run(
            callerCode: $callerCode,
            platformId: null,
            controlScopeKeys: [ScopeKind::System->value, ControlScopeKey::provider(ProviderKey::AGENTHUB)->value],
            deadlineSeconds: $deadlineSeconds,
            policyHash: ContentHash::of($method.':'.$safeUrl->reveal()),
            call: function (OutboundExecutionContext $context) use ($targetId, $method, $safeUrl, $profile, $payload, $routes, $urlPolicy, $bodyHash, $trafficClass): TransportOutcome {
                $plan = new OutboundRequestPlan(
                    physicalRequestId: ProcessUuid::random(),
                    targetId: $targetId,
                    method: $method,
                    url: $safeUrl,
                    profile: $profile,
                    trafficClass: $trafficClass,
                    idempotency: $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite,
                    bodyHash: $bodyHash,
                    sendLimit: 1,
                );

                return $this->callerOutbound->execute(
                    $plan,
                    $context,
                    app()->makeWith(CallerGate::class, ['routes' => $this->profileResolver->outboundRoutes($routes)]),
                    $urlPolicy,
                    new TransferBudget($profile->maxEntityBytes, $profile->maxEntityBytes),
                    $payload,
                );
            },
            providerKey: new ProviderKey(ProviderKey::AGENTHUB),
        );

        if (! $outcome instanceof TransportSucceeded) {
            throw new OperationDenied(OperationDenialCode::ProviderUnavailable->value);
        }

        $bodyBytes = $this->readBoundedResponseBody($outcome->response->body, $profile->maxEntityBytes, $physicalCallId);

        return new Response(new PsrResponse($outcome->response->status, $outcome->response->headers, $bodyBytes));
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    private function assertAgentHubTerminalIdentity(
        ProviderCall $call,
        ProviderRow $operation,
        array $receipt,
        string $jobId,
        AsyncOperationStatus $status,
    ): void {
        $options = $call->context->options;
        $undispatched = in_array($status, [AsyncOperationStatus::Failed, AsyncOperationStatus::Cancelled], true)
            && ($receipt['attempts'] ?? null) === []
            && ($receipt['actual_account_id'] ?? null) === null
            && ($receipt['provider'] ?? null) === null;

        if (($receipt['schema_version'] ?? null) !== '1.0'
            || ($receipt['job_id'] ?? null) !== $jobId
            || ($receipt['idempotency_key'] ?? null) !== $operation->string('idempotency_key')
            || ($receipt['request_sha256'] ?? null) !== $operation->string('request_hash')
            || ($receipt['status'] ?? null) !== strtoupper($status->value)
            || (! $undispatched && (($receipt['actual_account_id'] ?? null) !== ($options['remote_account_id'] ?? null)
                || ($receipt['provider'] ?? null) !== ($options['remote_provider'] ?? null)))
            || ($receipt['billing_mode'] ?? null) !== ($options['billing_mode'] ?? null)
            || ($receipt['requested_model'] ?? null) !== $call->context->model
            || ($receipt['requested_effort'] ?? null) !== ($call->context->thinking['effort'] ?? null)
            || ($receipt['failover_policy'] ?? 'none') !== 'none') {
            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
        }
    }

    private function deleteArtifactSafely(string $disk, string $key): void
    {
        try {
            Storage::disk($disk)->delete($key);
        } catch (\Throwable) {
        }
    }

    private function asyncRepo(): AsyncOperationRepository
    {
        return $this->asyncOperations ?? app(AsyncOperationRepository::class);
    }

    private function jobClient(): AgeltoAgentHubClient
    {
        return $this->agentHubJobClient ?? app(AgeltoAgentHubClient::class);
    }

    private function codec(): AgentHubWireCodec
    {
        return $this->agentHubCodec ?? app(AgentHubWireCodec::class);
    }

    private function receiptStore(): ReceiptStore
    {
        return $this->receiptStore ?? app(ReceiptStore::class);
    }
}
