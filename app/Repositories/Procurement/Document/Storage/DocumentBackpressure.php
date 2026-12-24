<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Dto\Procurement\Document\Storage\StorageDomainRef;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Enums\Procurement\Document\AdmissionStopReason;
use App\Enums\Procurement\Document\DocumentHoldClass;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Core\LaneKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Document\Admission\DocumentHolds;
use App\Repositories\Procurement\Document\Admission\ResumeBudget;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\Admission\AdmissionSnapshot;
use App\Services\Procurement\Document\Admission\DiskBudget;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Process\Diagnostics\StageQueueInspector;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final readonly class DocumentBackpressure
{
    private const string DOWNLOADED = "FROM prc_documents d
        WHERE d.status='".DocumentStatus::Downloaded->value."' AND d.current_version_id IS NOT NULL AND d.removed_at IS NULL
          AND NOT d.failed_permanently AND d.deduplicated_by_document_id IS NULL";

    public function consumersReady(): bool
    {
        $synchronous = app()->runningUnitTests() && Config::string('queue.default') === 'sync'
            && ! Config::boolean('documents.backpressure.require_consumers');

        return ($synchronous || app(StageQueueInspector::class)->documentConsumersReady())
            && (! Config::boolean('intel.ir.enabled') || app(DocumentIrRepository::class)->acceptsWrites());
    }

    /** Recheck after reservations. Their bytes are already charged, so do not debit them again. */
    public function transferReady(): bool
    {
        $quarantine = $this->limit('quarantine_bytes');
        $check = $quarantine > 0 ? ' AND ('.DocumentHolds::quarantineBytes().') < ?' : '';

        return $this->consumersReady()
            && LedgerRow::one('SELECT 1 WHERE ('.DocumentAccessReadRepository::DOWNLOAD_UNPAUSED_SQL.')'.$check,
                $quarantine > 0 ? [$quarantine] : []) !== null;
    }

    public function paused(string $lane): bool
    {
        return $this->grantLimit($lane, 1, 0) === 0;
    }

    /** Probe physical capacity independently of intentional operator pauses. */
    public function collectionDiskReady(): bool
    {
        return Config::boolean('documents.backpressure.guard_disk') && $this->collectionStop(physicalOnly: true) === null;
    }

    /** Collection shares storage with document imports, even with documents paused. */
    public function collectionStop(bool $physicalOnly = false): ?string
    {
        if (! Config::boolean('documents.backpressure.guard_disk')) {
            return null;
        }
        $row = LedgerRow::one($this->storageSql(true), $this->domains());
        if ($row === null || (! $physicalOnly && $row->int('provisioned') !== count(array_unique($this->domains())))) {
            return 'capacity_unknown';
        }
        $stop = DiskBudget::configured()->collectionStop($row->string('charges'), ResumeBudget::forPending($row));
        if ($stop !== null || $physicalOnly) {
            return $stop;
        }

        return $row->int('bytes') >= $this->thresholds(true)[0] ? 'storage_limit' : null;
    }

    public function diskReady(): bool
    {
        if (! Config::boolean('documents.backpressure.guard_disk') || Config::integer('documents.prepare.raster_batch_bytes') <= 0) {
            return false;
        }
        [$download] = $this->thresholds(true);
        $row = LedgerRow::one($this->storageSql(true), $this->domains());

        return $row !== null && $row->int('bytes') < $download
            && $this->diskStops($row) === [LaneKey::Download->value => null, LaneKey::Prepare->value => null];
    }

    /** Compare both policies at the same PostgreSQL statement timestamp, without granting work. */
    public function observe(): void
    {
        if (! Config::boolean('documents.backpressure.shadow')) {
            return;
        }
        try {
            $started = hrtime(true);
            $snapshot = $this->snapshot(AutomaticDownloadPolicy::INITIAL_TRANSFER_CAP + AutomaticDownloadPolicy::sourceBuffer(), shadow: true, report: true);
            $total = $snapshot->prepared + $snapshot->operator + $snapshot->awaitingResume;
            $context = [
                'snapshot' => $snapshot->id, 'db_ms' => $snapshot->dbMillis,
                'read_ms' => (hrtime(true) - $started) / 1e6,
                'downloaded' => $snapshot->downloaded, 'legacy_prepared' => $snapshot->legacyPrepared,
                'active' => $snapshot->prepared, 'operator' => $snapshot->operator,
                'awaiting_resume' => $snapshot->awaitingResume, 'bytes' => $snapshot->bytes,
                'unknown_codes' => $snapshot->unknownCodes, 'occupied' => $snapshot->initialOccupied,
                'download_stop' => $snapshot->reason(LaneKey::Download->value, automatic: true),
                'prepare_stop' => $snapshot->reason(LaneKey::Prepare->value),
            ];
            if ($total !== $snapshot->legacyPrepared || $snapshot->unknownCodes > 0) {
                ProcessLog::deliveryWarning('document_admission_mismatch', $context);
            } else {
                logger()->info('documents.admission.shadow', $context);
            }
        } catch (\Throwable $failure) {
            ProcessLog::deliveryWarning('document_admission_shadow_unavailable', failure: $failure);
        }
    }

    public function grantLimit(string $lane, int $requested, int $outstanding): int
    {
        if ($lane === LaneKey::Acquisition->value) {
            return $this->collectionStop() === null ? $requested : 0;
        }
        if (! in_array($lane, [LaneKey::Download->value, LaneKey::Prepare->value], true)) {
            return $requested;
        }

        if ($lane === LaneKey::Download->value && ! $this->consumersReady()) {
            return 0;
        }
        $snapshot = $this->current();

        return $snapshot->grantLimit($lane, $requested, $outstanding);
    }

    /** Share an advisory read for one feed interval. Transactions always revalidate from primary data. */
    public function current(int $initialLimit = 0): AdmissionSnapshot
    {
        if (! Config::boolean('documents.backpressure.classified')) {
            return $this->snapshot($initialLimit);
        }
        $sourceLimit = AutomaticDownloadPolicy::INITIAL_TRANSFER_CAP + AutomaticDownloadPolicy::sourceBuffer();
        $seconds = Config::integer('process.daemons.feed.tick_seconds');
        if ($seconds < 1 || DB::transactionLevel() > 0) {
            return $this->snapshot($sourceLimit);
        }
        $now = LedgerRow::one('SELECT floor(extract(epoch FROM clock_timestamp())*1000)::bigint AS db_ms')
            ?? throw new \LogicException('Missing database clock.');
        $millis = $now->int('db_ms');
        $key = 'documents:admission:v2:'.hash('sha256', serialize([Config::array('documents.backpressure'),
            Config::array('documents.download'), Config::array('documents.prepare'), $seconds, intdiv($millis, 1000 * $seconds)]));
        try {
            $cached = Cache::get($key);
        } catch (\Exception) {
            return $this->snapshot($sourceLimit);
        }
        if ($cached instanceof AdmissionSnapshot && ! $cached->expired($millis)) {
            return $cached;
        }
        $fresh = $this->snapshot($sourceLimit);
        try {
            if (! Cache::add($key, $fresh, $seconds)) {
                $winner = Cache::get($key);
                if ($winner instanceof AdmissionSnapshot && ! $winner->expired($fresh->dbMillis ?? $millis)) {
                    return $winner;
                }
            }
        } catch (\Exception) {
            // A cache outage only disables reuse.
        }

        return $fresh;
    }

    /** One PostgreSQL statement, including both buffers, storage and optional initial demand. */
    public function snapshot(int $initialLimit = 0, bool $shadow = false, bool $report = false): AdmissionSnapshot
    {
        $strict = Config::boolean('documents.backpressure.guard_disk');
        $classified = Config::boolean('documents.backpressure.classified');
        [$download, $prepare] = $this->thresholds($strict);
        $maxDownloaded = $this->limit('max_downloaded');
        $maxPrepared = $this->limit('max_prepared');
        $quarantine = $this->limit('quarantine_bytes');
        $ttl = Config::integer('process.daemons.feed.tick_seconds') * 1000;
        if ($strict && Config::integer('documents.prepare.raster_batch_bytes') <= 0) {
            throw new \InvalidArgumentException('A measured OCR raster bound is required for disk protection.');
        }
        if ($ttl <= 0 || ($classified && (! $strict || min($maxDownloaded, $maxPrepared) === 0))) {
            throw new \InvalidArgumentException('Classified admission needs disk protection and finite buffers.');
        }
        $holds = $classified || $shadow;
        $version = $classified ? 'classified/1' : ($shadow ? 'shadow/1' : 'legacy/1');
        if (! $report && ! $holds && $initialLimit === 0 && max($maxDownloaded, $maxPrepared, $download, $prepare, $quarantine) === 0) {
            return new AdmissionSnapshot($version, null, $ttl, 0, 0, 0, 0, 0, 0, 0);
        }

        $bindings = [];
        $sql = '';
        if ($initialLimit > 0) {
            $sql = 'WITH initial_slots AS ('.DocumentWorkRepository::initialSourceStagesSql().') ';
            $bindings[] = $initialLimit;
        }
        $sql .= 'SELECT floor(extract(epoch FROM statement_timestamp())*1000)::bigint AS db_ms, ('
            .DocumentAccessReadRepository::DOWNLOAD_UNPAUSED_SQL.') AS unpaused';
        if ($quarantine > 0 || $report) {
            // Do not scan document history on every browser poll in collection-only mode.
            $bytes = '('.DocumentHolds::quarantineBytes().')';
            $sql .= ', '.($report ? $bytes : 'CASE WHEN ('.DocumentAccessReadRepository::DOWNLOAD_UNPAUSED_SQL.
                ') THEN '.$bytes.' ELSE 0 END').' AS quarantine_bytes';
        }
        if ($maxDownloaded > 0 || $report) {
            $sql .= ', (SELECT count(*) FROM (SELECT 1 '.self::DOWNLOADED.' LIMIT ?) buf) AS downloaded';
            $bindings[] = $report ? null : $maxDownloaded;
        }
        if ($holds) {
            $sql .= ', totals.*';
            if ($shadow) {
                $sql .= ', (SELECT count(*) '.DocumentHolds::PREPARED.') AS legacy_prepared';
            }
        } elseif ($maxPrepared > 0 || $report) {
            $sql .= ', (SELECT count(*) FROM (SELECT 1 '.DocumentHolds::PREPARED.' LIMIT ?) buf) AS prepared';
            $bindings[] = $report ? null : $maxPrepared;
        }
        if ($initialLimit > 0) {
            $stageDownload = StageCode::Download->value;
            $stageScreening = StageCode::Screening->value;
            $stagePrepare = StageCode::Prepare->value;
            $sql .= ", (SELECT count(*) FROM initial_slots) AS occupied,
                (SELECT count(*) FROM initial_slots WHERE slot_stage='{$stageDownload}') AS initial_downloads,
                (SELECT count(*) FROM initial_slots WHERE slot_stage='{$stagePrepare}') AS initial_preparing,
                (SELECT count(*) FROM initial_slots WHERE slot_stage='{$stageScreening}') AS initial_screening,
                (SELECT count(*) FROM initial_slots WHERE manual AND slot_stage='{$stageDownload}') AS manual_downloads,
                (".DocumentAccessReadRepository::AUTOMATIC_SWITCH_SQL.') AS enabled';
            if ($classified) {
                $sources = "FROM prc_process_work w JOIN prc_process_runs r ON r.id=w.origin_run_id
                    WHERE w.stage='".StageCode::Download->value."' AND (r.configuration_snapshot->>'analysis_demand'='true'
                        OR r.configuration_snapshot->>'initial_manual'='true')";
                $sql .= ", (SELECT count(*) $sources AND w.created_at > statement_timestamp() - ? * interval '1 millisecond') AS recent_grants,
                    coalesce((SELECT r.configuration_snapshot->>'initial_manual' IS NULL $sources
                        ORDER BY w.created_at DESC,w.id DESC LIMIT 1),true) AS manual_turn";
                $bindings[] = $ttl;
            }
        }
        if ($classified || $initialLimit > 0) {
            $cap = AutomaticDownloadPolicy::INITIAL_TRANSFER_CAP;
            $sql .= ", (SELECT least($cap, min(payload::text::int)) FROM prc_settings
                WHERE \"group\"='pipeline_concurrency'
                AND name IN ('download_max_parallel','analysis_max_parallel_documents','feeder_batch_limit')) AS batch_limit";
        }
        $storage = $strict || $download > 0 || $report;
        if ($storage) {
            $sql .= ', storage.*';
        }
        if ($holds) {
            $unknown = $shadow ? " (SELECT count(*) FROM evidence WHERE state='".WorkState::Blocked->value."'
                AND NOT jsonb_exists(?::jsonb,coalesce(reason_code,''))) AS unknown_codes," : '';
            $holdAwaitingResume = DocumentHoldClass::AwaitingResume->value;
            $holdOperator = DocumentHoldClass::Operator->value;
            $holdActive = DocumentHoldClass::Active->value;
            $sql .= ' FROM ('.DocumentHolds::query()." SELECT $unknown count(*) FILTER (WHERE class='{$holdActive}') AS prepared,
                count(*) FILTER (WHERE class='{$holdOperator}') AS operators,
                count(*) FILTER (WHERE class='{$holdAwaitingResume}') AS awaiting,
                coalesce(sum(size_bytes) FILTER (WHERE class='{$holdOperator}'),0) AS operator_bytes,
                coalesce(sum(size_bytes) FILTER (WHERE class='{$holdAwaitingResume}'),0) AS awaiting_bytes FROM holds) totals";
            $bindings[] = DocumentHolds::registry();
            if ($shadow) {
                $bindings[] = DocumentHolds::registry();
            }
        }
        if ($storage) {
            $sql .= ($holds ? ' CROSS JOIN ' : ' FROM ').'('.$this->storageSql($strict).') storage';
            array_push($bindings, ...$this->domains());
        }
        $row = LedgerRow::one($sql, $bindings) ?? throw new \LogicException('Missing document admission snapshot.');
        $operators = $row->nullableInt('operators') ?? 0;
        $awaiting = $row->nullableInt('awaiting') ?? 0;
        $operatorBytes = $row->nullableInt('operator_bytes') ?? 0;
        $awaitingBytes = $row->nullableInt('awaiting_bytes') ?? 0;
        $stop = $initialLimit > 0 && ! $row->bool('enabled') ? AdmissionStopReason::AutomaticDisabled->value : null;
        if ($classified) {
            $operatorFull = $this->full('operator', $operators, $operatorBytes);
            $awaitingFull = $this->full('awaiting', $awaiting, $awaitingBytes);
            $stop ??= $operatorFull ? AdmissionStopReason::OperatorFull->value : ($awaitingFull ? AdmissionStopReason::AwaitingFull->value : null);
        }
        $paused = ! $row->bool('unpaused');
        $disk = $strict ? $this->diskStops($row) : null;
        $held = $row->nullableInt('quarantine_bytes') ?? 0;
        $quarantineStop = $quarantine > 0 && $held >= $quarantine ? 'quarantine_full' : null;

        return new AdmissionSnapshot(
            policyVersion: $version, dbMillis: $row->int('db_ms'), ttlMillis: $ttl,
            maxDownloaded: $maxDownloaded, maxPrepared: $maxPrepared,
            downloaded: $row->nullableInt('downloaded') ?? 0, prepared: $row->nullableInt('prepared') ?? 0,
            bytes: $row->nullableInt('bytes') ?? 0, downloadBytes: $download, prepareBytes: $prepare,
            operator: $operators, awaitingResume: $awaiting, automaticStop: $stop, diskStop: $disk[LaneKey::Prepare->value] ?? null,
            batchLimit: $classified || $initialLimit > 0 ? max(1, $row->int('batch_limit')) : PHP_INT_MAX,
            downloadStop: $paused ? AdmissionStopReason::Paused->value : ($disk[LaneKey::Download->value] ?? $quarantineStop),
            initialOccupied: $row->nullableInt('occupied') ?? 0,
            initialDownloads: $row->nullableInt('initial_downloads') ?? 0,
            manualDownloads: $row->nullableInt('manual_downloads') ?? 0,
            operatorBytes: $operatorBytes, awaitingBytes: $awaitingBytes,
            recentGrants: $row->nullableInt('recent_grants') ?? 0,
            manualTurn: ! $classified || $initialLimit === 0 || $row->bool('manual_turn'),
            initialPreparing: $row->nullableInt('initial_preparing') ?? 0,
            initialScreening: $row->nullableInt('initial_screening') ?? 0,
            legacyPrepared: $row->nullableInt('legacy_prepared'),
            unknownCodes: $row->nullableInt('unknown_codes') ?? 0,
            quarantineBytes: $held,
        );
    }

    /** @return array{downloaded:int, prepared:int, durable_reserved_bytes:int} */
    public function usage(): array
    {
        $snapshot = $this->snapshot(report: true);

        return ['downloaded' => $snapshot->downloaded, 'prepared' => $snapshot->prepared, 'durable_reserved_bytes' => $snapshot->bytes];
    }

    /** Serialize the shared budget across independent import, durable and temporary domains. */
    public function fitsLocked(StorageReservationRequest $request, bool $prepareOutput = false): bool
    {
        if (! Config::boolean('documents.backpressure.guard_disk')) {
            return true;
        }
        [$download, $prepare] = $this->thresholds(true);
        if (LedgerRow::one("SELECT 1 WHERE pg_try_advisory_xact_lock(hashtextextended('agelto.document_storage',0))") === null) {
            return false;
        }
        $row = LedgerRow::one($this->storageSql(true), $this->domains());
        $resume = $request->phase === StoragePhase::Prepare && ($request->workId !== null || $prepareOutput);

        return $row !== null && $request->byteUpperBound <= ($resume ? $prepare : $download) - $row->int('bytes')
            && $this->diskStops($row, $request)[$resume ? LaneKey::Prepare->value : LaneKey::Download->value] === null;
    }

    /** @return array{download:?string,prepare:?string} */
    private function diskStops(LedgerRow $row, ?StorageReservationRequest $request = null): array
    {
        $budget = DiskBudget::configured();

        if ($row->int('provisioned') !== count(array_unique($this->domains()))) {
            return [LaneKey::Download->value => AdmissionStopReason::CapacityUnknown->value, LaneKey::Prepare->value => AdmissionStopReason::CapacityUnknown->value];
        }
        $resume = ResumeBudget::forPending($row);

        return $budget->check($row->string('charges'), $request, $resume);
    }

    /** @return list<string> */
    private function domains(): array
    {
        return [Config::string('documents.download.durable_domain'), Config::string('documents.prepare.durable_domain'),
            Config::string('documents.download.temporary_domain'), Config::string('documents.prepare.temporary_domain')];
    }

    private function storageSql(bool $strict): string
    {
        $where = $strict ? 'TRUE' : "d.domain_key IN (SELECT key FROM configured WHERE ordinal <= 2) OR d.domain_key LIKE '".StorageDomainRef::IMPORT_PREFIX."%'";
        $resume = $strict ? ResumeBudget::SQL : '';

        $accountedStatuses = StorageReservationSql::ACCOUNTED;

        return "WITH configured(key,ordinal) AS (VALUES (?::text,1),(?,2),(?,3),(?,4)),
            domains AS (SELECT * FROM prc_storage_domains d WHERE $where),
            pending AS (SELECT s.disk,sum(s.byte_upper_bound)::bigint AS bytes,count(*) AS n
                FROM prc_storage_reservations s JOIN domains d ON d.id=s.domain_id
                WHERE s.status IN ({$accountedStatuses}) GROUP BY s.disk)
            SELECT $resume (coalesce((SELECT sum(accounted_durable_bytes) FROM domains),0)+coalesce(sum(bytes),0))::bigint AS bytes,
                (SELECT count(*) FROM domains WHERE domain_key IN (SELECT key FROM configured)) AS provisioned,
                coalesce(jsonb_object_agg(disk,jsonb_build_array(bytes,n)),'{}'::jsonb)::text AS charges FROM pending";
    }

    /** @return array{int,int} */
    private function thresholds(bool $strict): array
    {
        $download = $this->limit('download_bytes');
        $prepare = $this->limit('prepare_bytes');
        if (($strict || $prepare > 0) && ($download === 0 || $prepare <= $download)) {
            throw new \InvalidArgumentException('DOCUMENTS_PREPARE_STOP_BYTES must exceed a positive DOCUMENTS_DOWNLOAD_STOP_BYTES.');
        }

        return [$download, $prepare];
    }

    private function full(string $pool, int $count, int $bytes): bool
    {
        $max = $this->limit($pool.'_count');
        $budget = $this->limit($pool.'_bytes');
        if (min($max, $budget) === 0) {
            throw new \InvalidArgumentException('Missing finite document pool limits for '.$pool);
        }

        return $count >= $max || $bytes >= $budget;
    }

    private function limit(string $key): int
    {
        $limit = Config::integer('documents.backpressure.'.$key);

        return $limit >= 0 ? $limit : throw new \InvalidArgumentException('Invalid documents.backpressure.'.$key);
    }
}
