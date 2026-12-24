<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class DocumentAccessReadRepository
{
    // Read committed settings also at the physical transfer boundary. A long-lived
    // worker's settings instance may predate a pause in another process.
    public const string AUTOMATIC_SWITCH_SQL = <<<'SQL'
        EXISTS (SELECT 1 FROM prc_settings WHERE "group"='pipeline_concurrency'
            AND name='auto_analysis_enabled' AND payload::text='true')
        SQL;

    public const string DOWNLOAD_UNPAUSED_SQL = <<<'SQL'
        NOT EXISTS (SELECT 1 FROM prc_control_scopes
            WHERE scope_key IN ('system','documents','documents:stage:download','documents:stage:prepare',
                'documents:stage:screening','documents:stage:extraction','documents:stage:publication')
              AND desired_mode='paused')
        AND NOT EXISTS (SELECT 1 FROM prc_process_handler_holds
            WHERE state='held' AND stage IN ('download','prepare','screening','extraction','publication'))
        SQL;

    public const string AUTOMATIC_DOWNLOAD_SQL = self::AUTOMATIC_SWITCH_SQL.' AND '.self::DOWNLOAD_UNPAUSED_SQL;

    // Download work normally has its own profile run, even for an operator's
    // request. A manual retry may instead be owned by the operator's run.
    public const string MANUAL_DOWNLOAD_SQL = <<<'SQL'
        EXISTS (SELECT 1 FROM prc_process_runs r
            WHERE r.kind='manual' AND r.requested_by IS NOT NULL AND r.cancel_requested_at IS NULL
              AND (r.id=w.origin_run_id OR (r.discovery_outcome='collecting'
                  AND r.trigger_key LIKE ('document-analysis:' || w.document_id::text || ':%')
                  AND r.configuration_snapshot->>'document_id'=w.document_id::text)))
        SQL;

    /** d is the document owning a reference. Legacy stored versions can predate the link table. */
    public const string LIVE_REFERENCE_SQL = <<<'SQL'
        (EXISTS (SELECT 1 FROM prc_procurement_documents pd
            JOIN prc_procurements p ON p.id=pd.procurement_id AND p.platform_id=d.platform_id
            WHERE pd.document_id=d.id AND pd.removed_at IS NULL)
        OR (d.current_version_id IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM prc_procurement_documents pd WHERE pd.document_id=d.id)))
        SQL;

    public const string INITIAL_GRANT_SQL = <<<'SQL'
        EXISTS (SELECT 1 FROM prc_process_runs grant_run
            WHERE grant_run.id=w.origin_run_id AND grant_run.kind='profile'
              AND grant_run.cancel_requested_at IS NULL
              AND grant_run.configuration_snapshot->'analysis_demand'='true'::jsonb)
        SQL;

    /**
     * One gate for the HTTP handler and a pending BrowseHub claim.
     *
     * @return literal-string
     */
    public static function downloadPermissionSql(bool $allowAutomatic = true, bool $uploaded = false): string
    {
        $availability = $uploaded ? 'TRUE' : self::DOWNLOAD_UNPAUSED_SQL;
        $permission = self::MANUAL_DOWNLOAD_SQL;
        if ($allowAutomatic) {
            $permission .= ' OR (('.self::AUTOMATIC_SWITCH_SQL.')
                AND (d.current_version_id IS NOT NULL OR '.self::INITIAL_GRANT_SQL.'))';
        }

        $subjectDocuments = SubjectKind::Document->value;
        $intentActive = IntentState::Active->value;
        $stageDownload = StageCode::Download->value;

        return "EXISTS (SELECT 1 FROM prc_documents d
            JOIN prc_operation_intents i ON i.id=w.intent_id AND i.stage='{$stageDownload}' AND i.state='{$intentActive}'
            WHERE d.id=w.document_id AND d.removed_at IS NULL AND d.platform_id=w.platform_id
              AND i.subject_kind='{$subjectDocuments}' AND i.subject_id=d.id::text
              AND d.head_generation=w.input_revision
              AND ".self::LIVE_REFERENCE_SQL.' AND '.$availability.' AND ('.$permission.'))';
    }

    public function permitsDownload(string $workId, int $documentId, bool $allowAutomatic, bool $uploaded = false): bool
    {
        return LedgerRow::one("SELECT w.id FROM prc_process_work w
            WHERE w.id=? AND w.stage='download' AND w.document_id=? AND ".self::downloadPermissionSql($allowAutomatic, $uploaded),
            [$workId, $documentId]) !== null;
    }

    public function automaticDownloadEnabled(): bool
    {
        return LedgerRow::one('SELECT 1 AS enabled WHERE '.self::AUTOMATIC_DOWNLOAD_SQL) !== null;
    }

    public function manualDownload(string $workId, int $documentId): bool
    {
        return $this->permitsDownload($workId, $documentId, allowAutomatic: false);
    }

    public function descriptor(DownloadInput $input): ?LedgerRow
    {
        $subjectDocuments = SubjectKind::Document->value;

        return LedgerRow::one("SELECT d.title,d.platform_id,d.access_descriptor::text AS descriptor,d.access_schema_version,d.access_descriptor_version,
            p.detail_url AS procurement_detail_url,
            p.source_identity_value AS procurement_identity_value,
            p.procedure_type AS procurement_procedure_type,
            p.procedure_type_raw AS procurement_procedure_type_raw,
            pl.code AS platform_code,
            encode(i.access_policy_hash,'hex') AS access_hash FROM prc_documents d
            LEFT JOIN prc_procurements p ON p.id=d.procurement_id
            LEFT JOIN prc_platforms pl ON pl.id=d.platform_id
            JOIN prc_operation_intents i ON i.id=?
            WHERE d.id=? AND i.subject_kind='{$subjectDocuments}' AND i.subject_id=d.id::text AND i.stage='".StageCode::Download->value."'",
            [$input->acquisitionIntentId->value, $input->documentId]);
    }

    public function platform(int $documentId): LedgerRow
    {
        return LedgerRow::one('SELECT p.id, p.code FROM prc_documents d JOIN prc_platforms p ON p.id=d.platform_id WHERE d.id=?', [$documentId])
            ?? throw new \LogicException('Missing document platform.');
    }
}
