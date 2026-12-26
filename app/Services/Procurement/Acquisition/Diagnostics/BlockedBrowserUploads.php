<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Diagnostics;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Database\SchemaTables;

/** Пробное чтение метаданных. Решение о дальнейшей судьбе результата принимает Process Core. */
final class BlockedBrowserUploads
{
    /** @return list<LedgerRow> */
    public function oldest(int $limit = 50): array
    {
        $tasks = SchemaTables::table('tasks');

        return LedgerRow::all(<<<SQL
            SELECT w.id AS work_id, w.stage, w.generation, w.reason_code, t.id AS task_id,
                t.context_payload->>'reading_key' AS reading_key, l.uploaded_blob_id,
                t.updated_at AS uploaded_at,
                w.reason_code='policy_review' AND t.updated_at<=clock_timestamp()-interval '14 days' AS escalate
            FROM prc_browsehub_task_links l
            JOIN prc_process_work w ON w.id=l.work_id
            JOIN {$tasks} t ON t.id=l.task_id
            WHERE l.is_active AND l.task_kind IN ('listing_csv','detail_part')
              AND w.state='blocked' AND t.status='uploaded'
            ORDER BY t.updated_at,t.id LIMIT ?
            SQL, [max(1, min(200, $limit))]);
    }
}
