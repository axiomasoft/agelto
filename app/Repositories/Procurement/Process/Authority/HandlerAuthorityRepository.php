<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Authority;

use App\Dto\Procurement\Process\Authority\HandlerAuthoritySnapshot;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Models\Procurement\Process\HandlerHold;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Execution\SchemaSupportedStages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registration handler-version authority `prc_process_handler_holds`. Stage
 * registration материализует healthy row unique(stage, handler_version) до первого admission:
 * отсутствие row не означает enabled. Повторная регистрация не снимает held и не стирает
 * incident; новая версия получает собственную row. Hold/validate mutations — detector/ValidateHandler.
 */
final readonly class HandlerAuthorityRepository
{
    /** Unlocked pre-read eligibility версии; null — row не материализована, это не enabled. */
    public function eligibility(StageCode $stage, string $handlerVersion): ?HandlerEligibility
    {
        $row = LedgerRow::one('SELECT state FROM prc_process_handler_holds WHERE stage = ? AND handler_version = ?', [$stage->value, $handlerVersion]);

        return $row === null ? null : HandlerEligibility::from($row->string('state'));
    }

    /**
     * Пакетное чтение eligibility для набора (stage => handlerVersion) одним запросом.
     *
     * @param  array<string, string>  $stageVersions  stage.value => handler_version
     * @return array<string, HandlerEligibility> stage.value => state
     */
    public function eligibilities(array $stageVersions): array
    {
        if ($stageVersions === []) {
            return [];
        }
        $placeholders = [];
        $bindings = [];
        foreach ($stageVersions as $stage => $version) {
            $placeholders[] = '(?, ?)';
            $bindings[] = $stage;
            $bindings[] = $version;
        }
        $rows = LedgerRow::all(
            'SELECT stage, state FROM prc_process_handler_holds WHERE (stage, handler_version) IN ('.implode(', ', $placeholders).')',
            $bindings,
        );
        $states = [];
        foreach ($rows as $row) {
            $states[$row->string('stage')] = HandlerEligibility::from($row->string('state'));
        }

        return $states;
    }

    public function register(StageCode $stage, string $handlerVersion): HandlerAuthoritySnapshot
    {
        CallerTransaction::require('Handler authority registration');
        SchemaSupportedStages::ensureSupported($stage);
        if ($handlerVersion === '' || str_contains($handlerVersion, "\0")) {
            throw new \InvalidArgumentException('Handler version must be nonempty text.');
        }
        DB::insert(
            "INSERT INTO prc_process_handler_holds (id, stage, handler_version, state) VALUES (?, ?, ?, '".HandlerEligibility::Healthy->value."')
             ON CONFLICT (stage, handler_version) DO NOTHING",
            [Str::lower((string) Str::uuid()), $stage->value, $handlerVersion],
        );
        $row = HandlerHold::query()->where('stage', $stage->value)->where('handler_version', $handlerVersion)->sole();

        return new HandlerAuthoritySnapshot(new ProcessUuid($row->id), $stage, $handlerVersion, $row->state, $row->version);
    }

    public function lockForRelease(string $target): ?LedgerRow
    {
        CallerTransaction::require('Handler hold release');
        $trimmed = trim($target);
        if (Str::isUuid($trimmed)) {
            return LedgerRow::one(
                'SELECT id, stage, handler_version, state, version, incident_id FROM prc_process_handler_holds WHERE id = ? FOR UPDATE',
                [Str::lower($trimmed)],
            );
        }

        $parts = explode(':', $trimmed, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \InvalidArgumentException("Target для release-handler-hold должен быть UUID или 'stage:handler_version', получено: '{$target}'.");
        }

        return LedgerRow::one(
            'SELECT id, stage, handler_version, state, version, incident_id FROM prc_process_handler_holds WHERE stage = ? AND handler_version = ? FOR UPDATE',
            [$parts[0], $parts[1]],
        );
    }

    public function release(string $holdId, int $currentVersion): void
    {
        CallerTransaction::require('Handler hold release');
        DB::update(
            "UPDATE prc_process_handler_holds
             SET state = '".HandlerEligibility::Healthy->value."', version = ?, fault_signature = NULL, incident_id = NULL, held_at = NULL
             WHERE id = ? AND version = ?",
            [$currentVersion + 1, $holdId, $currentVersion],
        );
    }
}
