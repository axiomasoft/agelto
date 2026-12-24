<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class CandidateAnalysisRepository
{
    public function lockDocument(int $versionId): ?LedgerRow
    {
        return LedgerRow::one('SELECT d.id,d.head_generation,d.current_version_id,d.platform_id,d.procurement_id FROM prc_documents d
            JOIN prc_document_versions v ON v.document_id=d.id WHERE v.id=? FOR UPDATE OF d', [$versionId]);
    }

    public function defaultBasis(int $versionId, bool $prepared): ?string
    {
        $row = LedgerRow::one('SELECT published_analysis_run_id,current_analysis_run_id FROM prc_document_versions WHERE id=?', [$versionId]);

        return $row?->nullableString('published_analysis_run_id') ?? ($prepared ? $row?->nullableString('current_analysis_run_id') : null);
    }

    public function lockVersion(int $versionId): ?LedgerRow
    {
        return LedgerRow::one('SELECT analysis_generation,published_analysis_run_id,current_analysis_run_id FROM prc_document_versions WHERE id=? FOR UPDATE', [$versionId]);
    }

    public function requestReason(ProcessUuid $id): ?LedgerRow
    {
        return LedgerRow::one('SELECT requested_reason FROM prc_analysis_runs WHERE id=?', [$id->value]);
    }

    public function lockPreparedBasis(ProcessUuid $basisId, int $versionId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT id FROM prc_analysis_runs WHERE id=? AND document_version_id=? AND representation_id IS NOT NULL FOR UPDATE',
            [$basisId->value, $versionId],
        );
    }

    public function lockPublishedBasis(ProcessUuid $basisId, int $versionId): ?LedgerRow
    {
        return LedgerRow::one("SELECT id FROM prc_analysis_runs WHERE id=? AND document_version_id=?
            AND publication_status='".PublicationStatus::Published->value."' FOR UPDATE", [$basisId->value, $versionId]);
    }

    public function platformCode(int $platformId): ?string
    {
        return LedgerRow::one('SELECT code FROM prc_platforms WHERE id=?', [$platformId])?->string('code');
    }

    public function pageCount(int $representationId): ?LedgerRow
    {
        return LedgerRow::one('SELECT page_count FROM prc_document_representations WHERE id = ?', [$representationId]);
    }
}
