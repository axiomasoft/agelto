<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Execution\OutboxQuarantineCode;
use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Delivery\OutboxFailure;
use App\Enums\Procurement\Process\Governance\DaemonErrorCode;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Process\Projection\ProjectionPolicy;

/** Общие границы транзакций для трёх потребителей outbox. Обработка пачки идёт вне захвата. */
final readonly class OutboxDelivery
{
    private const int WAKE_RETRY_SECONDS = 3600;

    private const int MAX_APPLY_ATTEMPTS = 5;

    public const string PROJECTION_APPLY_FAILED = OutboxFailure::ProjectionApplyFailed->value;

    public function __construct(
        private OutboxRepository $outbox,
        private IncidentRepository $incidents,
        private ProcessTransaction $transaction,
        private DaemonPolicy $policy,
        private ProjectionPolicy $projection,
    ) {}

    /** @return list<ClaimedOutboxMessage> */
    public function claim(OutboxKind $kind): array
    {
        [$limit, $seconds] = match ($kind) {
            OutboxKind::WorkWake => [$this->policy->relayBatch, $this->policy->relayClaimSeconds],
            OutboxKind::FeederWake => [$this->policy->feedWakeBatch, $this->policy->feedClaimSeconds],
            OutboxKind::Projection => [$this->policy->projectBatch, $this->policy->projectClaimSeconds],
        };
        $token = ProcessUuid::random();

        return $this->transaction->run(fn (): array => $this->outbox->claim($kind, $token, $limit, $seconds));
    }

    public function envelopeError(ClaimedOutboxMessage $message): ?string
    {
        return match (true) {
            $message->payload->json === null => OutboxQuarantineCode::PAYLOAD_TOO_LARGE,
            $message->payload->schemaVersion !== 1 => OutboxQuarantineCode::SCHEMA_UNSUPPORTED,
            default => null,
        };
    }

    public function completed(OutboxKind $kind, int $processed): DaemonTick
    {
        return new DaemonTick($processed, $this->outbox->hasQuarantined($kind) ? DaemonErrorCode::OutboxQuarantined->value : null);
    }

    /**
     * Повторный сбой при освобождении не должен скрыть причину остановки.
     * При потере соединения захваты станут доступны после истечения срока.
     *
     * @param  list<ClaimedOutboxMessage>  $messages
     */
    public function release(DaemonKind $daemon, array $messages, string $code): void
    {
        try {
            $this->outbox->releaseClaims($messages, $code);
        } catch (\Throwable $failure) {
            ProcessLog::daemonError($daemon->value, 'release_claim_failed', $failure);
        }
    }

    /**
     * Ошибки применения проекции сначала откладывают сообщение. При достижении лимита
     * счётчик, карантин и инцидент фиксируются одной транзакцией с неизменными UUID.
     */
    public function reject(ClaimedOutboxMessage $message, string $reason, ?ProcessUuid $eventId = null): void
    {
        $projection = $message->kind === OutboxKind::Projection;
        $code = OutboxQuarantineCode::forMessage($reason, $projection)->value;
        $delay = $projection ? $this->projection->quarantineRetrySeconds : self::WAKE_RETRY_SECONDS;
        $fingerprint = ContentHash::of('outbox-quarantine:v1:'.$message->kind->value.':'.($projection ? $reason : $code));
        $ids = [
            'incidentId' => ProcessUuid::random(),
            'eventId' => ProcessUuid::random(),
            'projectionMessageId' => ProcessUuid::random(),
        ];

        $held = $this->transaction->run(function () use ($message, $code, $reason, $eventId, $delay, $fingerprint, $projection, $ids): bool {
            $applyFailure = $projection && $reason === OutboxQuarantineCode::APPLY_FAILED;
            if ($applyFailure && ! $this->recordProjectionFailure($message)) {
                return false;
            }
            if (! $this->outbox->quarantine($message, $code, $delay)) {
                return false;
            }
            $this->incidents->open(
                fingerprint: $fingerprint,
                scopeKey: 'outbox:'.$message->kind->value,
                kind: $projection && ! $applyFailure ? 'projection_schema_error' : 'outbox_quarantine',
                evidence: ['code' => $code, 'message_id' => $message->messageId->value, ...($eventId === null ? [] : ['event_id' => $eventId->value])],
                incidentId: $ids['incidentId'],
                eventId: $ids['eventId'],
                projectionMessageId: $ids['projectionMessageId'],
            );

            return true;
        });
        if ($held) {
            ProcessLog::quarantined($code, ['message_id' => $message->messageId->value]);
        }
    }

    /** Возвращает true, когда попытки исчерпаны и нужно открыть инцидент. */
    private function recordProjectionFailure(ClaimedOutboxMessage $message): bool
    {
        $failures = $this->outbox->recordProjectionFailure($message);
        if ($failures === null) {
            return false;
        }
        if ($failures >= self::MAX_APPLY_ATTEMPTS) {
            return true;
        }

        $this->outbox->defer(
            message: $message,
            code: self::PROJECTION_APPLY_FAILED,
            delaySeconds: intdiv($this->policy->backoffMs($failures), 1000),
        );

        return false;
    }
}
