<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Projection\PruneResult;
use App\Repositories\Procurement\Process\Projection\TransitionRetentionRepository;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Политика выбора устаревших transition events; удаляет только
 * ProjectionRetention, который сам проверяет receipts и fanout. Событие кандидат, если оно старше
 * срока и сущность не нуждается в истории: активные/нерешённые incidents, нетерминальные work,
 * runs с незакрытым discovery или нетерминальным required work не трогаются. По утверждённому
 * ADR 0012 последний tombstone-переход сущности старше TTL в transitions не удерживается
 * (актуальное состояние хранится в доменных таблицах). Operator audit живёт по audit_days.
 * Выбор bounded и детерминирован (occurred_at, event_id): повтор после crash безопасен.
 */
final readonly class RetentionService
{
    public function __construct(private RetentionPolicy $policy, private ProjectionPolicy $projection, private ProjectionRetention $retention,
        private TransitionRetentionRepository $transitions = new TransitionRetentionRepository,
    ) {}

    /**
     * @param  array{time: string, id: string}|null  $cursor
     * @return list<ProcessUuid>
     */
    public function candidates(DateTimeImmutable $now, ?int $limit = null, ?array &$cursor = null): array
    {
        $limit ??= $this->projection->pruneBatch;
        // Срок — ровно N суток по 24 ч от момента now (UTC), а не календарные месяцы и не wall-clock зоны с DST.
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $cutoff = $now->modify('-'.$this->policy->transitionDays.' days')->format('Y-m-d H:i:sP');
        $auditCutoff = $now->modify('-'.$this->policy->auditDays.' days')->format('Y-m-d H:i:sP');

        return $this->transitions->candidates($cutoff, $auditCutoff, $limit, $cursor);
    }

    /** @param array{time: string, id: string}|null $cursor */
    public function prune(DateTimeImmutable $now, ?array &$cursor = null): PruneResult
    {
        $next = $cursor;
        $candidates = $this->candidates($now, cursor: $next);
        $result = $candidates === [] ? new PruneResult(0, 0, false) : $this->retention->prune($candidates);
        if (! $result->deferredForMaintenance) {
            $cursor = $next;
        }

        return $result;
    }
}
