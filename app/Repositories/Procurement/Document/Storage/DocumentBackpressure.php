<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\Config;

/** Один снимок на выдачу партии. Действующие аренды завершаются по обычному протоколу. */
final readonly class DocumentBackpressure
{
    private const string DOWNLOADED = "SELECT 1 FROM prc_documents d
        WHERE d.status='downloaded' AND d.current_version_id IS NOT NULL AND d.removed_at IS NULL
          AND NOT d.failed_permanently AND d.deduplicated_by_document_id IS NULL";

    private const string PREPARED = "SELECT 1 FROM prc_documents d
        JOIN prc_document_versions v ON v.id=d.current_version_id
        LEFT JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id
        WHERE d.status='prepared' AND d.removed_at IS NULL AND NOT d.failed_permanently
          AND d.deduplicated_by_document_id IS NULL
          AND (a.screening_disposition IS NULL
               OR (a.screening_disposition='extract' AND a.publication_status<>'published'))";

    public function paused(string $lane): bool
    {
        return $this->grantLimit($lane, 1, 0) === 0;
    }

    /** Место под результат каждой уже выданной работы учитывается только в её выходном буфере. */
    public function grantLimit(string $lane, int $requested, int $outstanding): int
    {
        if (! in_array($lane, ['download', 'prepare'], true)) {
            return $requested;
        }

        $download = $this->limit('download_bytes');
        $prepare = $this->limit('prepare_bytes');
        if ($prepare > 0 && ($download === 0 || $prepare <= $download)) {
            throw new \InvalidArgumentException('DOCUMENTS_PREPARE_STOP_BYTES must exceed a positive DOCUMENTS_DOWNLOAD_STOP_BYTES.');
        }

        $bytes = $lane === 'download' ? $download : $prepare;
        if ($bytes > 0 && $this->storageBytes() >= $bytes) {
            return 0;
        }

        $maxDownloaded = $this->limit('max_downloaded');
        if ($lane === 'download' && $maxDownloaded > 0) {
            $requested = min($requested, $maxDownloaded - $outstanding - $this->depth(self::DOWNLOADED, $maxDownloaded));
        }

        $maxPrepared = $this->limit('max_prepared');
        if ($maxPrepared > 0 && $requested > 0) {
            $free = $maxPrepared - $this->depth(self::PREPARED, $maxPrepared);
            if ($free === 0) {
                return 0;
            }
            if ($lane === 'prepare') {
                $requested = min($requested, $free - $outstanding);
            }
        }

        return max(0, $requested);
    }

    /** @return array{downloaded:int, prepared:int, durable_reserved_bytes:int} */
    public function usage(): array
    {
        return [
            'downloaded' => $this->depth(self::DOWNLOADED),
            'prepared' => $this->depth(self::PREPARED),
            'durable_reserved_bytes' => $this->storageBytes(),
        ];
    }

    private function depth(string $query, ?int $limit = null): int
    {
        return LedgerRow::one("SELECT count(*) AS depth FROM ($query LIMIT ?) AS buffer", [$limit])?->int('depth')
            ?? throw new \LogicException('Missing document buffer depth.');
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
