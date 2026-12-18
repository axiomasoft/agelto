<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use Illuminate\Support\Facades\DB;

/**
 * Хранилище эфемерного состояния прогонов, версий документов, работ и вызовов LLM
 * в специализированных таблицах с внешними ключами, индексами и сроком хранения (`expires_at`).
 */
final readonly class PipelineRunStateRepository
{
    public const int DEFAULT_TTL_DAYS = 30;

    private const string UNRESOLVED_REQUESTS = <<<'SQL'
            SELECT FROM prc_analysis_llm_requests m
            JOIN llm_provider_calls c ON c.physical_call_id=m.physical_call_id
            JOIN llm_provider_requests q ON q.logical_request_id=m.logical_request_id
            LEFT JOIN prc_direct_batch_items i ON i.physical_call_id=m.physical_call_id
            WHERE (m.recovery_active OR q.state IN ('prepared','sending','unknown') OR c.outcome='unknown'
                OR i.financial_state IN ('queued','claimed','unknown_unresolved') OR i.consumer_state IN ('waiting','woken'))
            SQL;

    private const string ACTIVE_WORK = <<<'SQL'
            SELECT FROM prc_process_work w
            WHERE (w.document_version_id=v.id OR w.document_id=d.id OR w.analysis_run_id=a.id
                OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=a.id))
              AND (w.state NOT IN ('succeeded','superseded','cancelled') OR w.provider_recovery_due_at IS NOT NULL
                OR EXISTS (SELECT FROM prc_process_attempts t WHERE t.work_id=w.id AND t.finished_at IS NULL))
            SQL;

    public function __construct(
        private CallScopeRepository $callScopes = new CallScopeRepository,
    ) {}

    public function getRunState(string $runId, string $namespace, string $stateKey = ''): ?string
    {
        $payload = DB::table('prc_analysis_run_states')
            ->where('analysis_run_id', $runId)
            ->where('namespace', $namespace)
            ->where('state_key', $stateKey)
            ->value('payload');

        return is_string($payload) && $payload !== '' ? $payload : null;
    }

    public function putRunState(
        string $runId,
        string $namespace,
        string $payloadJson,
        string $stateKey = '',
        bool $locked = false,
        ?CarbonInterface $at = null,
        ?int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): void {
        $now = $at ?? now();
        $expiresAt = $ttlDays !== null ? $now->copy()->addDays($ttlDays) : null;

        DB::table('prc_analysis_run_states')->updateOrInsert(
            [
                'analysis_run_id' => $runId,
                'namespace' => $namespace,
                'state_key' => $stateKey,
            ],
            [
                'locked' => $locked,
                'payload' => $payloadJson,
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    public function insertRunStateIfAbsent(
        string $runId,
        string $namespace,
        string $payloadJson,
        string $stateKey = '',
        bool $locked = true,
        ?CarbonInterface $at = null,
        ?int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): bool {
        $now = $at ?? now();
        $expiresAt = $ttlDays !== null ? $now->copy()->addDays($ttlDays) : null;

        $inserted = DB::table('prc_analysis_run_states')->insertOrIgnore([
            'analysis_run_id' => $runId,
            'namespace' => $namespace,
            'state_key' => $stateKey,
            'locked' => $locked,
            'payload' => $payloadJson,
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $inserted === 1;
    }

    /**
     * @return list<string>
     */
    public function listRunStatePayloads(string $runId, string $namespace): array
    {
        $rawRows = DB::table('prc_analysis_run_states')
            ->where('analysis_run_id', $runId)
            ->where('namespace', $namespace)
            ->orderBy('state_key')
            ->pluck('payload')
            ->all();

        return array_values(array_filter(
            $rawRows,
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        ));
    }

    public function deleteRunState(string $runId, string $namespace, ?string $stateKey = null): int
    {
        $query = DB::table('prc_analysis_run_states')
            ->where('analysis_run_id', $runId)
            ->where('namespace', $namespace);

        if ($stateKey !== null) {
            $query->where('state_key', $stateKey);
        }

        return $query->delete();
    }

    public function getDocumentVersionState(int $documentVersionId, string $namespace): ?string
    {
        $payload = DB::table('prc_document_version_runtime_states')
            ->where('document_version_id', $documentVersionId)
            ->where('namespace', $namespace)
            ->value('payload');

        return is_string($payload) && $payload !== '' ? $payload : null;
    }

    public function putDocumentVersionState(
        int $documentVersionId,
        string $namespace,
        string $payloadJson,
        ?CarbonInterface $at = null,
        ?int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): void {
        $now = $at ?? now();
        $expiresAt = $ttlDays !== null ? $now->copy()->addDays($ttlDays) : null;

        DB::table('prc_document_version_runtime_states')->updateOrInsert(
            [
                'document_version_id' => $documentVersionId,
                'namespace' => $namespace,
            ],
            [
                'payload' => $payloadJson,
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    public function getWorkState(string $workId, string $namespace, string $stateKey = ''): ?string
    {
        $payload = DB::table('prc_work_runtime_states')
            ->where('work_id', $workId)
            ->where('namespace', $namespace)
            ->where('state_key', $stateKey)
            ->value('payload');

        return is_string($payload) && $payload !== '' ? $payload : null;
    }

    public function putWorkState(
        string $workId,
        string $namespace,
        string $payloadJson,
        string $stateKey = '',
        ?CarbonInterface $at = null,
        ?int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): void {
        $now = $at ?? now();
        $expiresAt = $ttlDays !== null ? $now->copy()->addDays($ttlDays) : null;

        DB::table('prc_work_runtime_states')->updateOrInsert(
            [
                'work_id' => $workId,
                'namespace' => $namespace,
                'state_key' => $stateKey,
            ],
            [
                'payload' => $payloadJson,
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    public function getCallInteraction(string $physicalCallId): ?string
    {
        $payload = DB::table(SchemaTables::table('call_scopes'))
            ->where('physical_call_id', $physicalCallId)
            ->value('provider_state');

        return is_string($payload) && $payload !== '' ? $payload : null;
    }

    public function putCallInteraction(
        string $physicalCallId,
        string $payloadJson,
        ?CarbonInterface $at = null,
        ?int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): void {
        $now = $at ?? now();
        $expiresAt = $ttlDays !== null ? $now->copy()->addDays($ttlDays) : null;
        $table = SchemaTables::table('call_scopes');

        DB::statement(
            "INSERT INTO {$table} (physical_call_id, provider_state, expires_at, created_at, updated_at)
             VALUES (?, ?::jsonb, ?, ?, ?)
             ON CONFLICT (physical_call_id) DO UPDATE SET
                 provider_state = EXCLUDED.provider_state,
                 expires_at = EXCLUDED.expires_at,
                 updated_at = EXCLUDED.updated_at",
            [$physicalCallId, $payloadJson, $expiresAt, $now, $now],
        );
    }

    public function pruneExpired(?CarbonInterface $now = null): int
    {
        $cutoff = $now ?? now();
        $deleted = $this->runtimeBatch(CarbonImmutable::instance($cutoff), 0, 500, false);

        // Делегируем очистку llm_call_scopes в CallScopeRepository: scope-less строки удаляются,
        // у scoped строк очищаются только provider_state и expires_at батчами FOR UPDATE SKIP LOCKED.
        $deleted += $this->callScopes->pruneExpired(CarbonImmutable::instance($cutoff));

        return $deleted;
    }

    public function canPurgeDiagnostics(string $runId): bool
    {
        $unresolved = self::UNRESOLVED_REQUESTS;
        $active = self::ACTIVE_WORK;

        return DB::selectOne(<<<SQL
            SELECT 1 FROM prc_analysis_runs a
            JOIN prc_document_versions v ON v.id=a.document_version_id
            JOIN prc_documents d ON d.id=v.document_id
            WHERE a.id=? AND (
                d.retention_pinned_at IS NOT NULL
                OR EXISTS (SELECT FROM prc_analysis_run_states s WHERE s.analysis_run_id=a.id
                    AND s.namespace='analysis_runtime_diagnostics' AND (s.locked OR s.expires_at IS NULL))
                OR EXISTS ({$unresolved} AND m.analysis_run_id=a.id)
                OR EXISTS ({$active})
            )
            SQL, [$runId]) === null;
    }

    /** Только завершённые владельцы. Состояния вызовов отдельно обслуживает ControLlm. */
    public function runtimeBatch(\DateTimeImmutable $now, int $hours, int $limit, bool $dryRun): int
    {
        if ($hours < 0 || $limit < 1) {
            throw new \InvalidArgumentException('Invalid runtime retention.');
        }
        $unresolved = self::UNRESOLVED_REQUESTS;
        $active = self::ACTIVE_WORK;
        $published = <<<SQL
            JOIN prc_documents d ON d.id=v.document_id AND d.retention_pinned_at IS NULL
            WHERE a.publication_status='published' AND a.run_role='default'
              AND NOT EXISTS ({$unresolved} AND m.analysis_run_id=a.id)
              AND NOT EXISTS ({$active})
            SQL;
        $sources = [
            'prc_analysis_run_states' => "JOIN prc_analysis_runs a ON a.id=s.analysis_run_id
                JOIN prc_document_versions v ON v.id=a.document_version_id
                {$published} AND NOT s.locked AND s.namespace NOT IN ('llm_run_repair_state','llm_run_second_opinion')",
            'prc_document_version_runtime_states' => "JOIN prc_document_versions v ON v.id=s.document_version_id
                JOIN prc_analysis_runs a ON a.id=v.published_analysis_run_id AND a.id=v.current_analysis_run_id AND a.document_version_id=v.id
                {$published} AND s.namespace='llm_doc_routing_inputs'",
            'prc_work_runtime_states' => "JOIN prc_process_work w ON w.id=s.work_id
                WHERE w.state='succeeded' AND w.owner_token IS NULL AND w.provider_recovery_due_at IS NULL
                AND NOT EXISTS ({$unresolved} AND m.work_id=w.id)
                AND NOT EXISTS (SELECT FROM prc_process_attempts t WHERE t.work_id=w.id AND t.finished_at IS NULL)
                AND NOT EXISTS (SELECT FROM prc_documents d WHERE d.retention_pinned_at IS NOT NULL
                    AND (d.id=w.document_id OR d.id IN (SELECT document_id FROM prc_document_versions
                        WHERE id=w.document_version_id OR id IN (SELECT document_version_id FROM prc_analysis_runs WHERE id=w.analysis_run_id))))",
        ];

        $total = 0;
        foreach ($sources as $table => $owners) {
            $query = "SELECT s.id FROM {$table} s {$owners}
                AND s.expires_at <= ?::timestamptz AND s.updated_at <= ?::timestamptz
                ORDER BY s.expires_at, s.id LIMIT ?";
            $bindings = [$now->format('Y-m-d H:i:s.uP'), $now->modify("-{$hours} hours")->format('Y-m-d H:i:s.uP'), $limit - $total];
            $total += $dryRun
                ? count(DB::select($query, $bindings))
                : DB::delete("WITH picked AS ({$query} FOR UPDATE SKIP LOCKED)
                    DELETE FROM {$table} s USING picked WHERE s.id=picked.id", $bindings);
            if ($total >= $limit) {
                break;
            }
        }

        return $total;
    }
}
