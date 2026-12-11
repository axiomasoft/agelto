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
use App\Exceptions\Procurement\Network\OutboundOwnershipLost;
use App\Exceptions\Procurement\Network\ResponseDecodeFailed;
use App\Exceptions\Procurement\Network\ResponseLimitExceeded;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Services\Procurement\Network\ResponseDecoder;
use App\Services\Procurement\Network\UrlPolicy;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Proxyma\Application\Execution\FiniteOutboundExecutor;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Execution as X;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\DatabaseClock;
use Proxyma\Infrastructure\Database\PackageSchema;

/** Преобразует Process owner, parser envelope и storage artifact. Весь network loop — package. */
final readonly class CallerOutbound
{
    public function execute(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context,
        CallerGate $gate, UrlPolicy $policy, TransferBudget $budget, HttpRequestPayload $payload = new HttpRequestPayload): TransportOutcome
    {
        try {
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
            if (in_array($denied->reason, ['probe_expired_backoff', 'probe_not_due', 'probe_already_owned', 'probe_route_missing'], true)) {
                $retry = $this->targetCooldown($plan)
                    ?? new RetryAt(DatabaseClock::now(DB::connection())->modify('+5 seconds'));

                return new TransportDeferred(E\NetworkDeferralReason::TargetCooldown, $retry);
            }
            if ($denied->reason === 'owner_paused') {
                return new TransportBlocked(E\NetworkBlockedReason::Paused);
            }
            if ($denied->reason === 'handler_hold') {
                return new TransportBlocked(E\NetworkBlockedReason::AdapterHeld);
            }
            if (in_array($denied->reason, ['configuration_hold', 'policy_review', 'url_policy_denied', 'target_retired', 'credential_hold'], true)) {
                return new TransportBlocked(E\NetworkBlockedReason::from($denied->reason));
            }

            return new TransportBlocked(str_contains($denied->reason, 'owner')
                ? E\NetworkBlockedReason::OwnerLost : E\NetworkBlockedReason::ConfigurationHold);
        } catch (OutboundOwnershipLost|ExecutionInterrupted) {
            return new TransportBlocked(E\NetworkBlockedReason::OwnerLost);
        }
    }

    private function targetCooldown(OutboundRequestPlan $plan): ?RetryAt
    {
        $tables = PackageSchema::tables();
        $targetId = DB::table((new TargetLink)->getTable())
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('source_target_id', $plan->targetId->value)
            ->value('target_id');
        if (! is_string($targetId)) {
            return null;
        }

        $deadlines = [];
        $targetDeadline = DB::table($tables['target_health'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId)
            ->whereRaw("((state = 'open' AND open_until > clock_timestamp()) OR (state = 'half_open' AND probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN state = 'open' THEN open_until ELSE probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($targetDeadline)) {
            $deadlines[] = new \DateTimeImmutable($targetDeadline);
        }

        $routeTargetDeadline = DB::table($tables['route_target_health'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId)
            ->whereRaw("((state = 'open' AND open_until > clock_timestamp()) OR (state = 'half_open' AND probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN state = 'open' THEN open_until ELSE probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($routeTargetDeadline)) {
            $deadlines[] = new \DateTimeImmutable($routeTargetDeadline);
        }

        $routeDeadline = DB::table($tables['route_health'].' as rh')
            ->join($tables['route_target_health'].' as rth', static function (JoinClause $join): void {
                $join->on('rth.route_id', '=', 'rh.route_id')->on('rth.tenant_key', '=', 'rh.tenant_key');
            })
            ->where('rh.tenant_key', TenantKey::SYSTEM)
            ->where('rth.target_id', $targetId)
            ->whereRaw("((rh.state = 'open' AND rh.open_until > clock_timestamp()) OR (rh.state = 'half_open' AND rh.probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN rh.state = 'open' THEN rh.open_until ELSE rh.probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($routeDeadline)) {
            $deadlines[] = new \DateTimeImmutable($routeDeadline);
        }

        $profileDeadline = DB::table($tables['profile_health'].' as ph')
            ->join($tables['operations'].' as o', static function (JoinClause $join): void {
                $join->on('o.profile_id', '=', 'ph.profile_id')->on('o.tenant_key', '=', 'ph.tenant_key');
            })
            ->where('o.tenant_key', TenantKey::SYSTEM)
            ->where('o.id', $plan->physicalRequestId->value)
            ->whereRaw("((ph.state = 'open' AND ph.open_until > clock_timestamp()) OR (ph.state = 'half_open' AND ph.probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN ph.state = 'open' THEN ph.open_until ELSE ph.probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($profileDeadline)) {
            $deadlines[] = new \DateTimeImmutable($profileDeadline);
        }

        if ($deadlines === []) {
            return null;
        }
        usort($deadlines, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);

        return new RetryAt($deadlines[0]);
    }

    private function send(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context,
        CallerGate $gate, UrlPolicy $policy, TransferBudget $budget, HttpRequestPayload $payload, ?X\WireBody $streamWireBody = null): TransportOutcome
    {
        $target = DB::table((new TargetLink)->getTable())->where('tenant_key', TenantKey::SYSTEM)
            ->where('source_target_id', $plan->targetId->value)->value('target_id');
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

            return new TransportDeferred(E\NetworkDeferralReason::tryFrom($result->reason->value) ?? E\NetworkDeferralReason::NoRoute,
                new RetryAt($result->retryAt->value), $evidence, $last, $partialResponse);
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

        return new TransportBlocked($result instanceof X\ExecutionBlocked
            ? (E\NetworkBlockedReason::tryFrom($result->reason->value) ?? E\NetworkBlockedReason::ConfigurationHold)
            : E\NetworkBlockedReason::PolicyReview, $last, $blockedEvidence);
    }

    private function canRevalidateStalePreauthorization(X\ExecutionBlocked $result, OutboundRequestPlan $plan): bool
    {
        if ($result->reason !== X\BlockedReason::ConfigurationHold
            || $result->safeDetails !== ['admission_reason' => 'claim_evidence_changed']
            || $result->attemptIds !== []
            || ! in_array($plan->method, ['GET', 'HEAD'], true)
            || $plan->idempotency !== E\IdempotencyClass::ReadOnly
            || DB::transactionLevel() !== 0) {
            return false;
        }

        $tables = PackageSchema::tables();
        $operation = DB::table($tables['operations'])->where('tenant_key', TenantKey::SYSTEM)
            ->where('id', $plan->physicalRequestId->value)->first(['id', 'authorized_attempts']);
        if ($operation === null || ! is_numeric($operation->authorized_attempts) || (int) $operation->authorized_attempts !== 0
            || DB::table($tables['attempts'])->where('tenant_key', TenantKey::SYSTEM)
                ->where('operation_id', $plan->physicalRequestId->value)->exists()) {
            return false;
        }

        $permits = DB::table($tables['permits'])->where('tenant_key', TenantKey::SYSTEM)
            ->where('operation_id', $plan->physicalRequestId->value)->get(['id', 'demand_id', 'state', 'authorized_at', 'claim_id']);
        if ($permits->isEmpty() || $permits->contains(static fn (object $permit): bool => $permit->state !== 'cancelled_before_send'
            || $permit->authorized_at !== null || $permit->claim_id !== null)) {
            return false;
        }

        $permitIds = $permits->pluck('id')->all();
        $demandIds = $permits->pluck('demand_id')->all();

        return DB::table($tables['demands'])->where('tenant_key', TenantKey::SYSTEM)->whereIn('id', $demandIds)
            ->where('state', 'cancelled')->count() === count($demandIds)
            && DB::table($tables['reservations'])->whereIn('permit_id', $permitIds)->exists()
            && ! DB::table($tables['reservations'])->whereIn('permit_id', $permitIds)->where('state', '!=', 'released')->exists()
            && ! DB::table($tables['quota_reservations'])->whereIn('permit_id', $permitIds)->where('state', '!=', 'released')->exists();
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
        $snapshotJson = DB::table(PackageSchema::tables()['attempts'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('physical_attempt_id', $physical->value)
            ->value('snapshot');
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
            if ($chunk === false) {
                throw new \InvalidArgumentException('Unable to read request body stream.');
            }
            if ($chunk === '') {
                continue;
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
