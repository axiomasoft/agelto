<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Work;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Services\Procurement\Process\Execution\SchemaSupportedStages;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Одна выборка для массового повтора и повторной проверки под блокировкой исходной работы. */
final class FailedItemRetryQuery
{
    public static function unretried(): Builder
    {
        return DB::table('prc_process_work as w')
            ->where('w.state', WorkState::FailedItem->value)
            ->whereNotExists(static function (Builder $successor): void {
                // История переходов очищается. Связь с исходной работой остаётся в identity
                // преемника, в том числе после его завершения или смены head.
                $successor->selectRaw('1')
                    ->from('prc_process_work as s')
                    ->whereColumn('s.stage', 'w.stage')
                    ->where(static function (Builder $owner): void {
                        // По CHECK у работы заполнен ровно один из индексированных FK владельца.
                        foreach (SchemaSupportedStages::OWNER_COLUMNS as $column) {
                            $owner->orWhereColumn('s.'.$column, 'w.'.$column);
                        }
                    })
                    ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
            });
    }
}
