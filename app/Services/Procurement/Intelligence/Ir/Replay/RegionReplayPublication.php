<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\DeliveryOutcome;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Intelligence\Ir\ReplayCandidateRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionCheckpoint;
use App\Repositories\Procurement\Intelligence\Regions\RegionEstimateBatch;
use App\Repositories\Procurement\Intelligence\Regions\RegionReplayRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Intelligence\Regions\RegionInput;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkRunner;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Throwable;

/**
 * Доставляет только адресные работы действующего плана. Единственное извлечение
 * в CLI — локальный разбор проекта договора. У ТЗ допускается только публикация.
 *
 * @phpstan-type Result array{scope:string,status:string}
 */
final readonly class RegionReplayPublication
{
    private const array ROLES = ['estimate' => 'estimates', 'tech_spec' => 'tech_spec', 'contract_draft' => 'contract_draft'];

    public function __construct(
        private RegionReplayRepository $repository,
        private ProcessPolicy $policy,
        private ControlRepository $controls,
        private CurrentDocumentIr $current,
        private DocumentIrRepository $store,
    ) {}

    public static function allowed(int $actor): bool
    {
        $user = User::query()->find($actor);

        return $user && $user->hasPermission(AnalysisPermission::Create)
            && $user->hasPermission(ProcessControlPermission::LaunchRun)
            && $user->hasPermission(DocumentPermission::ViewAny)
            && $user->hasPermission(DocumentPermission::View);
    }

    /** @return array{scope:string,dry_run:bool,documents:int,published:int,verified:int,ready:int,errors:int,by_scope:array<string,array<string,int>>} */
    public function replay(int $actor, int $procurement, string $scope, int $limit, bool $dry): array
    {
        $counts = ['published' => 0, 'verified' => 0, 'ready' => 0, 'errors' => 0];
        $documents = 0;
        $byScope = [];
        foreach (app(ReplayCandidateRepository::class)->cursorCandidates($procurement, $limit) as $candidate) {
            $documents++;
            try {
                $results = $this->document($candidate, $actor, $scope, $dry);
            } catch (Throwable $failure) {
                ProcessLog::sinkFailed('region_replay_source', $failure);
                $results = [['scope' => $scope, 'status' => 'source_unavailable']];
            }
            foreach ($results as $result) {
                $key = $result['scope'];
                $status = $result['status'];
                $byScope[$key][$status] = ($byScope[$key][$status] ?? 0) + 1;
                if ($status !== 'unmatched') {
                    $counts[isset($counts[$status]) ? $status : 'errors']++;
                }
            }
        }

        return ['scope' => $scope, 'dry_run' => $dry, 'documents' => $documents, ...$counts, 'by_scope' => $byScope];
    }

    /** One screened run, including all its sibling tables when publication is atomic. */
    public function targeted(IrReplayCandidate $candidate, int $actor, string $run): string
    {
        if (! config()->boolean('intel.ir.enabled') || ! config()->boolean('intel.ir.region_dispatch') || $run === '') {
            return 'not_admitted';
        }
        $results = $this->document($candidate, $actor, 'all', false, $run);

        return count($results) === 1 ? $results[0]['status'] : 'plan_mismatch';
    }

    private function visible(IrReplayCandidate $candidate, int $actor): bool
    {
        $document = $this->repository->owner($candidate);

        return $document !== null && self::allowed($actor)
            && User::query()->find($actor)?->hasPermission(DocumentPermission::View, $document) === true
            && ($this->store->findMetaBySha256($candidate->contentSha256)['ir_storage'] ?? null) === DocumentIrEnvelope::STORAGE_INLINE_ZSTD;
    }

    /** @return list<Result> */
    private function document(IrReplayCandidate $candidate, int $actor, string $scope, bool $dry, ?string $selected = null): array
    {
        $ir = $this->visible($candidate, $actor) ? $this->current->read($candidate->versionId, $candidate->contentSha256) : null;
        if ($ir === null || $ir->builderVersion !== DocumentIrEnvelope::BUILDER_VERSION || ($ir->meta['gaps'] ?? null) !== []) {
            return [['scope' => $scope, 'status' => 'source_unavailable']];
        }
        $digest = hash('sha256', $ir->toCanonicalJson());
        $bindings = $this->repository->bindings($candidate, $digest);
        $plan = (new RegionPlanner)->plan($ir);
        if (count($plan) !== count($bindings)) {
            return [['scope' => $scope, 'status' => 'plan_mismatch']];
        }
        $runs = $results = [];
        foreach ($plan as $i => $part) {
            $role = self::ROLES[$part['analyzer']] ?? null;
            if ($role === null || ($scope !== 'all' && $scope !== $role)) {
                continue;
            }
            $row = $bindings[$i] ?? throw new \LogicException('Region order mismatch.');
            $run = $row->nullableString('analysis_run_id');
            if ($selected !== null && $run !== $selected) {
                continue;
            }
            if ($row->string('analyzer') !== $part['analyzer'] || hash('sha256', $part['text']) !== $row->string('input_hash')
                || json_decode($row->string('addresses'), true, flags: JSON_THROW_ON_ERROR) !== $part['addresses']) {
                $results[] = ['scope' => $role, 'status' => 'plan_mismatch'];
                if ($run !== null) {
                    $runs[$run] = null;
                }
            } elseif ($run === null || $row->nullableString('screened_type') !== $part['analyzer']) {
                $results[] = ['scope' => $role, 'status' => 'not_admitted'];
            } elseif (! array_key_exists($run, $runs)) {
                $runs[$run] = $row;
            }
        }
        foreach ($runs as $row) {
            if ($row === null) {
                continue;
            }
            try {
                $status = $this->advance($candidate, $row, $actor, $dry, $ir);
            } catch (Throwable $failure) {
                ProcessLog::sinkFailed('region_replay_publication', $failure);
                $status = 'validation_failed';
            }
            $results[] = ['scope' => self::ROLES[$row->string('analyzer')] ?? throw new \LogicException('Unknown analyzer.'), 'status' => $status];
        }

        return $results ?: [['scope' => $scope, 'status' => 'unmatched']];
    }

    private function advance(IrReplayCandidate $candidate, LedgerRow $row, int $actor, bool $dry, DocumentIrEnvelope $ir): string
    {
        $id = new ProcessUuid($row->string('analysis_run_id'));
        $role = $row->string('analyzer');
        if ($row->string('publication_status') === 'published') {
            return $this->verified($row) ? 'verified' : 'checkpoint_mismatch';
        }
        if ($row->string('publication_status') !== 'unpublished' || ! $this->visible($candidate, $actor)) {
            return 'not_admitted';
        }
        $recipe = new ContentHash($row->string('recipe'));
        $pub = new PublicationInput($id, $recipe, $row->int('generation'));
        $batch = null;
        if ($role === 'estimate') {
            if ($row->string('analysis_track') !== RegionEstimates::VERSION) {
                return 'wrong_track';
            }
            $batch = app(RegionEstimateBatch::class)->missingForReplay(app(AnalysisRepository::class)->getRun($id), $ir);
        } else {
            if (! config()->boolean('ai.'.$role.'_extraction_enabled') || app(RegionInput::class)->text($id->value) === null) {
                return 'region_unavailable';
            }
            if ($role === 'contract_draft' && $this->repository->work($id->value, $pub) === null) {
                $status = $this->deliver($id, new DocumentExtractionInput($id, $recipe), $dry);
                if ($status !== 'succeeded') {
                    return $status;
                }
            }
            $saved = app(IntelSynthesisRepository::class)->findCandidateForRun($candidate->versionId, $id);
            if (($saved['payload_storage'] ?? null) !== PayloadStorageCode::Inline) {
                return 'inline_candidate_required';
            }
        }
        if ($this->current->read($candidate->versionId, $candidate->contentSha256) === null) {
            return 'source_unavailable';
        }
        $status = $this->deliver($id, $pub, $dry, $batch);
        if ($status !== 'succeeded') {
            return $status;
        }

        return $this->verified($row) ? 'published' : 'checkpoint_mismatch';
    }

    private function verified(LedgerRow $row): bool
    {
        $state = RegionCheckpoint::verified($row->string('analysis_run_id'));

        return $state[$row->int('id')]['current'] ?? false;
    }

    private function deliver(ProcessUuid $run, WorkInput $input, bool $dry, ?string $batch = null): string
    {
        $row = $this->repository->work($run->value, $input);
        if ($row === null || $row->string('state') === 'succeeded') {
            return 'work_unavailable';
        }
        $keys = [];
        foreach (array_unique([$input->stage(), StageCode::Publication], SORT_REGULAR) as $stage) {
            foreach ($this->policy->workScopes($stage, $row->string('cohort_key')) as $definition) {
                $keys[$definition->key] = true;
            }
        }
        if (in_array(ControlMode::Paused, $this->controls->modes(array_keys($keys)), true)) {
            return 'paused';
        }
        if (config()->string('intel.payload.storage') !== AnalysisPayloadStore::MODE_INLINE_ONLY) {
            return 'external_storage';
        }
        if ($dry) {
            return 'ready';
        }
        $work = new WorkId(new ProcessUuid($row->string('id')));
        if ($row->string('state') !== 'admitted'
            && app(WorkFeeder::class)->admitTargeted($this->policy->parentLane($input->stage()), [$work]) !== 1) {
            return 'not_admitted';
        }
        $generation = $row->int('dispatch_generation') + (int) ($row->string('state') !== 'admitted');
        if ($batch !== null) {
            $this->repository->restoreBatch($run->value, $batch);
            app(RegionEstimateBatch::class)->verifySource(app(AnalysisRepository::class)->getRun($run));
        }
        $wake = $this->repository->delivery($work, $generation, $input);
        if ($wake === null || app(WorkRunner::class)->runDelivery($wake) !== DeliveryOutcome::Executed) {
            return 'delivery_rejected';
        }

        return $this->repository->work($run->value, $input)?->string('state') === 'succeeded' ? 'succeeded' : 'work_incomplete';
    }
}
