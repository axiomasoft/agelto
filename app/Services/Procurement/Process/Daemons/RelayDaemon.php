<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Execution\WorkWake;
use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Contracts\WorkWakePublisher;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Closure;
use Illuminate\Database\QueryException;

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
    /** Quarantined сообщение повторно рассматривается раз в час (после выкладки поддержки схемы). */
    private const int QUARANTINE_RETRY_SECONDS = 3600;

    /** Подряд идущие ticks с redis_publish_failed; сбрасывается ticks без ошибки. */
    private int $publishFailures = 0;

    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly IncidentRepository $incidents,
        private readonly ProcessPayloadCodec $codec,
        private readonly StageQueueMap $routes,
        private readonly WorkWakePublisher $publisher,
        private readonly ProcessTransaction $transaction,
        private readonly DaemonPolicy $policy,
    ) {}

    public function kind(): DaemonKind
    {
        return DaemonKind::Relay;
    }

    public function tick(?Closure $heartbeat = null): DaemonTick
    {
        $token = ProcessUuid::random();
        /** @var list<ClaimedOutboxMessage> $messages */
        $messages = $this->transaction->run(fn (): array => $this->outbox->claim(OutboxKind::WorkWake, $token, $this->policy->relayBatch, $this->policy->relayClaimSeconds));
        $published = 0;
        $error = null;
        foreach ($messages as $index => $message) {
            $heartbeat?->__invoke();
            $wake = $this->decode($message);
            if (is_string($wake)) {
                try {
                    $this->quarantine($message, $wake);
                } catch (\Throwable $failure) {
                    $this->release(array_slice($messages, $index), 'relay_quarantine_failed');

                    throw $failure;
                }

                continue;
            }
            try {
                $this->publisher->publish($wake);
            } catch (\Throwable $failure) {
                // Publish не состоялся: сообщение остаётся в outbox, остаток batch не держим claim-ом.
                ProcessLog::daemonError('relay', 'redis_publish_failed', $failure, ['message_id' => $message->messageId->value]);
                $this->release(array_slice($messages, $index), 'redis_publish_failed');
                $this->publishFailures++;

                return new DaemonTick($published, 'redis_publish_failed');
            }
            // Mark после publish: false означает takeover claim — duplicate допустим, mark чужого запрещён.
            try {
                if ($this->outbox->markPublished($message)) {
                    $published++;
                }
            } catch (\Throwable $failure) {
                $this->release(array_slice($messages, $index + 1), 'relay_mark_failed');

                throw $failure;
            }
        }
        // Redis publish в этом тике не падал: сбрасываем счётчик backoff независимо от quarantined-сообщений.
        $this->publishFailures = 0;
        if ($this->outbox->quarantinedCount(OutboxKind::WorkWake) > 0) {
            $error = 'outbox_quarantined';
        }

        return new DaemonTick($published, $error);
    }

    public function delayMs(DaemonTick $last): int
    {
        // Недоступный Redis: backoff, даже если часть batch уже опубликована.
        if ($last->errorCode === 'redis_publish_failed') {
            return $this->policy->backoffMs($this->publishFailures);
        }

        return $last->processed > 0 ? 0 : random_int($this->policy->relayIdleMinMs, $this->policy->relayIdleMaxMs);
    }

    /** @return WorkWake|string wake либо quarantine-код сообщения, которое нельзя исполнить */
    private function decode(ClaimedOutboxMessage $message): WorkWake|string
    {
        if ($message->payload->schemaVersion !== 1) {
            return OutboxRepository::QUARANTINE_PREFIX.'schema_unsupported';
        }
        try {
            $wake = $this->codec->decodeWorkWake($message->payload);
        } catch (\InvalidArgumentException) {
            return OutboxRepository::QUARANTINE_PREFIX.'payload_invalid';
        }
        if (! $wake->envelope()->supported()) {
            return OutboxRepository::QUARANTINE_PREFIX.'schema_unsupported';
        }
        try {
            $this->routes->forStage($wake->stage);
        } catch (\LogicException) {
            return OutboxRepository::QUARANTINE_PREFIX.'route_missing';
        }

        return $wake;
    }

    private function quarantine(ClaimedOutboxMessage $message, string $code): void
    {
        $ids = [ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random()];
        ProcessLog::quarantined($code, ['message_id' => $message->messageId->value]);
        $this->transaction->run(function () use ($message, $code, $ids): void {
            if (! $this->outbox->quarantine($message, $code, self::QUARANTINE_RETRY_SECONDS)) {
                return;
            }
            $this->incidents->open(
                fingerprint: ContentHash::of('outbox-quarantine:v1:work_wake:'.$code),
                scopeKey: 'outbox:work_wake',
                kind: 'outbox_quarantine',
                evidence: ['code' => $code, 'message_id' => $message->messageId->value],
                incidentId: $ids[0],
                eventId: $ids[1],
                projectionMessageId: $ids[2],
            );
        });
    }

    /** @param list<ClaimedOutboxMessage> $messages */
    private function release(array $messages, string $code): void
    {
        try {
            $this->outbox->releaseClaims($messages, $code);
        } catch (QueryException $exception) {
            // Claim истечёт сам; transient DB здесь не должна маскировать исходную причину publish.
            if (! DatabaseFailureClassifier::isTransient($exception)) {
                throw $exception;
            }
        }
    }
}
