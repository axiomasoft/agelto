<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Support;

use App\Dto\Procurement\Process\Authority\AdmissionGroupSnapshot;
use App\Dto\Procurement\Process\Authority\AnalysisSubjects;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\CapacityAuthority;
use App\Dto\Procurement\Process\Authority\ControlSnapshot;
use App\Dto\Procurement\Process\Authority\HandlerAuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\LockedSubject;
use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Authority\SubjectAuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\SubjectLockSnapshot;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Governance\CapacityKind;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;

/**
 * Загрузчик и блокировщик subject-цепочки, control/handler/lane/storage tiers и active admission group.
 *
 * @phpstan-import-type EligibilityAuthority from AuthorityRepository
 */
final readonly class SubjectRowLoader
{
    public function __construct(
        private SubjectLockResolver $resolver,
        private ?ProcessPolicy $policy = null,
    ) {}

    /** @return list<ControlSnapshot>|AuthorityGap */
    public function readControlSnapshots(StageCode $code, string $cohortKey): array|AuthorityGap
    {
        $policy = $this->policy ?? app(ProcessPolicy::class);
        $scopeKeys = array_map(static fn (ScopeDefinition $scope): string => $scope->key, $policy->workScopes($code, $cohortKey));
        $controls = $this->readControlSnapshotsByKey($scopeKeys);
        if (count($controls) !== count($scopeKeys)) {
            return AuthorityGap::ScopesMissing;
        }

        return array_values($controls);
    }

    /**
     * @param  list<string>  $scopeKeys
     * @return array<string, ControlSnapshot>
     */
    public function readControlSnapshotsByKey(array $scopeKeys): array
    {
        $controls = LedgerRow::all(
            'SELECT id, scope_key, desired_mode, control_version FROM prc_control_scopes
             WHERE scope_key IN ('.LedgerRow::placeholders(count($scopeKeys)).') ORDER BY scope_key COLLATE "C"',
            $scopeKeys,
        );
        $byKey = [];
        foreach ($controls as $row) {
            $key = $row->string('scope_key');
            $byKey[$key] = new ControlSnapshot(
                new ProcessUuid($row->string('id')),
                $key,
                ControlMode::from($row->string('desired_mode')),
                $row->int('control_version'),
            );
        }

        return $byKey;
    }

    public function readHandlerSnapshot(StageCode $code, string $handlerVersion): HandlerAuthoritySnapshot|AuthorityGap
    {
        $handler = LedgerRow::one(
            'SELECT id, state, version FROM prc_process_handler_holds WHERE stage = ? AND handler_version = ?',
            [$code->value, $handlerVersion],
        );
        if ($handler === null) {
            return AuthorityGap::HandlerAuthorityMissing;
        }

        return new HandlerAuthoritySnapshot(
            new ProcessUuid($handler->string('id')),
            $code,
            $handlerVersion,
            HandlerEligibility::from($handler->string('state')),
            $handler->int('version'),
        );
    }

    /** @return list<string>|AuthorityGap */
    public function readLaneIds(StageCode $code): array|AuthorityGap
    {
        $policy = $this->policy ?? app(ProcessPolicy::class);
        $laneKeys = $policy->requiredLanes($code);
        $lanes = $this->readLaneIdsByKey($laneKeys);
        if (count($lanes) !== count($laneKeys)) {
            return AuthorityGap::LanesMissing;
        }

        return array_values($lanes);
    }

    /**
     * @param  list<string>  $laneKeys
     * @return array<string, string>
     */
    public function readLaneIdsByKey(array $laneKeys): array
    {
        $lanes = [];
        foreach (LedgerRow::all(
            'SELECT id, lane_key FROM prc_process_lanes WHERE lane_key IN ('.LedgerRow::placeholders(count($laneKeys)).') ORDER BY id',
            $laneKeys,
        ) as $row) {
            $lanes[$row->string('lane_key')] = $row->string('id');
        }

        return $lanes;
    }

    public function readSubjectSnapshots(WorkInput $input): SubjectLockSnapshot|AuthorityGap
    {
        $documentId = null;
        if ($input instanceof PrepareInput || $input instanceof ScreeningInput) {
            $documentId = LedgerRow::one('SELECT document_id FROM prc_document_versions WHERE id=?', [$input->documentVersionId])?->int('document_id');
            if ($documentId === null) {
                return AuthorityGap::SubjectMissing;
            }
        }
        $analysis = $this->analysisSubjects($input);
        if (($input instanceof ExtractionWindowInput || $input instanceof DocumentExtractionInput || $input instanceof PublicationInput) && $analysis === null) {
            return AuthorityGap::SubjectMissing;
        }
        $subjects = [];
        foreach ($this->resolver->subjects($input, $documentId, $analysis) as $subject) {
            $headColumn = self::headColumn($subject->kind);
            $row = LedgerRow::one('SELECT '.$headColumn.' FROM '.$subject->kind->value.' WHERE id = ?', [self::subjectId($subject)]);
            if ($row === null) {
                return AuthorityGap::SubjectMissing;
            }
            $parent = $subject->kind === SubjectKind::DocumentVersion && $documentId !== null ? new SubjectKey(SubjectKind::Document, $documentId) : null;
            $subjects[] = new SubjectAuthoritySnapshot($subject, $parent, $row->int('head_generation'), null, null);
        }

        return new SubjectLockSnapshot($subjects);
    }

    /**
     * Tier 1 (control closure FOR SHARE) и Tier 1b (handler-version eligibility FOR SHARE).
     *
     * @param  list<AuthoritySnapshot|EligibilityAuthority>  $snapshots
     * @param  list<string>  $extraControlScopeKeys
     * @return array{enabledKeys: list<string>, healthyIds: list<string>, capacity: array<string, CapacityAuthority>}|PrefixFailure
     */
    public function lockControlAndHandlerTiers(array $snapshots, array $extraControlScopeKeys = []): array|PrefixFailure
    {
        $expectedControls = [];
        $expectedHandlers = [];
        $capacity = [];
        foreach ($snapshots as $authority) {
            $controls = $authority instanceof AuthoritySnapshot ? $authority->controls : $authority['controls'];
            $handler = $authority instanceof AuthoritySnapshot ? $authority->handler : $authority['handler'];
            $members = $authority instanceof AuthoritySnapshot ? $authority->capacity : $authority['capacity'];
            foreach ($controls as $scope) {
                $expectedControls[$scope->scopeKey] = $scope->id->value;
            }
            $expectedHandlers[$handler->id->value] = $handler;
            foreach ($members as $member) {
                $capacity[$member->key()] = $member;
            }
        }
        $missingExtra = [];
        foreach ($extraControlScopeKeys as $scopeKey) {
            if ($scopeKey !== '' && ! isset($expectedControls[$scopeKey])) {
                $missingExtra[] = $scopeKey;
            }
        }
        $missingExtra = array_values(array_unique($missingExtra));
        if ($missingExtra !== []) {
            $loadedExtra = $this->readControlSnapshotsByKey($missingExtra);
            if (count($loadedExtra) !== count($missingExtra)) {
                return PrefixFailure::SnapshotChanged;
            }
            foreach ($loadedExtra as $scopeKey => $snapshot) {
                $expectedControls[$scopeKey] = $snapshot->id->value;
            }
        }
        ksort($expectedControls, SORT_STRING);
        $controlIds = array_values($expectedControls);
        $controls = LedgerRow::all(
            'SELECT id, scope_key, desired_mode FROM prc_control_scopes
             WHERE id IN ('.LedgerRow::placeholders(count($controlIds)).') ORDER BY scope_key COLLATE "C" FOR SHARE',
            $controlIds,
        );
        $lockedKeys = array_map(static fn (LedgerRow $row): string => $row->string('scope_key'), $controls);
        if ($lockedKeys !== array_keys($expectedControls)) {
            return PrefixFailure::SnapshotChanged;
        }
        $enabled = array_filter($controls, static fn (LedgerRow $row): bool => $row->string('desired_mode') === ControlMode::Enabled->value);
        $enabledKeys = array_values(array_map(static fn (LedgerRow $row): string => $row->string('scope_key'), $enabled));

        $handlerIds = array_keys($expectedHandlers);
        $handlers = LedgerRow::all(
            'SELECT id, state FROM prc_process_handler_holds WHERE id IN ('.LedgerRow::placeholders(count($handlerIds)).')
             ORDER BY stage::text COLLATE "C", handler_version COLLATE "C" FOR SHARE',
            $handlerIds,
        );
        if (count($handlers) !== count($handlerIds)) {
            return PrefixFailure::SnapshotChanged;
        }
        $healthyIds = array_values(array_map(
            static fn (LedgerRow $row): string => $row->string('id'),
            array_filter($handlers, static fn (LedgerRow $row): bool => $row->string('state') === HandlerEligibility::Healthy->value),
        ));

        return [
            'enabledKeys' => $enabledKeys,
            'healthyIds' => $healthyIds,
            'capacity' => $capacity,
        ];
    }

    /**
     * Tier 2: весь capacity set одним sorted FOR UPDATE; COUNT reservations только после locks.
     *
     * @param  array<string, CapacityAuthority>  $capacity
     * @return array<string, LockedLane>|PrefixFailure
     */
    public function lockLaneTier(array $capacity, bool $readOnly = false): array|PrefixFailure
    {
        $laneIds = array_map(
            static fn (CapacityAuthority $member): string => $member->id->value,
            array_values(array_filter($capacity, static fn (CapacityAuthority $member): bool => $member->kind === CapacityKind::Lane)),
        );
        sort($laneIds, SORT_STRING);
        $in = LedgerRow::placeholders(count($laneIds));
        // A running owner needs the exact current lane set, but does not mutate its
        // capacity reservation. Shared locks retain the prefix fence against lane
        // configuration changes while allowing independent admitted owners to validate.
        $lock = $readOnly ? 'FOR SHARE' : 'FOR NO KEY UPDATE';
        $laneRows = LedgerRow::all(
            "SELECT id, lane_key, parent_lane_id, max_outstanding, max_running,
                    fairness_cursor::text AS fairness_cursor, fairness_cursor_schema_version
             FROM prc_process_lanes WHERE id IN ({$in}) ORDER BY id {$lock}",
            $laneIds,
        );
        if (count($laneRows) !== count($laneIds)) {
            return PrefixFailure::SnapshotChanged;
        }
        $counts = [];
        foreach (LedgerRow::all(
            "SELECT lane_id, count(*) AS outstanding, count(*) FILTER (WHERE state = '".AdmissionGroupState::Running->value."') AS running
             FROM prc_process_reservations WHERE lane_id IN ({$in}) GROUP BY lane_id",
            $laneIds,
        ) as $count) {
            $counts[$count->string('lane_id')] = [$count->int('outstanding'), $count->int('running')];
        }
        $lanes = [];
        foreach ($laneRows as $row) {
            [$outstanding, $running] = $counts[$row->string('id')] ?? [0, 0];
            $lanes[$row->string('lane_key')] = new LockedLane(
                $row->string('id'), $row->string('lane_key'), $row->nullableString('parent_lane_id'),
                $row->int('max_outstanding'), $row->int('max_running'), $outstanding, $running,
                $row->string('fairness_cursor'), $row->int('fairness_cursor_schema_version'),
            );
        }

        return $lanes;
    }

    /**
     * @return array<string, LockedSubject>|PrefixFailure keyed by SubjectKey::key()
     */
    public function lockSubjects(AuthoritySnapshot $snapshot): array|PrefixFailure
    {
        CallerTransaction::require('Process subject locks');
        $subjects = [];
        foreach ($snapshot->subjects->subjects as $expected) {
            $locked = $this->lockSingleSubject($expected);
            if ($locked instanceof PrefixFailure) {
                return $locked;
            }
            $subjects[$expected->subject->key()] = $locked;
        }

        if (! $this->validateSnapshotSubjects($snapshot, $subjects)) {
            return PrefixFailure::SnapshotChanged;
        }

        return $subjects;
    }

    /**
     * Блокирует уникальные subjects всех snapshots в детерминированном порядке (kind, id).
     *
     * @param  non-empty-list<AuthoritySnapshot>  $snapshots
     * @return array<string, array<string, LockedSubject>>|PrefixFailure keyed by work_id -> SubjectKey::key()
     */
    public function lockSubjectsMulti(array $snapshots): array|PrefixFailure
    {
        CallerTransaction::require('Process multi-work subject locks');
        $unique = [];
        foreach ($snapshots as $snapshot) {
            foreach ($snapshot->subjects->subjects as $expected) {
                $key = $expected->subject->key();
                if (isset($unique[$key])) {
                    if ($unique[$key]->headGeneration !== $expected->headGeneration) {
                        return PrefixFailure::SnapshotChanged;
                    }

                    continue;
                }
                $unique[$key] = $expected;
            }
        }
        $ordered = array_values($unique);
        usort($ordered, static function (SubjectAuthoritySnapshot $a, SubjectAuthoritySnapshot $b): int {
            $table = $a->subject->kind->value <=> $b->subject->kind->value;
            if ($table !== 0) {
                return $table;
            }
            $left = $a->subject->id;
            $right = $b->subject->id;

            return is_int($left) && is_int($right) ? $left <=> $right : $a->subject->key() <=> $b->subject->key();
        });

        $lockedByKey = [];
        foreach ($ordered as $expected) {
            $locked = $this->lockSingleSubject($expected);
            if ($locked instanceof PrefixFailure) {
                return $locked;
            }
            $lockedByKey[$expected->subject->key()] = $locked;
        }

        $byWork = [];
        foreach ($snapshots as $snapshot) {
            $subjects = [];
            foreach ($snapshot->subjects->subjects as $expected) {
                $key = $expected->subject->key();
                $subjects[$key] = $lockedByKey[$key] ?? throw new \LogicException("Missing locked subject: {$key}.");
            }
            if (! $this->validateSnapshotSubjects($snapshot, $subjects)) {
                return PrefixFailure::SnapshotChanged;
            }
            $byWork[$snapshot->workId->value->value] = $subjects;
        }

        return $byWork;
    }

    private function lockSingleSubject(SubjectAuthoritySnapshot $expected): LockedSubject|PrefixFailure
    {
        $revision = $expected->subject->kind === SubjectKind::CrawlBlock ? 'input_revision' : 'NULL::bigint';
        $headColumn = self::headColumn($expected->subject->kind);
        $currentVersion = $expected->subject->kind === SubjectKind::Document ? 'current_version_id' : 'NULL::bigint';
        $extra = match ($expected->subject->kind) {
            SubjectKind::DocumentVersion => "analysis_generation,current_analysis_run_id,
                    (SELECT r.expected_document_head_generation FROM prc_analysis_runs r WHERE r.id=current_analysis_run_id) AS expected_document_head_generation,
                    (SELECT encode(r.recipe_hash,'hex') FROM prc_analysis_runs r WHERE r.id=current_analysis_run_id) AS current_recipe_hex,
                    (SELECT encode(r.representation_hash,'hex') FROM prc_analysis_runs r WHERE r.id=current_analysis_run_id) AS current_representation_hex",
            SubjectKind::AnalysisRun => "encode(recipe_hash,'hex') AS recipe_hex,run_role,input_mode,expected_document_head_generation,expected_analysis_generation",
            default => 'NULL::bigint AS analysis_generation',
        };
        $row = LedgerRow::one(
            "SELECT {$headColumn}, {$revision} AS input_revision, {$currentVersion} AS current_version_id,{$extra} FROM {$expected->subject->kind->value} WHERE id = ? FOR NO KEY UPDATE",
            [self::subjectId($expected->subject)],
        );
        if ($row === null || $row->int('head_generation') !== $expected->headGeneration) {
            return PrefixFailure::SnapshotChanged;
        }
        $kind = $expected->subject->kind;
        $currentRun = $kind === SubjectKind::DocumentVersion ? $row->nullableString('current_analysis_run_id') : null;

        return new LockedSubject(
            $expected->subject,
            $row->int('head_generation'),
            $row->nullableInt('input_revision'),
            $row->nullableInt('current_version_id'),
            $kind === SubjectKind::DocumentVersion ? $row->int('analysis_generation') : null,
            $currentRun === null ? null : new ProcessUuid($currentRun),
            $kind === SubjectKind::AnalysisRun ? new ContentHash($row->string('recipe_hex')) : null,
            in_array($kind, [SubjectKind::AnalysisRun, SubjectKind::DocumentVersion], true) ? $row->nullableInt('expected_document_head_generation') : null,
            $kind === SubjectKind::AnalysisRun ? $row->int('expected_analysis_generation') : null,
            ($hash = $row->nullableString('current_recipe_hex')) === null ? null : new ContentHash($hash),
            ($hash = $row->nullableString('current_representation_hex')) === null ? null : new ContentHash($hash),
            $kind === SubjectKind::AnalysisRun ? AnalysisRunRole::from($row->string('run_role')) : AnalysisRunRole::Default,
            $kind === SubjectKind::AnalysisRun ? AnalysisInputMode::from($row->string('input_mode')) : null,
        );
    }

    /** @param array<string, LockedSubject> $subjects */
    private function validateSnapshotSubjects(AuthoritySnapshot $snapshot, array $subjects): bool
    {
        if ($snapshot->input instanceof PrepareInput || $snapshot->input instanceof ScreeningInput) {
            $version = LedgerRow::one('SELECT v.document_id,d.current_version_id FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id WHERE v.id=?', [$snapshot->input->documentVersionId]);
            $parent = null;
            foreach ($snapshot->subjects->subjects as $s) {
                if ($s->subject->kind === SubjectKind::Document) {
                    $parent = self::subjectId($s->subject);
                }
            }
            if ($version === null || $version->int('document_id') !== $parent) {
                return false;
            }
        }

        if ($snapshot->input instanceof ExtractionWindowInput || $snapshot->input instanceof DocumentExtractionInput || $snapshot->input instanceof PublicationInput) {
            $current = $this->analysisSubjects($snapshot->input);
            if ($current === null) {
                return false;
            }
            $keys = array_map(static fn (SubjectKey $s): string => $s->key(), $this->resolver->subjects($snapshot->input, analysis: $current));
            $expectedKeys = array_keys($subjects);
            sort($keys);
            sort($expectedKeys);
            if ($keys !== $expectedKeys) {
                return false;
            }
        }

        return true;
    }

    public static function headColumn(SubjectKind $kind): string
    {
        return match ($kind) {
            SubjectKind::DocumentVersion, SubjectKind::AnalysisWindow => '1::bigint AS head_generation',
            SubjectKind::AnalysisRun => 'generation AS head_generation',
            default => 'head_generation',
        };
    }

    public function analysisSubjects(WorkInput $input): ?AnalysisSubjects
    {
        if (! $input instanceof ExtractionWindowInput && ! $input instanceof DocumentExtractionInput && ! $input instanceof PublicationInput) {
            return null;
        }
        $window = $input instanceof ExtractionWindowInput;
        $row = LedgerRow::one(
            'SELECT v.document_id,v.id AS version_id,r.id AS run_id,'.($window ? 'w.id' : 'NULL::uuid').
            ' AS window_id FROM prc_analysis_runs r JOIN prc_document_versions v ON v.id=r.document_version_id '.
            ($window ? 'JOIN prc_analysis_windows w ON w.run_id=r.id ' : '').'WHERE r.id=?'.($window ? ' AND w.window_key=?' : ''),
            [$input->analysisRunId->value, ...($window ? [$input->windowKey] : [])],
        );

        return $row === null ? null : new AnalysisSubjects(
            $row->int('document_id'),
            $row->int('version_id'),
            new ProcessUuid($row->string('run_id')),
            ($id = $row->nullableString('window_id')) === null ? null : new ProcessUuid($id),
        );
    }

    /** @return list<CapacityAuthority> */
    public function analysisStorage(WorkId $work, StageCode $code): array
    {
        $required = $this->resolver->requiresAnalysisStorageLocks($code);
        if (! $required) {
            return [];
        }

        return array_map(
            static fn (LedgerRow $row): CapacityAuthority => new CapacityAuthority(CapacityKind::Storage, new ProcessUuid($row->string('domain_id'))),
            LedgerRow::all('SELECT DISTINCT domain_id FROM prc_storage_reservations WHERE work_id=? ORDER BY domain_id', [$work->value->value]),
        );
    }

    /** @param list<ProcessUuid> $domains */
    public function lockStorageDomains(array $domains): void
    {
        $ids = array_values(array_unique(array_map(static fn (ProcessUuid $id): string => $id->value, $domains)));
        if ($ids === []) {
            return;
        }
        sort($ids, SORT_STRING);
        $rows = LedgerRow::all(
            'SELECT id FROM prc_storage_domains WHERE id IN ('.LedgerRow::placeholders(count($ids)).') ORDER BY id FOR UPDATE',
            $ids,
        );
        if (count($rows) !== count($ids)) {
            throw new \LogicException('Missing declared storage capacity authority.');
        }
    }

    /** @param list<string> $laneIds */
    public function activeGroup(WorkId $workId, array $laneIds): ?AdmissionGroupSnapshot
    {
        $group = LedgerRow::one(
            "SELECT id, dispatch_generation, version, encode(required_lane_set_hash, 'hex') AS lane_set_hash, attempt_id
             FROM prc_admission_groups WHERE work_id = ? AND state <> '".AdmissionGroupState::Released->value."'",
            [$workId->value->value],
        );
        if ($group === null) {
            return null;
        }
        $members = array_map(
            static fn (LedgerRow $row): string => $row->string('lane_id'),
            LedgerRow::all('SELECT lane_id FROM prc_process_reservations WHERE admission_group_id = ? ORDER BY lane_id', [$group->string('id')]),
        );
        if ($members === [] || array_diff($members, $laneIds) !== []) {
            return null;
        }
        $attemptId = $group->nullableString('attempt_id');

        return new AdmissionGroupSnapshot(
            new ProcessUuid($group->string('id')),
            $group->int('dispatch_generation'),
            $group->int('version'),
            new ContentHash($group->string('lane_set_hash')),
            array_map(static fn (string $id): ProcessUuid => new ProcessUuid($id), $members),
            $attemptId === null ? null : new ProcessUuid($attemptId),
        );
    }

    private static function subjectId(SubjectKey $subject): int|string
    {
        return is_int($subject->id) ? $subject->id : $subject->id->value;
    }
}
