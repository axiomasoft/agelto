<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;

final class PageRuntimeFixtures
{
    /**
     * @param  array<string,mixed>  $meta
     * @return array{AnalysisRunSnapshot,int,string}
     */
    public static function prepared(?PinnedLlmContext $context = null, ?CoverageStrategy $coverageStrategy = null, ?string $analyzerVersion = null, array $meta = []): array
    {
        $period = FinancialFixtures::reset();
        AiFixtures::storageDomains();
        ScreeningRuntimeFixtures::bind();
        app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
        app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
        app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);
        $base = AiFixtures::recipe($context);
        $recipe = (new AnalysisRecipeFactory)->make(
            $base->preparationHash,
            $base->llm,
            $coverageStrategy ?? new CoverageStrategy(2, 0),
            analyzerVersion: $analyzerVersion ?? 'estimate-pages/1',
        );
        $document = DocumentStorageFixtures::document();
        $domain = DocumentStorageFixtures::domain();
        $version = DocumentStorageFixtures::observe(new DocumentHead($document->id, 1, null), DocumentStorageFixtures::upload('immutable PDF bytes', $domain));
        $text = "[page:1]\nСмета1 строка1\nСмета1 строка2\n[page:2]\nСмета1 строка3\n[page:3]\nСмета2 строка1\n[page:4]\nСмета2 строка2\n";
        if ($analyzerVersion === AnalysisRecipe::POSITION_ANALYZER) {
            $text = "[page:1]\n1 Работа 10\n2 Работа 20\n3 Работа 30\n[page:2]\n4 Работа 40\n[page:3]\n5 Работа 50\n[page:4]\n6 Работа 60\n";
            $stream = fopen('php://memory', 'w+');
            fwrite($stream, $text);
            $meta['position_manifest'] = PositionManifestBuilder::pdf($stream, false)->fields();
            fclose($stream);
        }
        $upload = DocumentStorageFixtures::upload($text, $domain);
        $coverage = new RepresentationCoverage(CoverageUnit::Page, 4, [new DocumentRange(0, 4)], [],
            array_map(static fn (int $page): PreparePage => new PreparePage($page, PageTextStatus::NativeText), range(1, 4)), 'complete');
        $source = (new AnalysisRepresentation)->source($text, ContentHash::of($text), $coverage->json(), isset($meta['position_manifest']) ? $meta : null);
        $rep = app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $recipe, $coverage, $meta): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked($version->head, $upload, $recipe->preparationHash,
                RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage, $meta);
        });
        $run = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $version->id, $rep, $upload->hash, $recipe, 1, $version->head->generation, 2, 'fixture', source: $source);

        return [$run, $document->id, $period];
    }

    /** @return array{AnalysisRunSnapshot,int,string} */
    public static function preparedBacklog(int $count): array
    {
        [$run, $documentId, $period] = self::prepared();
        // Reuse two canonical fixture blobs. Each pending document has its own version and complete representation.
        DB::transaction(function () use ($documentId, $run, $count): void {
            DB::insert("INSERT INTO prc_documents (uuid,platform_id,title,status,head_generation)
                SELECT gen_random_uuid(),d.platform_id,'backlog-'||n,'prepared',2
                FROM prc_documents d CROSS JOIN generate_series(1,?::int) n WHERE d.id=?", [$count - 1, $documentId]);
            DB::insert('INSERT INTO prc_document_versions
                (document_id, revision_no, blob_id, first_seen_at, content_hash, size_bytes, filename, extension, mime, storage_path, disk, downloaded_at)
                SELECT d.id,1,v.blob_id,v.first_seen_at,v.content_hash,v.size_bytes,v.filename,v.extension,v.mime,v.storage_path,v.disk,v.downloaded_at
                FROM prc_documents d CROSS JOIN prc_document_versions v WHERE d.id<>? AND v.id=?', [$documentId, $run->documentVersionId]);
            DB::update('UPDATE prc_documents d SET current_version_id=v.id FROM prc_document_versions v WHERE v.document_id=d.id AND d.id<>?', [$documentId]);
            DB::insert('INSERT INTO prc_document_representations
                (document_version_id,kind,blob_id,preparation_recipe_hash,content_hash,range_key,tool_version,coverage_manifest,
                    coverage_manifest_schema_version,storage_path,disk,size_bytes,mime,generated_at)
                SELECT v.id,r.kind,r.blob_id,r.preparation_recipe_hash,r.content_hash,r.range_key,r.tool_version,r.coverage_manifest,
                    r.coverage_manifest_schema_version,r.storage_path,r.disk,r.size_bytes,r.mime,r.generated_at
                FROM prc_document_versions v CROSS JOIN prc_document_representations r WHERE v.id<>? AND r.id=?',
                [$run->documentVersionId, $run->representationId]);
        });

        return [$run, $documentId, $period];
    }

    /** @return array{WorkId,ExecutionLease,AnalysisRunSnapshot,string} */
    public static function work(?PinnedLlmContext $context = null, ?CoverageStrategy $coverageStrategy = null, ?string $analyzerVersion = null): array
    {
        [$run, $documentId, $period] = self::prepared($context, $coverageStrategy, $analyzerVersion);
        $work = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(function () use ($run, $documentId, $work): void {
            DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$documentId]);
            DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
            app(AnalysisRepository::class)->storeRunLocked($run);
            app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                id: $work,
                input: new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
                inputRevision: $run->expectedAnalysisGeneration,
                intentId: null,
                cohortKey: 'manual',
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ));
        });

        return [$work, FinalizeFixtures::running($work), $run, $period];
    }

    public static function capture(ExecutionLease $lease, AnalysisRunSnapshot $run, string $period, string $raw,
        ?PageRange $range = null, string $finish = 'STOP', int $ordinal = 0): void
    {
        $purpose = $range === null ? TaskPurpose::Screening : TaskPurpose::Discovery;
        $snapshot = $run->recipe->tasks->task($purpose);
        $plan = new ProviderOperationPlan(new RequestIdentity($run->recipe->hash->hex,
            $range === null ? $run->screeningInputHash()->hex : $run->discoveryInputHash($range)->hex,
            OperationPurpose::Generate, $ordinal, $run->id->value), $run->recipe->llm, FinancialFixtures::pricing(), $lease->workId->value->value,
            generation: new ProviderGenerationInput($snapshot->prompt, 'fixture input', (new ProviderSchemaCompiler)->compile($snapshot->schema), purpose: $purpose));
        $operation = app(AnalysisCallCoordinator::class)->authorize($lease, $run->id, $plan, $period);
        FinancialFixtures::claim($operation);
        $body = json_encode(['fixture_receipt' => 1, 'outcome' => 'success', 'cost' => '0.00200001',
            'candidates' => [['finishReason' => $finish, 'content' => ['parts' => [['text' => $raw]]]]]], JSON_THROW_ON_ERROR);
        app(RequestLedger::class)->capture(app(RequestRepository::class)->get($operation->physicalCallId), 200, $body);
    }
}
