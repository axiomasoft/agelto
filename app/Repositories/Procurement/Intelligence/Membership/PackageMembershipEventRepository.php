<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Telemetry\LogChannel;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Append-only хранилище событий членства корневых документов в пакете (`intel_package_membership_events`, D05 / S11 §3).
 *
 * Запись всегда выполняется на внешнем подключении `intel` строго после commit основной транзакции `pgsql`
 * (`DB::afterCommit`) в режиме fail-open: недоступность `agelto_intel` или отсутствующая партиция логируется
 * и учитывается счётчиком отказов, но не срывает `detail` и `download`.
 */
final class PackageMembershipEventRepository
{
    private const int CHUNK_SIZE = 500;

    private static int $writeFailureCount = 0;

    public function __construct(
        private readonly string $connection = 'intel',
    ) {}

    /**
     * Регистрирует fail-open запись батча событий строго после commit текущей транзакции `pgsql`.
     *
     * @param  list<MembershipEvent>  $events
     */
    public function scheduleAfterCommit(array $events): void
    {
        if ($events === []) {
            return;
        }

        DB::afterCommit(function () use ($events): void {
            $this->recordBatchFailOpen($events);
        });
    }

    /**
     * Записывает батч append-only событий в `intel.intel_package_membership_events` в режиме fail-open.
     *
     * @param  list<MembershipEvent>  $events
     */
    public function recordBatchFailOpen(array $events): bool
    {
        if ($events === []) {
            return true;
        }

        try {
            $connection = DB::connection($this->connection);

            foreach (array_chunk($events, self::CHUNK_SIZE) as $chunk) {
                $placeholders = [];
                $bindings = [];

                foreach ($chunk as $event) {
                    $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                    $bindings[] = $event->epochMonth;
                    $bindings[] = $event->subjectKind->value;
                    $bindings[] = $event->subjectId;
                    $bindings[] = $event->tenantId;
                    $bindings[] = $event->documentId;
                    $bindings[] = $event->documentVersionId;
                    $bindings[] = $event->eventKind->value;
                    $bindings[] = $event->contentHash;
                    $bindings[] = $event->sourceRevisionRef;
                    $bindings[] = CarbonImmutable::instance($event->observedAt)->utc()->format('Y-m-d H:i:s.u+00:00');
                }

                $sql = 'INSERT INTO intel_package_membership_events '
                    .'(epoch_month, subject_kind_id, subject_id, tenant_id, document_id, document_version_id, event_kind_id, content_hash, source_revision_ref, observed_at) '
                    .'VALUES '.implode(', ', $placeholders);

                $connection->insert($sql, $bindings);
            }

            return true;
        } catch (\Throwable $failure) {
            self::$writeFailureCount++;
            $this->logWriteFailure($events, $failure);

            return false;
        }
    }

    /**
     * Восстанавливает состав корневых документов пакета на момент `$asOf` (включительно).
     *
     * Соблюдает инвариант v1 `tenant_id IS NULL`. При переданном `$epochMonth` использует
     * partition pruning по конкретной месячной партиции.
     *
     * @return list<PackageDocumentMember>
     */
    public function membershipAsOf(
        int $procurementId,
        DateTimeImmutable $asOf,
        ?string $epochMonth = null,
        SubjectKindCode $subjectKind = SubjectKindCode::Procurement,
    ): array {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }

        $asOfLiteral = CarbonImmutable::instance($asOf)->utc()->format('Y-m-d H:i:s.u+00:00');
        $bindings = [
            $subjectKind->value,
            $procurementId,
            $asOfLiteral,
        ];

        $epochFilter = '';
        if ($epochMonth !== null) {
            if (preg_match('/^\d{4}-\d{2}-01$/D', $epochMonth) !== 1) {
                throw new InvalidArgumentException("epochMonth must be YYYY-MM-01, got '{$epochMonth}'.");
            }
            $epochFilter = 'AND epoch_month = ?';
            $bindings[] = $epochMonth;
        }

        $bindings[] = MembershipEventKind::Removed->value;

