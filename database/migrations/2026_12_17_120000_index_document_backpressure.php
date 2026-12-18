<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;

require_once __DIR__.'/support/ConcurrentIndexes.php';

return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_documents_backpressure_idx' => "prc_documents (status, current_version_id)
                WHERE status IN ('downloaded', 'prepared') AND removed_at IS NULL
                  AND NOT failed_permanently AND deduplicated_by_document_id IS NULL",
        ];
    }
};
