<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** Освобождает ссылку только после замены. Физические объекты обрабатывает DocumentStorageReconciler. */
final readonly class RepresentationRetentionRepository
{
    public function __construct(private StorageCapacityRepository $capacity, private ProcessTransaction $transactions, private BlobStore $blobs) {}

    /** @return list<LedgerRow> */
    public function candidates(int $days, int $limit): array
    {
        return LedgerRow::all('SELECT * FROM prc_expirable_representations(?) ORDER BY id LIMIT ?', [$days, $limit]);
    }

    public function retire(LedgerRow $row, int $days): bool
    {
        if (! Config::boolean('documents.retention.representations_enabled') || $days !== Config::integer('documents.retention.representation_days')) {
            throw new \LogicException('Очистка представлений выключена или срок изменился.');
        }

        $live = LedgerRow::one("SELECT b.*,encode(b.content_hash,'hex') AS hash
            FROM prc_document_versions v JOIN prc_analysis_runs a ON a.id=v.published_analysis_run_id
            JOIN prc_document_representations r ON r.id=a.representation_id
            JOIN prc_document_blobs b ON b.id=r.blob_id AND b.deletion_marked_at IS NULL
            WHERE v.id=? AND a.id=v.current_analysis_run_id", [$row->int('version_id')]);
        if ($live === null) {
            return false;
        }
        $replacement = ArtifactRepository::reference($live);
        $this->blobs->verifyBlobReference($replacement);

        return $this->transactions->run(function () use ($row, $days, $replacement): bool {
            $id = $row->int('id');
            $this->capacity->lockDomains([new ProcessUuid($row->string('domain_id')), $replacement->domainId]);
            LedgerRow::one('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$row->int('document_id')]);
            LedgerRow::one('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$row->int('version_id')]);
            LedgerRow::all('SELECT id FROM prc_document_blobs WHERE id IN (?,?) ORDER BY id FOR UPDATE', [$row->string('blob_id'), $replacement->id->value]);
            LedgerRow::one('SELECT id FROM prc_document_representations WHERE id=? FOR UPDATE', [$id]);
            DB::selectOne("SELECT set_config('agelto.retire_representation',?,true), set_config('agelto.representation_days',?,true)", [(string) $id, (string) $days]);

            return DB::delete('DELETE FROM prc_document_representations r USING prc_expirable_representations(?) x
                WHERE r.id=? AND x.id=r.id AND x.blob_id=? AND x.document_id=? AND x.version_id=? AND x.domain_id=?
                    AND EXISTS (SELECT FROM prc_document_versions v JOIN prc_analysis_runs a ON a.id=v.published_analysis_run_id
                        JOIN prc_document_representations rep ON rep.id=a.representation_id
                        WHERE v.id=x.version_id AND rep.blob_id=?)',
                [$days, $id, $row->string('blob_id'), $row->int('document_id'), $row->int('version_id'), $row->string('domain_id'), $replacement->id->value]) === 1;
        });
    }
}
