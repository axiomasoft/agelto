<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Work;

use App\Dto\Procurement\Process\Execution\ClaimedOutboxMessage;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Единственный writer prc_process_outbox. Producers (enqueue*) требуют транзакцию вызывающего;
 * consumers (relay, feeder, projector) claim-ят только свой kind по token CAS в короткой tx и
 * выполняют side effects вне неё.
 */
final readonly class OutboxRepository
{
    // В конвертах только ключи и идентификаторы. Ограничиваем объём ещё до передачи пачки в PHP.
    private const int MAX_ENVELOPE_BYTES = 65_536;

    public function __construct(private ProcessPayloadCodec $codec) {}

    public function prunePublished(int $retentionDays, int $limit): int
    {
        if ($retentionDays < 1 || $limit < 1) {
            throw new \InvalidArgumentException('Outbox retention needs a positive age and batch limit.');
        }

        return $this->publishedBatch($retentionDays * 24, $limit, false);
    }

    public function publishedBatch(int $hours, int $limit, bool $dryRun): int
    {
        if ($hours < 0 || $limit < 1) {
            throw new \InvalidArgumentException('Invalid outbox retention.');
        }

        $picked = <<<'SQL'
            SELECT message_id FROM prc_process_outbox
            WHERE published_at IS NOT NULL
              AND published_at < (SELECT clock_timestamp() - make_interval(hours => ?::int))
            ORDER BY published_at, message_id LIMIT ?
            SQL;
        if ($dryRun) {
            return count(DB::select($picked, [$hours, $limit]));
        }

        return DB::delete("WITH picked AS ({$picked} FOR UPDATE SKIP LOCKED)
            DELETE FROM prc_process_outbox o USING picked WHERE o.message_id = picked.message_id
            AND o.published_at IS NOT NULL", [$hours, $limit]);
    }

    /**
     * Wake одной delivery generation: dedup `wake:<work>:<dispatch_generation>`; конфликт — ошибка,
     * два wake одного admission невозможны. Задержка считается от DB clock.
     */
    public function enqueueWorkWake(ProcessUuid $messageId, WorkId $workId, DeliveryGeneration $dispatchGeneration, StageCode $stage, float $delaySeconds = 0.0): void
    {
        CallerTransaction::require('Work wake outbox insert');
        if ($delaySeconds < 0) {
            throw new \InvalidArgumentException('Wake delay cannot be negative.');
        }
        $payload = $this->codec->encodeWorkWake($workId, $dispatchGeneration, $messageId, $stage);
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at)
             VALUES (?, ?, 'work_wake', ?::jsonb, ?, clock_timestamp() + make_interval(secs => ?))",
            [$messageId->value, 'wake:'.$workId->value->value.':'.$dispatchGeneration->value, $payload->json, $payload->schemaVersion, $delaySeconds],
        );
    }

    /**
     * Coalesced feeder wake lane: dedup `feed:<lane_key>:<epoch_second/5>` по DB
     * clock, ON CONFLICT DO NOTHING — 0 вставленных строк означает успешное coalescing, даже если
     * существующий wake уже опубликован; periodic feed tick остаётся safety net.
     */
    public function enqueueFeederWake(ProcessUuid $messageId, string $laneKey): void
    {
        CallerTransaction::require('Feeder wake outbox insert');
        $payload = $this->codec->encodeFeederWake($laneKey);
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at)
             VALUES (?, 'feed:' || ? || ':' || floor(extract(epoch FROM clock_timestamp()) / 5)::bigint, 'feeder_wake', ?::jsonb, ?, clock_timestamp())
             ON CONFLICT (dedup_key) DO NOTHING",
            [$messageId->value, $laneKey, $payload->json, $payload->schemaVersion],
        );
    }

    /**
     * Non-coalescing work-scoped feeder wake: cannot be swallowed by a concurrent 5-second lane
     * bucket wake while still routing through FeederDaemon and AdmissionRepository fencing.
     */
    public function enqueueWorkFeederWake(ProcessUuid $messageId, string $laneKey, WorkId $workId): void
    {
        CallerTransaction::require('Work-scoped feeder wake outbox insert');
        $payload = $this->codec->encodeFeederWake($laneKey, $workId);
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at)
             VALUES (?, ?, 'feeder_wake', ?::jsonb, ?, clock_timestamp())",
            [$messageId->value, 'feed:work:'.$workId->value->value.':'.$messageId->value, $payload->json, $payload->schemaVersion],
        );
    }

    /**
     * Token claim только СВОЕГО kind: один statement, `FOR UPDATE SKIP LOCKED` на
     * bounded batch, expired claim забирается заново. Side effects consumer выполняет после commit
     * claim; чужой kind не затрагивается никогда. Сообщения возвращаются в порядке available_at.
     *
     * @return list<ClaimedOutboxMessage>
     */
    public function claim(OutboxKind $kind, ProcessUuid $token, int $limit, int $claimSeconds): array
    {
        if ($limit < 1 || $claimSeconds < 1) {
            throw new \InvalidArgumentException('Outbox claim needs a positive batch and claim duration.');
        }
        // Кандидаты материализуются один раз: `UPDATE … WHERE id IN (SELECT … LIMIT n)` пересканирует
        // подзапрос и под конкуренцией может обновить больше n строк (Halloween/self-modified skip).
        $rows = LedgerRow::all(
            'WITH picked AS MATERIALIZED (
                 SELECT message_id FROM prc_process_outbox
                 WHERE kind = ? AND published_at IS NULL AND available_at <= clock_timestamp()
                   AND (claim_until IS NULL OR claim_until <= clock_timestamp())
                 ORDER BY available_at, message_id LIMIT ? FOR UPDATE SKIP LOCKED
             ), claimed AS (
                 UPDATE prc_process_outbox o
                 SET claim_token = ?, claim_until = clock_timestamp() + make_interval(secs => ?), attempts = attempts + 1
                 FROM picked
                 WHERE o.message_id = picked.message_id
                 RETURNING o.message_id, o.kind, o.payload, o.payload_schema_version, o.attempts, o.available_at
             )
             SELECT message_id, kind, payload_schema_version, attempts,
                    CASE WHEN octet_length(payload::text) <= ? THEN payload::text END AS payload
             FROM claimed ORDER BY available_at, message_id',
            [$kind->value, $limit, $token->value, $claimSeconds, self::MAX_ENVELOPE_BYTES],
        );

        return array_map(static function (LedgerRow $row) use ($token): ClaimedOutboxMessage {
            // В БД payload NOT NULL. При превышении лимита оригинал остаётся в outbox для разбора.
            $payload = $row->nullableString('payload');

            return new ClaimedOutboxMessage(
                messageId: new ProcessUuid($row->string('message_id')),
                kind: OutboxKind::from($row->string('kind')),
                payload: new VersionedPayload($payload, $payload === null ? null : $row->int('payload_schema_version')),
                claimToken: $token,
                attempts: $row->int('attempts'),
            );
        }, $rows);
    }

    /**
     * CAS mark после успешного publish: только держатель текущего claim token. Consumer, чей claim
     * перехвачен, ничего не помечает; false — сообщение будет доставлено повторно (duplicate допустим).
     */
    public function markPublished(ClaimedOutboxMessage $message): bool
    {
        return DB::update(
            'UPDATE prc_process_outbox SET published_at = clock_timestamp(), claim_token = NULL, claim_until = NULL, last_error_code = NULL
             WHERE message_id = ? AND kind = ? AND published_at IS NULL AND claim_token = ?',
            [$message->messageId->value, $message->kind->value, $message->claimToken->value],
        ) === 1;
    }

    /** @param list<ClaimedOutboxMessage> $messages */
    public function markPublishedBatch(array $messages): int
    {
        return $this->updateClaims(
            messages: $messages,
            assignments: 'published_at = clock_timestamp(), claim_token = NULL, claim_until = NULL, last_error_code = NULL',
        );
    }

    /** @param list<ClaimedOutboxMessage> $messages */
    public function releaseClaims(array $messages, string $errorCode): void
    {
        // При повторном захвате сигнал об остановке или сбой соседа не снимает карантин.
        $this->updateClaims(
            messages: $messages,
            assignments: 'claim_token = NULL, claim_until = NULL,
                last_error_code = CASE WHEN starts_with(last_error_code, ?) THEN last_error_code ELSE ? END',
            bindings: [self::QUARANTINE_PREFIX, $errorCode],
        );
    }

    /**
     * Сохраняет CAS для каждого сообщения, в том числе если переданы разные kind или токены.
     *
     * @param  list<ClaimedOutboxMessage>  $messages
     * @param  list<string>  $bindings
     */
    private function updateClaims(array $messages, string $assignments, array $bindings = []): int
    {
        if ($messages === []) {
            return 0;
        }
        $groups = [];
        foreach ($messages as $message) {
            $groups[$message->kind->value][$message->claimToken->value][] = $message->messageId->value;
        }
        $filters = [];
        foreach ($groups as $kind => $claims) {
            foreach ($claims as $token => $ids) {
                $filters[] = '(message_id = ANY(?::uuid[]) AND kind = ? AND claim_token = ?)';
                array_push($bindings, '{'.implode(',', $ids).'}', $kind, $token);
            }
        }

        return DB::update(
            "UPDATE prc_process_outbox SET {$assignments} WHERE published_at IS NULL AND (".implode(' OR ', $filters).')',
            $bindings,
        );
    }

    /**
     * Сообщение, которое этот consumer не умеет исполнить (неподдерживаемая schema, нет маршрута):
     * остаётся unpublished с видимым кодом и откладывается, а не помечается published и не теряется.
     */
    public function quarantine(ClaimedOutboxMessage $message, string $errorCode, int $retrySeconds): bool
    {
        return $this->defer($message, $errorCode, $retrySeconds);
    }

    /** Count a failed application only while this consumer owns the unpublished projection. */
    public function recordProjectionFailure(ClaimedOutboxMessage $message): ?int
    {
        return LedgerRow::one(
            'UPDATE prc_process_outbox SET apply_failures = apply_failures + 1
             WHERE message_id = ? AND kind = ? AND published_at IS NULL AND claim_token = ?
             RETURNING apply_failures',
            [$message->messageId->value, OutboxKind::Projection->value, $message->claimToken->value],
        )?->int('apply_failures');
    }

    /**
     * Временная отсрочка не создаёт и не снимает карантин. При повторной проверке
     * сообщение покидает карантин только после успешного подтверждения.
     */
    public function defer(ClaimedOutboxMessage $message, string $code, int $delaySeconds): bool
    {
        return DB::update(
            'UPDATE prc_process_outbox
             SET claim_token = NULL, claim_until = NULL,
                 last_error_code = CASE WHEN starts_with(last_error_code, ?) AND NOT ?::boolean THEN last_error_code ELSE ? END,
                 available_at = clock_timestamp() + make_interval(secs => ?)
             WHERE message_id = ? AND kind = ? AND published_at IS NULL AND claim_token = ?',
            [self::QUARANTINE_PREFIX, str_starts_with($code, self::QUARANTINE_PREFIX), $code, $delaySeconds,
                $message->messageId->value, $message->kind->value, $message->claimToken->value],
        ) === 1;
    }

    /** Код ошибки quarantine всегда начинается с этого префикса: retry publish его не использует. */
    public const string QUARANTINE_PREFIX = 'quarantined_';

    /** Для heartbeat достаточно первой строки, даже когда в карантине вся пачка. */
    public function hasQuarantined(OutboxKind $kind): bool
    {
        return $this->quarantined($kind)->exists();
    }

    public function quarantinedCount(OutboxKind $kind): int
    {
        return $this->quarantined($kind)->count();
    }

    private function quarantined(OutboxKind $kind): Builder
    {
        return DB::table('prc_process_outbox')
            ->where('kind', $kind->value)
            ->whereNull('published_at')
            ->whereRaw('starts_with(last_error_code, ?)', [self::QUARANTINE_PREFIX]);
    }

    /** Возраст самого раннего готового unpublished сообщения kind (lag для readiness), null — очередь пуста. */
    public function lagSeconds(OutboxKind $kind): ?int
    {
        return LedgerRow::one(
            'SELECT floor(extract(epoch FROM clock_timestamp() - min(available_at)))::bigint AS lag
             FROM prc_process_outbox WHERE kind = ? AND published_at IS NULL AND available_at <= clock_timestamp()',
            [$kind->value],
        )?->nullableInt('lag');
    }

    /**
     * При освобождении running-слота мгновенно пробуждает самую раннюю отложенную (CapacityWait)
     * work_wake задачу в этом parent lane, все требуемые lanes которой имеют свободный running-слот.
     * Не берёт дополнительных row locks и не создаёт дублирующих outbox-сообщений.
     */
    public function wakeAdmittedForLane(string $parentLaneId): int
    {
        CallerTransaction::require('Admitted work wake');

        return DB::update(
            <<<'SQL'
            WITH lane_running AS (
                SELECT l.id AS lane_id, l.max_running,
                       count(rr.work_id) AS running
                FROM prc_process_lanes l
                LEFT JOIN prc_process_reservations rr ON rr.lane_id = l.id AND rr.state = 'running'
                WHERE l.id = ? OR l.parent_lane_id = ?
                GROUP BY l.id, l.max_running
            )
            UPDATE prc_process_outbox o
            SET available_at = clock_timestamp()
            WHERE o.message_id = (
                SELECT o2.message_id
                FROM prc_process_reservations r
                JOIN prc_process_work w ON w.id = r.work_id
                JOIN prc_process_outbox o2
                  ON o2.dedup_key = 'wake:' || w.id::text || ':' || w.dispatch_generation::text
                 AND o2.kind = 'work_wake'
                 AND o2.published_at IS NULL
                 AND o2.available_at > clock_timestamp()
                 AND starts_with(o2.last_error_code, ?) IS NOT TRUE
                 AND (o2.claim_until IS NULL OR o2.claim_until <= clock_timestamp())
                WHERE r.lane_id = ?
                  AND r.state = 'admitted'
                  AND w.state = 'admitted'
                  AND w.dispatch_claim_until > clock_timestamp()
                  AND NOT EXISTS (
                      SELECT 1
                      FROM prc_process_reservations wr
                      JOIN lane_running lr ON lr.lane_id = wr.lane_id
                      WHERE wr.work_id = w.id
                        AND lr.running >= lr.max_running
                  )
                ORDER BY o2.available_at, o2.message_id
                LIMIT 1
            )
              AND o.published_at IS NULL
              AND o.available_at > clock_timestamp()
              AND starts_with(o.last_error_code, ?) IS NOT TRUE
            SQL,
            [$parentLaneId, $parentLaneId, self::QUARANTINE_PREFIX, $parentLaneId, self::QUARANTINE_PREFIX],
        );
    }

    /** Projection intent события: dedup `project:<event_id>`, конфликт — ошибка, не coalescing. */
    public function enqueueProjection(ProcessUuid $messageId, ProcessUuid $eventId): void
    {
        CallerTransaction::require('Projection outbox insert');
        DB::insert(
            "INSERT INTO prc_process_outbox (message_id, dedup_key, kind, payload, payload_schema_version, available_at)
             VALUES (?, ?, 'projection', ?::jsonb, 1, clock_timestamp())",
            [$messageId->value, 'project:'.$eventId->value, json_encode(['event_id' => $eventId->value], JSON_THROW_ON_ERROR)],
        );
    }
}
