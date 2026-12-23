<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class WorkbookCursor
{
    /**
     * The callback may only write to core, on the same connection. Serialize
     * deliveries for this receipt and consumer, including the initial insert.
     *
     * @param  Closure(int):void  $deliver
     */
    public static function advance(int $version, string $receipt, string $consumer, int $count, Closure $deliver): int
    {
        if (! preg_match('~^[a-z][a-z0-9_.-]{0,60}/[a-zA-Z0-9_.-]{1,64}$~D', $consumer)) {
            throw new RuntimeException('A versioned consumer is required.');
        }

        return DB::transaction(static function () use ($version, $receipt, $consumer, $count, $deliver): int {
            $active = DB::table('prc_documents as d')
                ->join('prc_document_version_runtime_states as r', 'r.document_version_id', '=', 'd.current_version_id')
                ->where('d.current_version_id', $version)->whereNull('d.removed_at')
                ->where('r.namespace', DocumentIrProof::KEY)->whereNull('r.expires_at')->sharedLock()->value('r.payload');
            if ($receipt !== $active) {
                throw new RuntimeException('Workbook receipt revoked.');
            }
            $key = ['document_version_id' => $version, 'receipt_hash' => hash('sha256', $receipt), 'consumer' => $consumer];
            DB::table('prc_workbook_cursors')->insertOrIgnore($key + ['next_block' => 0]);
            $cursor = DB::table('prc_workbook_cursors')->where($key);
            $next = $cursor->lockForUpdate()->value('next_block');
            if (! is_int($next) || $next > $count) {
                throw new RuntimeException('Invalid workbook cursor.');
            }
            if ($next < $count) {
                $deliver($next);
                $cursor->update(['next_block' => ++$next]);
            }

            return $next;
        });
    }
}
