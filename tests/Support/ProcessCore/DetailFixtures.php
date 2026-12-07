<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\ProcurementSnapshotData;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Crawler\DetailFinalizer;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Crawler\StatusFinalizer;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Acquisition\Detail\DetailStageCodec;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use App\Services\Procurement\Acquisition\Detail\IdentityResolver;
use App\Services\Procurement\Acquisition\Detail\SnapshotFinalizer;
use App\Services\Procurement\Acquisition\Status\StatusStageCodec;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Procurement\SnapshotFactory;

final class DetailFixtures
{
    public static function bind(): void
    {
        ExecutionFixtures::authority([StageCode::Detail, StageCode::StatusRefresh]);
        self::bindLocal();
    }

    public static function bindLocal(): void
    {
        $codec = new DetailValueCodec(EisDetailExtension::class);
        app()->instance(DetailValueCodec::class, $codec);
        foreach ([StageCode::Detail, StageCode::StatusRefresh] as $stage) {
            ExecutionFixtures::registerHandler($stage);
        }
        app(StageRegistry::class)->bindFinalization(StageCode::Detail, new DetailStageCodec($codec), app(DetailFinalizer::class));
        app(StageRegistry::class)->bindFinalization(StageCode::StatusRefresh, new StatusStageCodec($codec), app(StatusFinalizer::class));
    }

    public static function input(WorkId $work): WorkInput
    {
        $row = LedgerRow::one('SELECT input_payload::text AS payload FROM prc_process_work WHERE id=?', [$work->value->value])
            ?? throw new \LogicException('Missing fixture work');

        return (new ProcessPayloadCodec)->decodeInput(new VersionedPayload($row->string('payload'), 1));
    }

    public static function ingest(
        ProcurementSnapshotData $data,
        ?ProcessUuid $processRunId = null,
        ?Carbon $observedAt = null,
    ): Procurement {
        return DB::transaction(static function () use ($data, $processRunId, $observedAt): Procurement {
            $identity = app(IdentityResolver::class)->resolve($data->registryId, $data->identity);
            $finalizer = app(SnapshotFinalizer::class);
            [$locked] = $finalizer->lockIdentities([$identity]);

            return $finalizer->persistLocked($data, $locked, $processRunId, $observedAt);
        });
    }

    /** @return array{p: Procurement, input: DetailInput, work: WorkId, request: DetailRequest} */
    public static function work(?Registry $registry = null, string $value = 'detail-fixture', string $stage = 'Подача заявок', string $adapterVersion = 'fixture-detail/1'): array
    {
        $registry ??= Registry::factory()->eis()->create();
        $p = self::ingest(SnapshotFactory::make($registry, ['registryNumber' => $value, 'sourceStage' => $stage]));
        $intent = LedgerFixtures::uuid();
        $input = new DetailInput($p->id, $intent, $p->head_generation, ContentHash::of('semantic'), ContentHash::of('access'), $adapterVersion);
        $request = new DetailRequest('fz44', app(IdentityResolver::class)->forRegistry($registry->id, $value)->source, new CursorEnvelope('eis.card', 1, 'ea20'));
        $work = DB::transaction(function () use ($p, $intent, $input, $request): WorkId {
            app(WorkStoreRepository::class)->storeIntent($intent, ContentHash::of($intent->value), StageCode::Detail, new SubjectKey(SubjectKind::Procurement, $p->id),
                $input->semanticPolicyHash, $input->accessPolicyHash, 1, $p->head_generation, IntentState::Active);
            app(DetailSnapshotRepository::class)->saveRequest($p->id, $p->head_generation, $intent, $request);

            $run = LedgerFixtures::uuid();
            app(RunStoreRepository::class)->storeRun($run,
                RunKind::Manual, null, null,
                new VersionedPayload('{"fixture":"detail"}', 1), null, LedgerFixtures::uuid(), LedgerFixtures::uuid());

            return LedgerFixtures::storeWork($input, $intent, $run);
        });

        return compact('p', 'input', 'work', 'request');
    }

    public static function snapshot(DetailRequest $request, string $part, Completeness $complete = Completeness::Complete, string $body = 'A', ?string $revision = null): ProcurementSnapshot
    {
        return new ProcurementSnapshot($request->identity, 'Поставка бумаги офисной', 'Подача заявок', [], [], [], [],
            [new SnapshotPart($part, $complete, true, ContentHash::of($body), new \DateTimeImmutable('2026-01-01'))], sourceRevision: $revision);
    }
}
