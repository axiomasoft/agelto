<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use Illuminate\Support\Facades\DB;

class TransitionStorage
{
    /** A partitioned ledger may only be retired through the checkpoint and cold archive hook. */
    public function allowsLegacyPrune(): bool
    {
        return DB::scalar(<<<'SQL'
            SELECT relkind='r' AND NOT relispartition FROM pg_class
            WHERE oid=to_regclass('prc_process_transitions')
            SQL) === true;
    }
}
