<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;

/**
 * Краткоживущий снимок на время проверки байтов. При обычном ремонте резерв проходит
 * transferred → writing → transferred без изменения deletion_generation и verified_at.
 * xmin отличает транзакции, ctid — обновления строки в пределах одной транзакции.
 * Перемещение строки тоже отменяет попытку. Эти значения не сохраняются в каталоге.
 */
final class RetentionStorageSnapshot
{
    /** b, s — исходный объект и резерв. rb, rs — проверяемое представление и его резерв. */
    public const string REVISION_SQL = <<<'SQL'
        jsonb_build_array(b.xmin::text, b.ctid::text, s.xmin::text, s.ctid::text,
                          rb.xmin::text, rb.ctid::text, rs.xmin::text, rs.ctid::text)
        SQL;

    /** Вызывается после блокировки доменов, документов и их версий в обоих сценариях очистки. */
    public static function lock(ProcessUuid $original, ?ProcessUuid $representation, ?ProcessUuid $archive = null): void
    {
        CallerTransaction::require('Retention storage locks');
        $ids = [$original->value, $representation?->value, $archive?->value];
        LedgerRow::all('SELECT id FROM prc_document_blobs WHERE id IN (?,?,?) ORDER BY id FOR UPDATE', $ids);
        LedgerRow::all('SELECT id FROM prc_storage_reservations WHERE id IN (?,?,?) ORDER BY id FOR UPDATE', $ids);
    }
}
