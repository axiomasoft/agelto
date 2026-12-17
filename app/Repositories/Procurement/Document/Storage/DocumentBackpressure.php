<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\Config;

/** Один снимок на выдачу партии. Действующие аренды завершаются по обычному протоколу. */
final readonly class DocumentBackpressure
{
    public function paused(string $lane): bool
    {
        if (! in_array($lane, ['download', 'prepare'], true)) {
            return false;
        }

        $download = $this->limit('download_bytes');
        $prepare = $this->limit('prepare_bytes');
        if ($prepare > 0 && ($download === 0 || $prepare <= $download)) {
            throw new \InvalidArgumentException('DOCUMENTS_PREPARE_STOP_BYTES must exceed a positive DOCUMENTS_DOWNLOAD_STOP_BYTES.');
        }

        $bytes = $lane === 'download' ? $download : $prepare;
        if ($bytes > 0 && $this->storageBytes() >= $bytes) {
            return true;
        }

        $maxDownloaded = $this->limit('max_downloaded');
        if ($lane === 'download' && $maxDownloaded > 0 && LedgerRow::one(
            "SELECT 1 FROM prc_documents d WHERE d.status='downloaded' AND d.current_version_id IS NOT NULL
              AND d.removed_at IS NULL AND NOT d.failed_permanently AND d.deduplicated_by_document_id IS NULL
              LIMIT 1 OFFSET ?", [$maxDownloaded - 1],
        ) !== null) {
            return true;
        }

        $maxPrepared = $this->limit('max_prepared');

        return $maxPrepared > 0 && LedgerRow::one(
            "SELECT 1 FROM prc_documents d
             JOIN prc_document_versions v ON v.id=d.current_version_id
             LEFT JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id
             WHERE d.status='prepared' AND d.removed_at IS NULL AND NOT d.failed_permanently
               AND d.deduplicated_by_document_id IS NULL
               AND (a.screening_disposition IS NULL
                    OR (a.screening_disposition='extract' AND a.publication_status<>'published'))
             LIMIT 1 OFFSET ?", [$maxPrepared - 1],
        ) !== null;
    }

    /** BrowseHub и вложения могут записываться в отдельные домены импорта. */
    private function storageBytes(): int
    {
        $row = LedgerRow::one("SELECT COALESCE(sum(d.accounted_durable_bytes + (
                SELECT COALESCE(sum(s.byte_upper_bound),0) FROM prc_storage_reservations s
                WHERE s.domain_id=d.id AND s.status IN ('reserved','writing','staged','cleaning')
            )),0)::bigint AS bytes
            FROM prc_storage_domains d WHERE d.domain_key IN (?,?) OR d.domain_key LIKE 'documents.import:%'",
            [Config::string('documents.download.durable_domain'), Config::string('documents.prepare.durable_domain')]);

        return $row?->int('bytes') ?? throw new \LogicException('Missing document storage usage.');
    }

    private function limit(string $key): int
    {
        $limit = Config::integer('documents.backpressure.'.$key);

        return $limit >= 0 ? $limit : throw new \InvalidArgumentException('Invalid documents.backpressure.'.$key);
    }
}
