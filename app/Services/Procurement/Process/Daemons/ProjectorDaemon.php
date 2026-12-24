<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Execution\OutboxQuarantineCode;
use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Delivery\OutboxFailure;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Enums\Procurement\Process\Projection\ProjectionApplyStatus;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Projection\MetricProjector;
use App\Services\Procurement\Process\Projection\ProjectionPolicy;
use Closure;

/**
 * Projector daemon: tick 1 s, claim-ит ТОЛЬКО kind projection по
 * token CAS и применяет событие всем registered reducers. Сообщение подтверждается (published) лишь
 * после receipts всех обязательных получателей: частичный crash/replay безопасен, потому что дубликат
 * отсекает receipt. Maintenance откладывает сообщение без degraded; неподдерживаемая schema, неверный
 * payload, расхождение catalog_hash или событие вне каталога уходят в quarantine с incident и
 * persistent degraded readiness, но не блокируют остальные event IDs. Source, удалённый retention,
 * подтверждается с нулевым приращением: факт из queue payload не воссоздаётся.
 */
final class ProjectorDaemon implements ProcessDaemon
{
    private bool $statesEnsured = false;

    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly OutboxDelivery $delivery,
        private readonly ProcessPayloadCodec $codec,
        private readonly MetricProjector $projector,
        private readonly ProjectionPolicy $projection,
        private readonly DaemonPolicy $policy,
    ) {}

    public function kind(): DaemonKind
    {
        return DaemonKind::Project;
    }

    public function tick(?Closure $heartbeat = null): DaemonTick
    {
        $boundary = new DaemonTransactionBoundary;
        if (! $this->statesEnsured) {
            $this->projector->ensureStates();
            $this->statesEnsured = true;
            $boundary->assertClean();
        }
        $messages = $this->delivery->claim(OutboxKind::Projection);
        $acknowledged = 0;
        foreach ($messages as $index => $message) {
            try {
                DaemonStopRequested::checkpoint($heartbeat);
                if ($this->handle($message, $boundary)) {
                    $acknowledged++;
                }
                $boundary->assertClean();
            } catch (\Throwable $failure) {
                $boundary->restore();
                $code = $failure instanceof DaemonStopRequested ? OutboxFailure::ProjectStopped->value : OutboxDelivery::PROJECTION_APPLY_FAILED;
                $this->delivery->release($this->kind(), array_slice($messages, $index), $code);

                throw $failure;
            }
        }

        return $this->delivery->completed(OutboxKind::Projection, $acknowledged);
    }

    public function delayMs(DaemonTick $last): int
    {
        return $last->processed > 0 ? 0 : $this->policy->projectTickSeconds * 1000;
    }

    /** true — сообщение подтверждено (все получатели имеют receipt либо source недоступен). */
    private function handle(ClaimedOutboxMessage $message, DaemonTransactionBoundary $boundary): bool
    {
        $error = $this->delivery->envelopeError($message);
        if ($error !== null) {
            $this->delivery->reject($message, $error);

            return false;
        }
        try {
            $eventId = $this->codec->decodeProjection($message->payload);
        } catch (\InvalidArgumentException) {
            $this->delivery->reject($message, OutboxQuarantineCode::PAYLOAD_INVALID);

            return false;
        }
        try {
            $results = $this->projector->apply($eventId);
        } catch (\Throwable $failure) {
            if ($boundary->mustAbort($failure) || DatabaseFailureClassifier::isTransient($failure)) {
                throw $failure;
            }
            ProcessLog::daemonError(
                daemon: 'project',
                code: OutboxDelivery::PROJECTION_APPLY_FAILED,
                failure: $failure,
                context: ['message_id' => $message->messageId->value, 'attempts' => $message->attempts],
            );
            $this->delivery->reject($message, OutboxQuarantineCode::APPLY_FAILED, $eventId);

            return false;
        }
        $boundary->assertClean();
        $quarantine = null;
        $deferred = false;
        foreach ($results as $status) {
            if ($status->quarantined()) {
                $quarantine ??= $status;
            } elseif (! $status->settled()) {
                $deferred = true;
            }
        }
        if ($quarantine !== null) {
            $this->delivery->reject($message, $quarantine->value, $eventId);

            return false;
        }
        if ($deferred) {
            $this->outbox->defer($message, OutboxFailure::ProjectionMaintenance->value, $this->projection->maintenanceDeferSeconds);

            return false;
        }
        if (in_array(ProjectionApplyStatus::SourceUnavailable, $results, true)) {
            ProcessLog::quarantined('projection_source_unavailable', ['event_id' => $eventId->value]);
        }

        return $this->outbox->markPublished($message);
    }
}
