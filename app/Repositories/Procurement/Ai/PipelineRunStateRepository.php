<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Хранилище эфемерного состояния прогонов, версий документов, работ и вызовов LLM
 * в специализированных таблицах с внешними ключами, индексами и сроком хранения (`expires_at`).
 */
final readonly class PipelineRunStateRepository
{
    public const int DEFAULT_TTL_DAYS = 30;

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
        $payload = DB::table('llm_provider_call_states')
            ->where('physical_call_id', $physicalCallId)
            ->value('gemini_interaction');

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

        DB::statement(
            'INSERT INTO llm_provider_call_states (physical_call_id, gemini_interaction, expires_at, created_at, updated_at)
             VALUES (?, ?::jsonb, ?, ?, ?)
             ON CONFLICT (physical_call_id) DO UPDATE SET
                 gemini_interaction = EXCLUDED.gemini_interaction,
                 expires_at = EXCLUDED.expires_at,
                 updated_at = EXCLUDED.updated_at',
            [$physicalCallId, $payloadJson, $expiresAt, $now, $now],
        );
    }

    public function pruneExpired(?CarbonInterface $now = null): int
    {
        $cutoff = $now ?? now();
        $deleted = 0;

        foreach ([
            'prc_analysis_run_states',
            'prc_document_version_runtime_states',
            'prc_work_runtime_states',
            'llm_provider_call_states',
        ] as $table) {
            $deleted += DB::table($table)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $cutoff)
                ->delete();
        }

        return $deleted;
    }
}
