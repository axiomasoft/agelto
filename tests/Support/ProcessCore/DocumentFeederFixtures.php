<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;
use Mockery;
use Webmozart\Assert\Assert;

/** Fixture analysis stays entirely in tests. Same input semantics for manual and both platform cohorts. */
final class DocumentFeederFixtures
{
    public static function reference(string $key): int
    {
        $detail = DetailFixtures::work(Registry::query()->where('code', 'fz44')->first(), value: $key);
        $reference = new DocumentReference($detail['request']->identity, $key, 'source.pdf',
            new SafeUrl('https://example.test/source.pdf'), new SourceDocumentKey('source:'.$key, 1));

        return DB::transaction(fn () => app(DocumentCatalogRepository::class)
            ->upsertReference($detail['p'], $reference, ContentHash::of('access'))->reference->value);
    }

    /** Real document/version/run owners. No file transfer or provider calls. */
    public static function work(StageCode $stage, ?int $document = null): WorkId
    {
        $document ??= Document::factory()->create()->id;
        if ($stage === StageCode::Download) {
            return LedgerFixtures::storeWork(LedgerFixtures::downloadInput($document, LedgerFixtures::uuid()));
        }

        $version = DocumentVersion::factory()->create(['document_id' => $document]);
        $head = DB::table('prc_documents')->where('id', $document);
        $revision = Assert::integer($head->soleValue('head_generation'));
        if ($stage === StageCode::Prepare) {
            $input = new PrepareInput($version->id, LedgerFixtures::hash('prepare'));
        } else {
            $head->update(['status' => 'prepared']);
            $representation = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);
            $run = AiFixtures::pinScreening($representation->id);
            $revision = $run->expectedAnalysisGeneration;
            $input = match ($stage) {
                StageCode::Screening => new ScreeningInput($version->id, $run->representationHash, $run->recipe->hash),
                StageCode::Extraction => new DocumentExtractionInput($run->id, $run->recipe->hash),
                StageCode::Publication => new PublicationInput($run->id, $run->recipe->hash, $run->generation),
                default => throw new \LogicException('Expected a document stage.'),
            };
        }

        $id = new WorkId(LedgerFixtures::uuid());
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $id, input: $input, inputRevision: $revision, intentId: null, cohortKey: 'manual',
            platformId: null, originRunId: null, priority: 100,
            eventId: LedgerFixtures::uuid(), projectionMessageId: LedgerFixtures::uuid(),
        ));

        return $id;
    }

    /** Allow a screening route for new references only. Never call a provider for prepared fixtures. */
    public static function sourceProducer(): AnalysisFeeder
    {
        $selector = Mockery::mock(AnalysisTargetSelector::class);
        $selector->allows('selectForLocalInput')->andReturn(
            new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'selected-model', 'route/1', [], []),
        );
        $selector->allows('selectForDocument')->andThrow(new OperationDenied('fixture_source_only'));

        return app()->makeWith(AnalysisFeeder::class, ['selector' => $selector]);
    }

    public static function analysis(string $cohort): WorkId
    {
        $manual = $cohort === 'manual';
        $code = $manual ? 'fixture-manual' : substr($cohort, strlen('platform:'));
        $platform = Platform::query()->firstOrCreate(['code' => $code],
            ['name' => $code, 'base_url' => 'https://'.$code.'.test', 'is_active' => false, 'is_public' => ! $manual]);
        $procurement = null;
        if (! $manual) {
            $registry = Registry::query()->firstOrCreate(['platform_id' => $platform->id, 'code' => 'fixture'],
                ['name' => 'Fixture', 'settings' => []]);
            $procurement = Procurement::factory()->create(['registry_id' => $registry->id, 'platform_id' => $platform->id])->id;
        }
        $doc = Document::factory()->create(['procurement_id' => $procurement, 'platform_id' => $platform->id]);
        $cohort = $manual ? 'manual' : 'platform:'.$platform->code;
        $revision = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload('immutable fixture source', DocumentStorageFixtures::domain()));
        $domain = DocumentStorageFixtures::domain();
        $prepared = DocumentStorageFixtures::upload('anchored fixture representation', $domain);
        $representationId = app(ProcessTransaction::class)->run(function () use ($revision, $prepared, $domain): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked($revision->head, $prepared, ContentHash::of('prepare-fixture/1'),
                RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain',
                new RepresentationCoverage(CoverageUnit::Page, 1,
                    [new DocumentRange(0, 1)], []));
        });
        $analysis = AiFixtures::pinScreening($representationId);
        $input = new ScreeningInput($revision->id, $analysis->representationHash, $analysis->recipe->hash);
        $id = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $id,
            input: $input,
            inputRevision: $analysis->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: $cohort,
            platformId: $platform->id,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        )));

        return $id;
    }

    public static function bindAnalysis(): void
    {
        FinalizeFixtures::bind(StageCode::Screening);
        app(StageRegistry::class)->bindHandler(StageCode::Screening, new FixtureAnalysisHandler);
    }
}
