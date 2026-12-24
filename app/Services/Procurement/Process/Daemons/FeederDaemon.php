<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Execution\OutboxQuarantineCode;
use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Delivery\OutboxFailure;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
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
        $name = $producer->name();
        if (isset($this->producers[$name])) {
            throw new \LogicException('Feed producer is already registered: '.$name);
        }
        $this->producers[$name] = $producer;
    }

    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly OutboxDelivery $delivery,
        private readonly ProcessPayloadCodec $codec,
        private readonly WorkFeeder $feeder,
        private readonly ProcessPolicy $process,
        private readonly DaemonPolicy $policy,
        private readonly ProcessClock $clock,
        private readonly ?ProcessAuthoritySync $authoritySync = null,
    ) {}

    public function kind(): DaemonKind
    {
        return DaemonKind::Feed;
    }

    public function tick(?Closure $heartbeat = null): DaemonTick
    {
        $boundary = new DaemonTransactionBoundary;
        if (! $this->baselineEnsured && $this->authoritySync !== null) {
            $this->authoritySync->ensureBaseline();
            $this->baselineEnsured = true;
            $boundary->assertClean();
            DaemonStopRequested::checkpoint($heartbeat);
        }
        $wakes = $this->delivery->claim(OutboxKind::FeederWake);
        $now = $this->clock->monotonicNs();
        $fullTick = $this->nextFullTickNs === null || $now >= $this->nextFullTickNs;
        if ($wakes === [] && ! $fullTick) {
            return $this->delivery->completed(OutboxKind::FeederWake, 0);
        }

        try {
            $granted = 0;
            $firstFailure = null;
            if ($fullTick) {
                foreach ($this->producers as $name => $producer) {
                    DaemonStopRequested::checkpoint($heartbeat);
                    try {
                        $granted += $producer->reconcile($heartbeat);
                    } catch (\Throwable $failure) {
                        if ($boundary->mustAbort($failure)) {
                            throw $failure;
                        }
                        $firstFailure ??= $failure;
                        ProcessLog::daemonError(
                            daemon: 'feed',
                            code: 'feed_producer_failed',
                            failure: $failure,
                            context: ['producer' => $name],
                        );
                    }
                    $boundary->assertClean();
                }
            }
            $parentByLane = array_column($this->process->lanes(), 'parentKey', 'key');
            $decodedWakes = $this->decodeWakes(wakes: $wakes, parentByLane: $parentByLane);
            $wokenLanes = [];
            foreach ($decodedWakes['valid'] as $item) {
                $wokenLanes[$item['parentLane']] = true;
            }
            $failedLanes = [];
            foreach ($parentByLane as $lane => $parent) {
                if ($parent !== null) {
                    continue;
                }
                if (! $fullTick && ! isset($wokenLanes[$lane])) {
                    continue;
                }
                DaemonStopRequested::checkpoint($heartbeat);
                try {
                    $targets = $decodedWakes['targets'][$lane] ?? [];
                    if ($targets !== []) {
                        $granted += $this->feeder->admitTargeted($lane, array_values($targets), $heartbeat);
                        DaemonStopRequested::checkpoint($heartbeat);
                    }
                    $granted += $this->feeder->tick($lane, $heartbeat);
                } catch (\Throwable $failure) {
                    if ($boundary->mustAbort($failure)) {
                        throw $failure;
                    }
                    $failedLanes[$lane] = true;
                    $firstFailure ??= $failure;
                    ProcessLog::daemonError(
                        daemon: 'feed',
                        code: 'feed_lane_failed',
                        failure: $failure,
                        context: ['lane' => $lane],
                    );
                }
                $boundary->assertClean();
            }
            $consumed = $this->consume(decoded: $decodedWakes, failedLanes: $failedLanes, heartbeat: $heartbeat);
            if ($firstFailure !== null) {
                throw $firstFailure;
            }
        } catch (\Throwable $failure) {
            $code = $failure instanceof DaemonStopRequested ? OutboxFailure::FeedStopped->value : OutboxFailure::FeedTickFailed->value;
            $this->delivery->release($this->kind(), $wakes, $code);

            throw $failure;
        }
        if ($fullTick) {
            $this->nextFullTickNs = $now + DaemonPolicy::jittered($this->policy->feedTickSeconds, $this->policy->feedJitterPercent) * 1_000_000;
        }

        return $this->delivery->completed(OutboxKind::FeederWake, $granted + $consumed);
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
            $error = $this->delivery->envelopeError($wake);
            if ($error !== null) {
                $invalid[] = ['wake' => $wake, 'reason' => $error];

                continue;
            }
            try {
                $decoded = $this->codec->decodeFeederWakeTarget($wake->payload);
            } catch (\InvalidArgumentException) {
                $invalid[] = ['wake' => $wake, 'reason' => OutboxQuarantineCode::PAYLOAD_INVALID];

                continue;
            }
            $lane = $decoded['lane'];
            if (! array_key_exists($lane, $parentByLane)) {
                $invalid[] = ['wake' => $wake, 'reason' => OutboxQuarantineCode::LANE_MISSING];

                continue;
            }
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
     * @param  (Closure(bool=): void)|null  $heartbeat
     */
    private function consume(array $decoded, array $failedLanes, ?Closure $heartbeat): int
    {
        foreach ($decoded['invalid'] as $item) {
            DaemonStopRequested::checkpoint($heartbeat);
            $this->delivery->reject(message: $item['wake'], reason: $item['reason']);
        }

        $accepted = [];
        foreach ($decoded['valid'] as $item) {
            if (! isset($failedLanes[$item['parentLane']])) {
                $accepted[] = $item['wake'];
            }
        }

        DaemonStopRequested::checkpoint($heartbeat);

        return $this->outbox->markPublishedBatch($accepted);
    }
}
