<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Closure;

/**
 * Feeder daemon: periodic tick 2 s ±20% по всем parent lanes плюс
 * собственные feeder_wake, которые ускоряют tick. Claim-ит ТОЛЬКО kind feeder_wake и не трогает
 * work_wake/projection. Feeder wake — ускоритель, не authority: coalesced wake мог быть уже
 * опубликован, поэтому periodic tick остаётся страховкой. Wakes успешных lanes подтверждаются
 * даже при частичном сбое; claim неуспешной lane освобождается для следующего tick. Admission,
 * fairness и W/C принадлежат WorkFeeder под lane locks; здесь только расписание и outbox consumption.
 */
final class FeederDaemon implements ProcessDaemon
{
    private ?int $nextFullTickNs = null;

    private bool $baselineEnsured = false;

    /** @var array<string, ReconcileCategory> */
    private array $producers = [];

    public function registerProducer(ReconcileCategory $producer): void
    {
        $this->producers[$producer->name()] = $producer;
    }

    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly IncidentRepository $incidents,
        private readonly ProcessPayloadCodec $codec,
        private readonly WorkFeeder $feeder,
        private readonly ProcessPolicy $process,
        private readonly DaemonPolicy $policy,
        private readonly ProcessClock $clock,
        private readonly ProcessTransaction $transaction,
        private readonly ?ProcessAuthoritySync $authoritySync = null,
    ) {}

    public function kind(): DaemonKind
    {
        return DaemonKind::Feed;
    }

    public function tick(?Closure $heartbeat = null): DaemonTick
    {
        if (! $this->baselineEnsured && $this->authoritySync !== null) {
            $this->authoritySync->ensureBaseline();
            $this->baselineEnsured = true;
        }
        $token = ProcessUuid::random();
        /** @var list<ClaimedOutboxMessage> $wakes */
        $wakes = $this->transaction->run(fn (): array => $this->outbox->claim(OutboxKind::FeederWake, $token, $this->policy->feedWakeBatch, $this->policy->feedClaimSeconds));
        $now = $this->clock->monotonicNs();
        if ($wakes === [] && $this->nextFullTickNs !== null && $now < $this->nextFullTickNs) {
            return new DaemonTick(0, $this->outbox->quarantinedCount(OutboxKind::FeederWake) > 0 ? 'outbox_quarantined' : null);
        }

        try {
            $granted = 0;
            $firstFailure = null;
            foreach ($this->producers as $name => $producer) {
                DaemonStopRequested::checkpoint($heartbeat);
                try {
                    $granted += $producer->reconcile($heartbeat);
                } catch (DaemonStopRequested $stop) {
                    throw $stop;
                } catch (\Throwable $failure) {
                    $firstFailure ??= $failure;
                    ProcessLog::daemonError(
                        daemon: 'feed',
                        code: 'feed_producer_failed',
                        failure: $failure,
                        context: ['producer' => $name],
                    );
                }
            }
            $parentByLane = array_column($this->process->lanes(), 'parentKey', 'key');
            $decodedWakes = $this->decodeWakes(wakes: $wakes, parentByLane: $parentByLane);
            $failedLanes = [];
            foreach ($parentByLane as $lane => $parent) {
                if ($parent !== null) {
                    continue;
                }
                DaemonStopRequested::checkpoint($heartbeat);
                try {
                    $targets = $decodedWakes['targets'][$lane] ?? [];
                    if ($targets !== []) {
                        $granted += $this->feeder->admitTargeted($lane, array_values($targets), $heartbeat);
                    }
                    $granted += $this->feeder->tick($lane, $heartbeat);
                } catch (DaemonStopRequested $stop) {
                    throw $stop;
                } catch (\Throwable $failure) {
                    $failedLanes[$lane] = true;
                    $firstFailure ??= $failure;
                    ProcessLog::daemonError(
                        daemon: 'feed',
                        code: 'feed_lane_failed',
                        failure: $failure,
                        context: ['lane' => $lane],
                    );
                }
            }
            DaemonStopRequested::checkpoint($heartbeat);
            $consumed = $this->consume(decoded: $decodedWakes, failedLanes: $failedLanes);
            if ($firstFailure !== null) {
                throw $firstFailure;
            }
        } catch (\Throwable $failure) {
            // CAS освобождает только оставшиеся claims. Исходный сбой классифицирует loop.
            try {
                $this->outbox->releaseClaims(messages: $wakes, errorCode: $failure instanceof DaemonStopRequested ? 'feed_stopped' : 'feed_tick_failed');
            } catch (\Throwable $releaseFailure) {
                ProcessLog::daemonError(daemon: 'feed', code: 'release_claim_failed', failure: $releaseFailure);
            }

            throw $failure;
        }
        $this->nextFullTickNs = $now + DaemonPolicy::jittered($this->policy->feedTickSeconds, $this->policy->feedJitterPercent) * 1_000_000;

        return new DaemonTick($granted + $consumed, $this->outbox->quarantinedCount(OutboxKind::FeederWake) > 0 ? 'outbox_quarantined' : null);
    }

    public function delayMs(DaemonTick $last): int
    {
        return $last->processed > 0 ? 0 : $this->policy->feedPollMs;
    }

    /**
     * @param  list<ClaimedOutboxMessage>  $wakes
     * @param  array<string, ?string>  $parentByLane
     * @return array{
     *     valid: list<array{wake: ClaimedOutboxMessage, parentLane: string}>,
     *     invalid: list<array{wake: ClaimedOutboxMessage, reason: string}>,
     *     targets: array<string, array<string, WorkId>>
     * }
     */
    private function decodeWakes(array $wakes, array $parentByLane): array
    {
        $valid = [];
        $invalid = [];
        $targets = [];

        foreach ($wakes as $wake) {
            if ($wake->payload->schemaVersion !== 1) {
                $invalid[] = ['wake' => $wake, 'reason' => 'schema_unsupported'];

                continue;
            }
            try {
                $decoded = $this->codec->decodeFeederWakeTarget($wake->payload);
            } catch (\InvalidArgumentException) {
                $invalid[] = ['wake' => $wake, 'reason' => 'payload_invalid'];

                continue;
            }
            $lane = $decoded['lane'];
            $parentLane = $parentByLane[$lane] ?? $lane;
            $valid[] = ['wake' => $wake, 'parentLane' => $parentLane];
            if ($decoded['workId'] !== null) {
                $targets[$parentLane][$decoded['workId']->value->value] = $decoded['workId'];
            }
        }

        return ['valid' => $valid, 'invalid' => $invalid, 'targets' => $targets];
    }

    /**
     * @param  array{
     *     valid: list<array{wake: ClaimedOutboxMessage, parentLane: string}>,
     *     invalid: list<array{wake: ClaimedOutboxMessage, reason: string}>,
     *     targets: array<string, array<string, WorkId>>
     * }  $decoded
     * @param  array<string, true>  $failedLanes
     */
    private function consume(array $decoded, array $failedLanes): int
    {
        foreach ($decoded['invalid'] as $item) {
            $this->quarantine(wake: $item['wake'], reason: $item['reason']);
        }

        $accepted = [];
        foreach ($decoded['valid'] as $item) {
            if (! isset($failedLanes[$item['parentLane']])) {
                $accepted[] = $item['wake'];
            }
        }

        return $this->outbox->markPublishedBatch($accepted);
    }

    private function quarantine(ClaimedOutboxMessage $wake, string $reason): void
    {
        $code = OutboxRepository::QUARANTINE_PREFIX.$reason;
        $ids = [ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random()];
        ProcessLog::quarantined($code, ['message_id' => $wake->messageId->value]);
        $this->transaction->run(function () use ($wake, $code, $ids): void {
            if (! $this->outbox->quarantine($wake, $code, 3600)) {
                return;
            }
            $this->incidents->open(
                fingerprint: ContentHash::of('outbox-quarantine:v1:feeder_wake:'.$code),
                scopeKey: 'outbox:feeder_wake',
                kind: 'outbox_quarantine',
                evidence: ['code' => $code, 'message_id' => $wake->messageId->value],
                incidentId: $ids[0],
                eventId: $ids[1],
                projectionMessageId: $ids[2],
            );
        });
    }
}