        $rows = DB::connection($this->connection)->select(<<<SQL
            WITH ranked AS (
                SELECT
                    id,
                    document_id,
                    document_version_id,
                    content_hash,
                    event_kind_id,
                    source_revision_ref,
                    observed_at,
                    ROW_NUMBER() OVER (
                        PARTITION BY document_id
                        ORDER BY observed_at DESC, id DESC
                    ) AS rn,
                    FIRST_VALUE(document_version_id) OVER (
                        PARTITION BY document_id
                        ORDER BY (document_version_id IS NULL), observed_at DESC, id DESC
                    ) AS effective_document_version_id,
                    FIRST_VALUE(content_hash) OVER (
                        PARTITION BY document_id
                        ORDER BY (content_hash IS NULL), observed_at DESC, id DESC
                    ) AS effective_content_hash
                FROM intel_package_membership_events
                WHERE subject_kind_id = ?
                  AND subject_id = ?
                  AND tenant_id IS NULL
                  AND observed_at <= ?
                  {$epochFilter}
            )
            SELECT
                id,
                document_id,
                COALESCE(document_version_id, effective_document_version_id) AS document_version_id,
                COALESCE(content_hash, effective_content_hash) AS content_hash,
                event_kind_id,
                source_revision_ref,
                observed_at
            FROM ranked
            WHERE rn = 1
              AND event_kind_id <> ?
            ORDER BY document_id ASC
            SQL, $bindings);

        $members = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $attrs = get_object_vars($row);
            $id = $attrs['id'] ?? null;
            $documentId = $attrs['document_id'] ?? null;
            $versionId = $attrs['document_version_id'] ?? null;
            $contentHash = $attrs['content_hash'] ?? null;
            $eventKindId = $attrs['event_kind_id'] ?? null;
            $sourceRevisionRef = $attrs['source_revision_ref'] ?? null;
            $observedAt = $attrs['observed_at'] ?? null;

            if (! is_int($id) && ! is_string($id)) {
                continue;
            }
            if (! is_int($documentId) && ! is_string($documentId)) {
                continue;
            }
            if (! is_int($eventKindId) && ! is_string($eventKindId)) {
                continue;
            }
            if (! is_string($observedAt)) {
                continue;
            }

            $members[] = new PackageDocumentMember(
                documentId: (int) $documentId,
                documentVersionId: (is_int($versionId) || is_string($versionId)) ? (int) $versionId : null,
                contentHash: is_string($contentHash) ? trim($contentHash) : null,
                lastEventKind: MembershipEventKind::from((int) $eventKindId),
                lastObservedAt: CarbonImmutable::parse($observedAt, 'UTC')->utc()->toDateTimeImmutable(),
                sourceRevisionRef: is_string($sourceRevisionRef) ? $sourceRevisionRef : null,
                lastEventId: (int) $id,
            );
        }

        return $members;
    }

    public static function writeFailureCount(): int
    {
        return self::$writeFailureCount;
    }

    public static function resetWriteFailureCount(): void
    {
        self::$writeFailureCount = 0;
    }

    /**
     * @param  list<MembershipEvent>  $events
     */
    private function logWriteFailure(array $events, \Throwable $failure): void
    {
        $subjectIds = [];
        foreach ($events as $event) {
            $subjectIds[$event->subjectId] = true;
            if (count($subjectIds) >= 10) {
                break;
            }
        }

        $context = [
            'connection' => $this->connection,
            'event_count' => count($events),
            'subject_ids' => array_keys($subjectIds),
            'exception' => $failure::class,
        ];

        $sqlState = $this->extractSqlState($failure);
        if ($sqlState !== null) {
            $context['sqlstate'] = $sqlState;
        }

        try {
            LogChannel::Procurement->warning('intel.package_membership.write_failed', $context);
        } catch (\Throwable) {
            // Fail-open telemetry must never break the committed pgsql flow.
        }
    }

    private function extractSqlState(\Throwable $failure): ?string
    {
        if ($failure instanceof QueryException) {
            $state = $failure->errorInfo[0] ?? $failure->getCode();
            if (is_string($state) && strlen($state) === 5) {
                return $state;
            }
        }
        if ($failure instanceof \PDOException) {
            $state = $failure->errorInfo[0] ?? $failure->getCode();
            if (is_string($state) && strlen($state) === 5) {
                return $state;
            }
        }

        return null;
    }
}
