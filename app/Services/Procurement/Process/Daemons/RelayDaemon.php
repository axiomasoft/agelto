<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Execution\OutboxQuarantineCode;
use App\Dto\Procurement\Process\Execution\WorkWake;
use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Delivery\OutboxFailure;
use App\Enums\Procurement\Process\Governance\DaemonErrorCode;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Contracts\WorkWakePublisher;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Closure;

/**
 * Outbox relay: claim-ит ТОЛЬКО kind work_wake по token CAS в короткой tx, публикует
 * wake в Redis queue вне любой DB transaction и после успеха помечает сообщение published тем же
 * token. Падение до publish повторяет сообщение, падение после publish до mark даёт duplicate
 * delivery, безопасный по dispatch generation. Redis не authority: потеря опубликованного wake
 * восстанавливается scanners независимо от published_at. Сообщение, которое relay не умеет
 * исполнить (неподдерживаемая schema, нет маршрута), не помечается published и не теряется:
 * quarantine с видимым кодом, incident и persistent degraded readiness. Сбой publish освобождает
 * claim и оставляет сообщение в outbox; пауза и backoff — забота DaemonLoop.
 */
final class RelayDaemon implements ProcessDaemon
{
    /** Подряд идущие ticks с redis_publish_failed; сбрасывается ticks без ошибки. */
    private int $publishFailures = 0;

    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly OutboxDelivery $delivery,
        private readonly ProcessPayloadCodec $codec,
        private readonly StageQueueMap $routes,
        private readonly WorkWakePublisher $publisher,
        private readonly DaemonPolicy $policy,
    ) {}

    public function kind(): DaemonKind
    {
        return DaemonKind::Relay;
    }

    public function tick(?Closure $heartbeat = null): DaemonTick
    {
        $boundary = new DaemonTransactionBoundary;
        $messages = $this->delivery->claim(OutboxKind::WorkWake);
        $published = 0;
        foreach ($messages as $index => $message) {
            try {
                DaemonStopRequested::checkpoint($heartbeat);
                $wake = $this->decode($message);
                if (is_string($wake)) {
                    $this->delivery->reject($message, $wake);
                    $boundary->assertClean();

                    continue;
                }
            } catch (\Throwable $failure) {
                $boundary->restore();
                $code = $failure instanceof DaemonStopRequested ? OutboxFailure::RelayStopped->value : OutboxFailure::RelayQuarantineFailed->value;
                $this->delivery->release($this->kind(), array_slice($messages, $index), $code);

                throw $failure;
            }
            try {
                $this->publisher->publish($wake);
            } catch (\PDOException|\LogicException $failure) {
                // Выбор очереди может обращаться к БД до отправки в Redis.
                $boundary->restore();
                $this->delivery->release($this->kind(), array_slice($messages, $index), OutboxFailure::RelayRouteFailed->value);

                throw $failure;
            } catch (\Throwable $failure) {
                $leaked = $boundary->restore();
                ProcessLog::daemonError(DaemonKind::Relay->value, DaemonErrorCode::RedisPublishFailed->value, $failure, ['message_id' => $message->messageId->value]);
                $this->delivery->release($this->kind(), array_slice($messages, $index), OutboxFailure::RedisPublishFailed->value);
                if ($leaked) {
                    throw new \LogicException('Daemon operation changed the transaction level.', previous: $failure);
                }
                $this->publishFailures++;

                return new DaemonTick($published, DaemonErrorCode::RedisPublishFailed->value);
            }
            try {
                $boundary->assertClean();
                if ($this->outbox->markPublished($message)) {
                    $published++;
                }
                $boundary->assertClean();
            } catch (\Throwable $failure) {
                // У текущего сообщения исход подтверждения неизвестен. Остаток не отправляли.
                $boundary->restore();
                $this->delivery->release($this->kind(), array_slice($messages, $index + 1), OutboxFailure::RelayMarkFailed->value);

                throw $failure;
            }
        }
        $this->publishFailures = 0;

        return $this->delivery->completed(OutboxKind::WorkWake, $published);
    }

    public function delayMs(DaemonTick $last): int
    {
        // Недоступный Redis: backoff, даже если часть batch уже опубликована.
        if ($last->errorCode === DaemonErrorCode::RedisPublishFailed->value) {
            return $this->policy->backoffJitteredMs($this->publishFailures);
        }

        return $last->processed > 0 ? 0 : random_int($this->policy->relayIdleMinMs, $this->policy->relayIdleMaxMs);
    }

    /** @return WorkWake|string wake либо quarantine-код сообщения, которое нельзя исполнить */
    private function decode(ClaimedOutboxMessage $message): WorkWake|string
    {
        $error = $this->delivery->envelopeError($message);
        if ($error !== null) {
            return $error;
        }
        try {
            $wake = $this->codec->decodeWorkWake($message->payload);
        } catch (\InvalidArgumentException) {
            return OutboxQuarantineCode::PAYLOAD_INVALID;
        }
        if (! $wake->envelope()->supported()) {
            return OutboxQuarantineCode::SCHEMA_UNSUPPORTED;
        }
        if ($wake->messageId->value !== $message->messageId->value) {
            return OutboxQuarantineCode::PAYLOAD_INVALID;
        }
        try {
            $this->routes->forStage($wake->stage);
        } catch (\LogicException) {
            return OutboxQuarantineCode::ROUTE_MISSING;
        }

        return $wake;
    }
}
