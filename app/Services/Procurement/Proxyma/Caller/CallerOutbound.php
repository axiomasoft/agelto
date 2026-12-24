<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\FinalHttpResponseEvidence;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Network as E;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Exceptions\Procurement\Network\OutboundOwnershipLost;
use App\Exceptions\Procurement\Network\ResponseDecodeFailed;
use App\Exceptions\Procurement\Network\ResponseLimitExceeded;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Proxy\CallerEvidenceRepository;
use App\Repositories\Procurement\Proxy\OutboundAttemptRepository;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Network\ResponseDecoder;
use App\Services\Procurement\Network\UrlPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Proxyma\Application\Execution\FiniteOutboundExecutor;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Execution as X;
use Proxyma\Infrastructure\Database\DatabaseClock;

/** Преобразует Process owner, parser envelope и storage artifact. Весь network loop — package. */
final readonly class CallerOutbound
{
    public function __construct(private OutboundAttemptRepository $attempts = new OutboundAttemptRepository) {}

    public function execute(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context,
        CallerGate $gate, UrlPolicy $policy, TransferBudget $budget, HttpRequestPayload $payload = new HttpRequestPayload): TransportOutcome
    {
        try {
            // Inside try: a lease lost while waiting for the proxy slot is the same OwnerLost block as
            // a lease lost during the send. ProxySlotUnavailable still reaches WorkRunner as proxy_wait.
            if ($context instanceof ExecutionContext) {
                app(ProxyPool::class)->acquire($context->lease());
            }
            $wireBody = null;
            if ($payload->bodyStream !== null) {
                $wireBody = self::streamingWireBody(
                    $payload->bodyStream,
                    $payload->bodySha256,
                    $payload->bodyLength,
                );
                $actualBodyHash = $wireBody->hash->hex;
            } else {
                $actualBodyHash = $payload->body === null ? null : hash('sha256', $payload->body);
            }
            if ($plan->bodyHash?->hex !== $actualBodyHash) {
                throw new \InvalidArgumentException('Request body does not match pinned hash.');
            }

            return app(RuntimeCaller::class)->run($plan, $context, fn (): TransportOutcome => $this->send($plan, $context, $gate, $policy, $budget, $payload, $wireBody));
        } catch (AdmissionRejected $denied) {
            $safeReason = preg_match('/^[a-z0-9_.:-]{1,64}$/D', $denied->reason) === 1 ? $denied->reason : 'invalid_reason';
            if ($plan->trafficClass === E\TrafficClass::Diagnostic) {
                logger()->debug('Proxyma diagnostic admission rejected', ['reason' => $safeReason]);
            } elseif (! str_contains($denied->reason, 'owner')) {
                Log::channel('network')->warning('Proxyma outbound admission rejected', [
                    'reason' => $safeReason,
                    'traffic_class' => $plan->trafficClass->value,
                    'target_id' => $plan->targetId->value,
                    'physical_request_id' => $plan->physicalRequestId->value,
                ]);
            }
            if (in_array($denied->reason, [AdmissionReason::ProbeExpiredBackoff->value, AdmissionReason::ProbeNotDue->value, AdmissionReason::ProbeAlreadyOwned->value, AdmissionReason::ProbeRouteMissing->value], true)) {
                $retry = $this->attempts->targetCooldown($plan)
                    ?? new RetryAt(DatabaseClock::now(DB::connection())->modify('+5 seconds'));

                return new TransportDeferred(E\NetworkDeferralReason::TargetCooldown, $retry);
            }
            if ($denied->reason === AdmissionReason::OwnerPaused->value) {
                return new TransportBlocked(E\NetworkBlockedReason::Paused);
            }
            if ($denied->reason === AdmissionReason::HandlerHold->value) {
                return new TransportBlocked(E\NetworkBlockedReason::AdapterHeld);
            }
            if (in_array($denied->reason, [AdmissionReason::ConfigurationHold->value, AdmissionReason::PolicyReview->value, AdmissionReason::UrlPolicyDenied->value, AdmissionReason::TargetRetired->value, AdmissionReason::CredentialHold->value], true)) {
                return new TransportBlocked(E\NetworkBlockedReason::from($denied->reason));
            }

            return new TransportBlocked(str_contains($denied->reason, 'owner')
                ? E\NetworkBlockedReason::OwnerLost : E\NetworkBlockedReason::ConfigurationHold);
        } catch (OutboundOwnershipLost|LeaseLost) {
            // Остальные управляющие выходы (срез, недоступная зависимость) обрабатывает WorkRunner.
            return new TransportBlocked(E\NetworkBlockedReason::OwnerLost);
        }
    }

    private function send(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context,
        CallerGate $gate, UrlPolicy $policy, TransferBudget $budget, HttpRequestPayload $payload, ?X\WireBody $streamWireBody = null): TransportOutcome
    {
        $target = CallerEvidenceRepository::targetId($plan->targetId->value);
        if (! is_string($target)) {
            Log::channel('network')->warning('Proxyma outbound blocked: source target link missing', [
                'traffic_class' => $plan->trafficClass->value,
                'target_id' => $plan->targetId->value,
                'physical_request_id' => $plan->physicalRequestId->value,
            ]);

            return new TransportBlocked(E\NetworkBlockedReason::ConfigurationHold);
        }
        $attempts = $plan->adapterClaim?->canary === true || $plan->trafficClass === E\TrafficClass::Diagnostic ? 1 : $plan->maxAttempts();
        $effectiveTotalSeconds = $plan->timeoutSeconds === null
            ? $plan->profile->totalSeconds
            : min($plan->profile->totalSeconds, $plan->timeoutSeconds);
        $total = $effectiveTotalSeconds * 1000;
        $timeouts = new X\RequestTimeoutPolicy(min($total, $plan->profile->connectSeconds * 1000),
            min($total, $plan->profile->lowSpeedSeconds * 1000), $total, 15_000, $attempts,
            min($attempts, $plan->profile->distinctRoutes), $plan->profile->redirects, $plan->profile->delaysMs);
        $wireBody = $streamWireBody;
        if ($wireBody === null && $payload->body !== null) {
            $wireBody = X\WireBody::fromString($payload->body);
        }
        $request = new X\OutboundRequest(new X\Uuid($plan->physicalRequestId->value), new X\Uuid($target), $plan->method,
            new X\SafeUrl($plan->url->reveal()), $timeouts, X\IdempotencyClass::from($plan->idempotency->value),
            new X\PreparedHeaders($payload->headers), $wireBody,
            sendLimit: $plan->sendLimit, responseProfile: new X\ResponseProfile($plan->profile->maxTextBytes === null ? 'binary' : 'raw',
                $plan->profile->maxEntityBytes, $plan->profile->maxEntityBytes, $plan->profile->maxTextBytes ?? $plan->profile->maxEntityBytes));
        /** @var array{status: int, contentType: ?string, bytes: string}|null $lastErrorSnapshot */
        $lastErrorSnapshot = null;
        $result = app(FiniteOutboundExecutor::class)->execute($request,
            new CallerExecutionPort(
                $plan,
                $context,
                $gate,
                $policy,
                $budget,
                static function (?X\ResponseDescriptor $delivered) use (&$lastErrorSnapshot): void {
                    if ($delivered !== null && $delivered->statusCode >= 400 && $delivered->body instanceof X\RawResponseBody) {
                        $lastErrorSnapshot = [
                            'status' => $delivered->statusCode,
                            'contentType' => $delivered->header('content-type'),
                            'bytes' => $delivered->body->bytes(),
                        ];
                    } else {
                        $lastErrorSnapshot = null;
                    }
                },
                $payload->bodyStream,
            ));
        if ($plan->trafficClass === E\TrafficClass::Diagnostic && $result instanceof X\ExecutionBlocked) {
            $reason = $result->safeDetails['admission_reason'] ?? $result->safeDetails['reason'] ?? $result->safeDetails['stage'] ?? $result->reason->value;
            if (is_string($reason) && preg_match('/^[a-z_]{1,64}$/D', $reason)) {
                logger()->debug('Proxyma diagnostic execution blocked', ['reason' => $reason]);
            }
        }
        $ids = match (true) {
            $result instanceof X\ExecutionUnknownAfterAuthorization => [$result->attemptId],
            $result instanceof X\ExecutionSucceeded, $result instanceof X\ExecutionDeferred, $result instanceof X\ExecutionBlocked => $result->attemptIds,
            default => throw new \LogicException('Unsupported package execution result.'),
        };
        $last = $ids === [] ? null : new ProcessUuid($ids[array_key_last($ids)]->value);
        if ($result instanceof X\ExecutionSucceeded) {
            try {
                return new TransportSucceeded(
                    $this->response($result->response, $plan, $budget, $last),
                    $last,
                    $this->resolveEgressId($last),
                );
            } catch (ResponseDecodeFailed) {
                return new TransportDeferred(
                    E\NetworkDeferralReason::AttemptsExhausted,
                    new RetryAt(DatabaseClock::now(DB::connection())->modify('+30 seconds')),
                    null,
                    $last,
                );
            } catch (ResponseLimitExceeded) {
                return new TransportBlocked(E\NetworkBlockedReason::PolicyReview, $last);
            }
        }
        if ($result instanceof X\ExecutionDeferred) {
            $partialResponse = null;
            $evidence = null;
            if ($result->lastDeliveredResponse !== null && $result->lastDeliveredResponse->body instanceof X\BinaryBodyArtifact) {
                if ($last !== null && $result->lastDeliveredResponse->decodedBytes > 0) {
                    try {
                        $partialResponse = $this->response($result->lastDeliveredResponse, $plan, $budget, $last);
                    } catch (ResponseDecodeFailed|ResponseLimitExceeded) {
                        $partialResponse = null;
                    }
                } else {
                    $result->lastDeliveredResponse->body->close();
                    if ($last !== null && $result->lastDeliveredResponse->statusCode >= 400) {
                        $evidence = new FinalHttpResponseEvidence(
                            $last,
                            $result->lastDeliveredResponse->statusCode,
                            new DecodedTextBody('', 'UTF-8'),
                        );
                    }
                }
                $response = null;
            } else {
                try {
                    $response = $result->lastDeliveredResponse === null ? null : $this->response($result->lastDeliveredResponse, $plan, $budget, $last);
                } catch (ResponseDecodeFailed|ResponseLimitExceeded) {
                    $response = null;
                }
            }
            $evidence ??= $response !== null && $last !== null && $response->status >= 400 && $response->body instanceof DecodedTextBody
                ? new FinalHttpResponseEvidence($last, $response->status, $response->body) : null;

            return new TransportDeferred(
                self::mapDeferralReason($result->reason),
                new RetryAt($result->retryAt->value),
                $evidence,
                $last,
                $partialResponse,
            );
        }

        if ($result instanceof X\ExecutionBlocked && $result->reason === X\BlockedReason::EmptyProfile) {
            return new TransportDeferred(E\NetworkDeferralReason::NoRoute, new RetryAt(DatabaseClock::now(DB::connection())->modify('+1 second')), null, $last);
        }
        if ($result instanceof X\ExecutionBlocked && $this->canRevalidateStalePreauthorization($result, $plan)) {
            return new TransportDeferred(E\NetworkDeferralReason::DependencyUnavailable,
                new RetryAt(DatabaseClock::now(DB::connection())->modify('+1 second')));
        }

        $blockedEvidence = null;
        if ($result instanceof X\ExecutionBlocked && $last !== null && $lastErrorSnapshot !== null) {
            try {
                $decoded = app(ResponseDecoder::class)->decode($lastErrorSnapshot['bytes'], $lastErrorSnapshot['contentType'], $plan->profile);
                $blockedEvidence = new FinalHttpResponseEvidence($last, $lastErrorSnapshot['status'], $decoded);
            } catch (ResponseDecodeFailed|ResponseLimitExceeded) {
                $blockedEvidence = null;
            }
        }

        if ($result instanceof X\ExecutionBlocked && $result->reason === X\BlockedReason::ConfigurationHold) {
            Log::channel('network')->warning('Proxyma outbound blocked: configuration_hold', [
                'target_id' => $plan->targetId->value,
                'method' => $plan->method,
                'url' => $plan->url->template(),
                'details' => $result->safeDetails,
            ]);
        }

        return new TransportBlocked(
            $result instanceof X\ExecutionBlocked
                ? self::mapBlockedReason($result->reason)
                : E\NetworkBlockedReason::PolicyReview,
            $last,
            $blockedEvidence,
        );
    }

    private static function mapDeferralReason(X\DeferralReason $reason): E\NetworkDeferralReason
    {
        return match ($reason) {
            X\DeferralReason::RateLimit, X\DeferralReason::QuotaWindowExhausted => E\NetworkDeferralReason::RateLimit,
            X\DeferralReason::CapacityWait => E\NetworkDeferralReason::CapacityWait,
            X\DeferralReason::TargetCooldown, X\DeferralReason::RouteCooldown => E\NetworkDeferralReason::TargetCooldown,
            X\DeferralReason::SliceExhausted => E\NetworkDeferralReason::SliceExhausted,
            X\DeferralReason::DependencyUnavailable => E\NetworkDeferralReason::DependencyUnavailable,
            X\DeferralReason::AttemptsExhausted => E\NetworkDeferralReason::AttemptsExhausted,
            X\DeferralReason::NoHealthyRoute => E\NetworkDeferralReason::NoRoute,
        };
    }

    private static function mapBlockedReason(X\BlockedReason $reason): E\NetworkBlockedReason
    {
        return match ($reason) {
            X\BlockedReason::OwnerPaused => E\NetworkBlockedReason::Paused,
            X\BlockedReason::OwnerLost => E\NetworkBlockedReason::OwnerLost,
            X\BlockedReason::TargetRetired => E\NetworkBlockedReason::TargetRetired,
            X\BlockedReason::UrlPolicyDenied => E\NetworkBlockedReason::UrlPolicyDenied,
            X\BlockedReason::CredentialHold => E\NetworkBlockedReason::CredentialHold,
            X\BlockedReason::PolicyReview => E\NetworkBlockedReason::PolicyReview,
            X\BlockedReason::EmptyProfile,
            X\BlockedReason::DirectRouteNotAllowed,
            X\BlockedReason::CrossTenantDenied,
            X\BlockedReason::ConfigurationHold,
            X\BlockedReason::WireFingerprintConflict,
            X\BlockedReason::AlreadyClaimed => E\NetworkBlockedReason::ConfigurationHold,
        };
    }

    private function canRevalidateStalePreauthorization(X\ExecutionBlocked $result, OutboundRequestPlan $plan): bool
    {
        if ($result->reason !== X\BlockedReason::ConfigurationHold
            || ! in_array($result->safeDetails, [['admission_reason' => AdmissionReason::ClaimEvidenceChanged->value], ['admission_reason' => AdmissionReason::FinalSendCasDenied->value]], true)
            || $result->attemptIds !== []
            || ! in_array($plan->method, ['GET', 'HEAD'], true)
            || $plan->idempotency !== E\IdempotencyClass::ReadOnly
            || DB::transactionLevel() !== 0) {
            return false;
        }

        return $this->attempts->cancelledBeforeSend($plan);
    }

    private function response(X\ResponseDescriptor $response, OutboundRequestPlan $plan, TransferBudget $budget, ?ProcessUuid $physical): ResponseEnvelope
    {
        $body = $response->body;
        if ($body instanceof X\BinaryBodyArtifact) {
            try {
                $converted = $body->accept(static function ($stream, int $length, X\ContentHash $hash) use ($physical): BinaryBodyArtifact {
                    if (! is_resource($stream) || $physical === null) {
                        throw new \LogicException('Missing physical receipt or artifact stream.');
                    }
                    $key = 'outbound/staged/'.$physical->value;
                    if (! Storage::disk('local')->writeStream($key, $stream)) {
                        throw UnableToWriteFile::atLocation($key, 'Package artifact transfer failed.');
                    }

                    return new BinaryBodyArtifact(new ArtifactRef('local', $key, new ContentHash($hash->hex)), $length);
                });
            } finally {
                $body->close();
            }
            if (! $converted instanceof BinaryBodyArtifact) {
                throw new \LogicException('Unsupported artifact conversion result.');
            }
        } elseif ($body instanceof X\RawResponseBody) {
            $converted = app(ResponseDecoder::class)->decode($body->bytes(), $response->header('content-type'), $plan->profile);
        } else {
            throw new \LogicException('Unsupported package body.');
        }

        return new ResponseEnvelope($response->statusCode, $response->head->headers, $converted, $response->wireBytes, $response->decodedBytes);
    }

    private function resolveEgressId(?ProcessUuid $physical): ?string
    {
        if ($physical === null) {
            return null;
        }
        $snapshotJson = $this->attempts->snapshot($physical);
        if (! is_string($snapshotJson) || $snapshotJson === '') {
            return null;
        }
        try {
            $decoded = json_decode($snapshotJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($decoded)) {
            return null;
        }
        $egressKey = is_string($decoded['egress_key'] ?? null) && $decoded['egress_key'] !== '' ? $decoded['egress_key'] : null;
        $endpointId = is_string($decoded['endpoint_id'] ?? null) && $decoded['endpoint_id'] !== '' ? $decoded['endpoint_id'] : null;
        $routeId = is_string($decoded['route_id'] ?? null) && $decoded['route_id'] !== '' ? $decoded['route_id'] : null;
        if ($egressKey !== null && $egressKey !== 'default' && ! str_starts_with($egressKey, 'pool:')) {
            return $egressKey;
        }

        return $endpointId ?? $routeId ?? $egressKey;
    }

    /**
     * Validates stream bounds/digest in 64 KiB chunks and populates WireBody metadata
     * without calling WireBody::fromStream() / stream_get_contents() into PHP RAM.
     *
     * @param  resource  $stream
     */
    private static function streamingWireBody(mixed $stream, ?string $expectedSha256, ?int $expectedLength): X\WireBody
    {
        if (! is_resource($stream) || ! stream_get_meta_data($stream)['seekable'] || ! rewind($stream)) {
            throw new \InvalidArgumentException('Payload bodyStream must be a seekable stream resource.');
        }

        $hashCtx = hash_init('sha256');
        $actualLength = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 65_536);
            if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                throw new \InvalidArgumentException('Unable to read request body stream.');
            }
            if ($chunk === '') {
                break;
            }
            $actualLength += strlen($chunk);
            if ($actualLength > HttpRequestPayload::MAX_STREAM_WIRE_BYTES) {
                throw new \InvalidArgumentException('Payload stream exceeds 51 MiB wire limit.');
            }
            if ($expectedLength !== null && $actualLength > $expectedLength) {
                throw new \InvalidArgumentException('Request body byte length does not match expected length.');
            }
            hash_update($hashCtx, $chunk);
        }

        if ($expectedLength !== null && $actualLength !== $expectedLength) {
            throw new \InvalidArgumentException('Request body byte length does not match expected length.');
        }

        $actualHash = hash_final($hashCtx);
        if ($expectedSha256 !== null && ! hash_equals(strtolower($expectedSha256), $actualHash)) {
            throw new \InvalidArgumentException('Request body does not match pinned SHA-256 digest.');
        }

        if (! rewind($stream)) {
            throw new \InvalidArgumentException('Unable to rewind request body stream.');
        }

        $reflection = new \ReflectionClass(X\WireBody::class);
        $wireBody = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('bytes')->setValue($wireBody, '');
        $reflection->getProperty('hash')->setValue($wireBody, new X\ContentHash($actualHash));
        $reflection->getProperty('length')->setValue($wireBody, $actualLength);
        $reflection->getProperty('replayable')->setValue($wireBody, true);

        return $wireBody;
    }
}
