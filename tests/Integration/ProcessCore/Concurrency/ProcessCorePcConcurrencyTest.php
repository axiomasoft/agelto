<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Authority\FairnessCursor;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\AdmissionRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Process\Policy\ProcessSettingsReset;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('process-core-pc-fixes', 'claim-recovery-and-invariants', 'admission-fairness');

beforeEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});
afterEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

function pcConcurrencyBarrierCode(): string
{
    return <<<'PHP'
    $await = static function (Closure $predicate): void {
        $deadline = hrtime(true) + 8_000_000_000;
        while (! $predicate()) {
            if (hrtime(true) > $deadline) {
                throw new RuntimeException('PC concurrency PG barrier timed out.');
            }
            usleep(5000);
        }
    };
    $signal = static fn (int $key): bool => (int) \Illuminate\Support\Facades\DB::selectOne(
        "SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND granted",
        [$key],
    )->n > 0;
    PHP;
}

// ---------------------------------------------------------------------------
// PC-2: Live multi-connection PG 19 test proving Detail + Download NO LONGER
//       AB-BA deadlock (40P01) thanks to FOR NO KEY UPDATE!
// ---------------------------------------------------------------------------

test('PC-2 real PG: Detail (procurement -> document) и Download (document -> INSERT prc_events FK) не дают AB-BA deadlock 40P01', function (): void {
    FinalizeFixtures::authority([StageCode::Detail, StageCode::Download]);
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'source_document_key' => 'pc2-doc-'.$procurement->id,
        'source_key_version' => 1,
        'access_descriptor' => json_encode(['url' => 'https://zakupki.gov.ru/pc2'], JSON_THROW_ON_ERROR),
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'head_generation' => 1,
        'current_version_id' => null,
    ]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $document->id,
        'observed_at' => now(),
    ]);

    $domain = DocumentStorageFixtures::domain(10_000_000, 'pc2-conc');
    $artifact = DocumentStorageFixtures::upload('%PDF-1.4 pc2-concurrent-bytes', $domain);
    $blob = app(ProcessTransaction::class)->run(function () use ($domain, $artifact) {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(ArtifactRepository::class)->acquireLocked($artifact);
    });

    $detailWork = app(ProcessTransaction::class)->run(fn (): WorkId => ExecutionFixtures::store(LedgerFixtures::detailInput($procurement->id, LedgerFixtures::uuid()), 'manual', 100));
    $downloadWork = app(ProcessTransaction::class)->run(fn (): WorkId => ExecutionFixtures::store(LedgerFixtures::downloadInput($document->id, LedgerFixtures::uuid()), 'manual', 100));
    ExecutionFixtures::ensureWorkScopes(StageCode::Detail, 'manual');
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');

    $barriers = pcConcurrencyBarrierCode();

    // Worker A (Detail): locks prc_procurements FOR NO KEY UPDATE via SubjectRowLoader,
    // waits until Worker B locks prc_documents, then locks prc_documents via DocumentReferenceLocks.
    $detailWorker = $barriers.sprintf(
        '$detailWorkId = %s; $platformId = %d; $procurementId = %d; $sourceKey = %s;',
        var_export($detailWork->value->value, true),
        $procurement->platform_id,
        $procurement->id,
        var_export($document->source_document_key, true),
    ).<<<'PHP'
    \Tests\Support\ProcessCore\ExecutionFixtures::registerHandler(\App\Enums\Procurement\Process\Core\StageCode::Detail);
    $authority = app(\App\Repositories\Procurement\Process\Authority\AuthorityRepository::class);
    $snapshot = $authority->readAuthoritySnapshot(new \App\Dto\Procurement\Process\Primitives\WorkId(new \App\Dto\Procurement\Process\Primitives\ProcessUuid($detailWorkId)));

    \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        \Illuminate\Support\Facades\DB::statement("SET LOCAL lock_timeout = '5s'");
        $authority->lockSubjects($snapshot);
        \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(831001)');
        $await(static fn (): bool => $signal(831002));

        // Now acquire DocumentReferenceLocks (FOR NO KEY UPDATE OF d) — waits for Download to commit, NEVER deadlocks!
        $refLocks = new \App\Repositories\Procurement\Document\DocumentReferenceLocks(
            $platformId,
            $procurementId,
            [new \App\Dto\Procurement\Document\Download\DocumentReference(
                new \App\Dto\Procurement\Platform\Identity\SourceIdentity(
                    new \App\Dto\Procurement\Platform\Identity\PlatformCode('eis'),
                    new \App\Dto\Procurement\Platform\Identity\SourceIdentifierType('reg_number'),
                    new \App\Dto\Procurement\Platform\Identity\SourceIdentifierValue('PC2-LOCK-TEST'),
                ),
                'pc2-ext',
                'spec.pdf',
                new \App\Dto\Procurement\Network\Http\SafeUrl('https://zakupki.gov.ru/pc2'),
                new \App\Dto\Procurement\Document\Download\SourceDocumentKey($sourceKey, 1),
            )],
        );
        $refLocks->lockSubjects();
        \Illuminate\Support\Facades\DB::commit();

        return ['ok' => true];
    } catch (Throwable $failure) {
        \Illuminate\Support\Facades\DB::rollBack();
        throw $failure;
    } finally {
        \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(831001)');
    }
    PHP;

    // Worker B (Download): locks prc_documents FOR NO KEY UPDATE via SubjectRowLoader,
    // waits until Worker A holds prc_procurements, then runs observeBlobLocked() which
    // INSERTs into prc_events (FK acquires FOR KEY SHARE on prc_procurements -> compatible with FOR NO KEY UPDATE!).
    $downloadWorker = $barriers.sprintf(
        '$downloadWorkId = %s; $documentId = %d; $blobSerialized = %s;',
        var_export($downloadWork->value->value, true),
        $document->id,
        var_export(base64_encode(serialize($blob)), true),
    ).<<<'PHP'
    \Tests\Support\ProcessCore\ExecutionFixtures::registerHandler(\App\Enums\Procurement\Process\Core\StageCode::Download);
    $authority = app(\App\Repositories\Procurement\Process\Authority\AuthorityRepository::class);
    $snapshot = $authority->readAuthoritySnapshot(new \App\Dto\Procurement\Process\Primitives\WorkId(new \App\Dto\Procurement\Process\Primitives\ProcessUuid($downloadWorkId)));
    $blob = unserialize(base64_decode($blobSerialized, true), ['allowed_classes' => true]);

    \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        \Illuminate\Support\Facades\DB::statement("SET LOCAL lock_timeout = '5s'");
        $authority->lockSubjects($snapshot);
        \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(831002)');
        $await(static fn (): bool => $signal(831001));

        // Give Detail a moment to enter lockSubjects() on prc_documents so the classic AB-BA overlap is active.
        usleep(50_000);

        $revision = app(\App\Repositories\Procurement\Document\DocumentVersionRepository::class)->observeBlobLocked(
            new \App\Dto\Procurement\Document\Download\DocumentHead($documentId, 1, null),
            $blob,
            new \App\Dto\Procurement\Document\Download\SourceDocumentMetadata('spec.pdf', 'application/pdf', null, null, null, null, null, 'pdf'),
        );
        \Illuminate\Support\Facades\DB::commit();

        return ['ok' => true, 'version_id' => $revision->id];
    } catch (Throwable $failure) {
        \Illuminate\Support\Facades\DB::rollBack();
        throw $failure;
    } finally {
        \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(831002)');
    }
    PHP;

    $results = ConcurrentTransactions::concurrently(['detail' => $detailWorker, 'download' => $downloadWorker]);

    expect($results['detail'])->toBe(['ok' => true])
        ->and($results['download']['ok'])->toBeTrue()
        ->and(DB::table('prc_documents')->where('id', $document->id)->value('head_generation'))->toBe(2)
        ->and(DB::table('prc_events')->where('procurement_id', $procurement->id)->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// PC-5: Live multi-connection PG 19 test proving WorkFeeder::admitNext()
//       cursor-paginates past 5 locked rows (WorkLocked) and admits #6!
// ---------------------------------------------------------------------------

test('PC-5 real PG: WorkFeeder курсорно обходит первые 5 заблокированных строк (WorkLocked) и допускает #6', function (): void {
    ExecutionFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 10, 'max_running' => 4, 'low_watermark' => 9, 'refill_max' => 1],
        'acquisition.listing' => ['max_outstanding' => 10, 'max_running' => 4, 'low_watermark' => 9, 'refill_max' => 1],
    ]);

    $firstFive = [];
    for ($i = 0; $i < 5; $i++) {
        $w = ExecutionFixtures::listingWork('manual');
        ExecutionFixtures::age($w, 100 - $i);
        $firstFive[] = $w->value->value;
    }
    $sixth = ExecutionFixtures::listingWork('manual');
    ExecutionFixtures::age($sixth, 10);
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'manual');

    $barriers = pcConcurrencyBarrierCode();
    $locker = $barriers.sprintf('$ids = %s;', var_export($firstFive, true)).<<<'PHP'
    \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        \Illuminate\Support\Facades\DB::select(
            'SELECT id FROM prc_process_work WHERE id IN (?, ?, ?, ?, ?) ORDER BY id FOR UPDATE',
            $ids,
        );
        \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(831011)');
        $await(static fn (): bool => $signal(831012));
        \Illuminate\Support\Facades\DB::commit();

        return ['locked' => 5];
    } catch (Throwable $failure) {
        \Illuminate\Support\Facades\DB::rollBack();
        throw $failure;
    } finally {
        \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(831011)');
    }
    PHP;

    $feeder = $barriers.<<<'PHP'
    \Tests\Support\ProcessCore\ExecutionFixtures::registerHandler(\App\Enums\Procurement\Process\Core\StageCode::Listing);
    config()->set('process.admission.candidate_limit', 5);
    $await(static fn (): bool => $signal(831011));
    $granted = app(\App\Services\Procurement\Process\Execution\WorkFeeder::class)->tick('acquisition');
    \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(831012)');
    $await(static fn (): bool => ! $signal(831011));
    \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(831012)');

    return ['granted' => $granted];
    PHP;

    $results = ConcurrentTransactions::concurrently(['locker' => $locker, 'feeder' => $feeder]);

    expect($results['locker'])->toBe(['locked' => 5])
        ->and($results['feeder'])->toBe(['granted' => 1])
        ->and(ExecutionFixtures::work($sixth)->state)->toBe('admitted');

    foreach ($firstFive as $id) {
        expect(DB::table('prc_process_work')->where('id', $id)->value('state'))->toBe('ready');
    }
});

// ---------------------------------------------------------------------------
// PC-5 / 06 §1.3: Live multi-connection PG 19 test proving concurrent
//                 extraction admissions cannot exceed max_concurrent_windows_per_document!
// ---------------------------------------------------------------------------

/**
 * Seeds extraction authority, one document version, and $windowCount ready extraction work rows.
 *
 * @return list<string>
 */
function pcSeedConcurrentExtractionWorks(int $windowCount, string $tag): array
{
    ExecutionFixtures::authority([], lanes: [
        'analysis' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 10],
        'analysis.extraction' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 10],
    ]);
    app(StageRegistry::class)->register(StageCode::Extraction, 'fixture-extraction/1');
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, 'fixture-extraction/1');

    AiFixtures::storageDomains();
    $recipe = AiFixtures::recipe();
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $source = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload($tag.'-source', $domain),
    );
    $rep = DocumentStorageFixtures::upload($tag.'-rep', $domain);
    $repId = app(ProcessTransaction::class)->run(function () use ($source, $rep, $recipe, $domain): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $source->head,
            $rep,
            $recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
        );
    });
    $run = new AnalysisRunSnapshot(LedgerFixtures::uuid(), $source->id, $repId, $rep->hash, $recipe, 1, $source->head->generation, 2, $tag);
    $windows = [];
    for ($i = 0; $i < $windowCount; $i++) {
        $start = $i;
        $windows[] = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, "rows:{$start}:".($start + 2), new RowRange($start, $start + 2), 1, ["p0:r{$start}" => 0, 'p0:r'.($start + 1) => 0]);
    }
    app(ProcessTransaction::class)->run(function () use ($run, $windows, $document, $windowCount): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR NO KEY UPDATE', [$document->id]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR NO KEY UPDATE', [$run->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run);
        foreach ($windows as $window) {
            app(AnalysisRepository::class)->storeWindowLocked($window);
        }
        app(AnalysisPlanRepository::class)->sealLocked($run, [new AnalysisWindowPlan($run, 1, new RowRange(0, $windowCount + 1), $windows)]);
    });

    $workIds = [];
    foreach ($windows as $window) {
        $w = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(function () use ($w, $run, $window): void {
            app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                id: $w,
                input: new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash),
                inputRevision: 1,
                intentId: null,
                cohortKey: 'manual',
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ));
        });
        $workIds[] = $w->value->value;
    }
    ExecutionFixtures::ensureWorkScopes(StageCode::Extraction, 'manual');

    return $workIds;
}

test('PC-5 / 06 §1.3 real PG: конкурентный допуск окон одного документа строго соблюдает max_concurrent_windows_per_document', function (): void {
    /** @var PipelineConcurrencySettings $settings */
    $settings = app(PipelineConcurrencySettings::class);
    $originalMaxWindows = $settings->max_concurrent_windows_per_document;
    try {
        $workIds = pcSeedConcurrentExtractionWorks(4, 'pc5-conc');
        $settings->max_concurrent_windows_per_document = 2;
        $settings->save();
        DB::update("UPDATE prc_process_lanes SET max_outstanding = 10, max_running = 10, low_watermark = 9, refill_max = 10 WHERE lane_key IN ('analysis', 'analysis.extraction')");

        $workerCode = <<<'PHP'
        app(\App\Services\Procurement\Process\Execution\StageRegistry::class)->register(\App\Enums\Procurement\Process\Core\StageCode::Extraction, 'fixture-extraction/1');
        $granted = app(\App\Services\Procurement\Process\Execution\WorkFeeder::class)->tick('analysis');

        return ['granted' => $granted];
        PHP;

        $results = ConcurrentTransactions::concurrently([
            'feeder_a' => $workerCode,
            'feeder_b' => $workerCode,
            'feeder_c' => $workerCode,
        ]);

        $totalGranted = $results['feeder_a']['granted'] + $results['feeder_b']['granted'] + $results['feeder_c']['granted'];
        $admittedCount = DB::table('prc_process_work')->whereIn('id', $workIds)->where('state', 'admitted')->count();

        expect($totalGranted)->toBe(2)
            ->and($admittedCount)->toBe(2)
            ->and(DB::table('prc_process_incidents')->count())->toBe(0);
    } finally {
        app(SettingsCacheFactory::class)->build()->clear();
        ProcessSettingsReset::forgetAll();
        $restore = app(PipelineConcurrencySettings::class);
        if ($restore->max_concurrent_windows_per_document !== $originalMaxWindows) {
            $restore->max_concurrent_windows_per_document = $originalMaxWindows;
            $restore->save();
        }
    }
});

test('PC-5 / 06 §1.3 real PG: конкурентное снижение max_concurrent_windows_per_document с 2 до 1 не допускает 2-е окно документа', function (): void {
    /** @var PipelineConcurrencySettings $settings */
    $settings = app(PipelineConcurrencySettings::class);
    $originalMaxWindows = $settings->max_concurrent_windows_per_document;
    try {
        $workIds = pcSeedConcurrentExtractionWorks(2, 'pc5-cap-drop');
        $settings->max_concurrent_windows_per_document = 2;
        $settings->save();
        DB::update("UPDATE prc_process_lanes SET max_outstanding = 10, max_running = 10, low_watermark = 9, refill_max = 10 WHERE lane_key IN ('analysis', 'analysis.extraction')");

        $first = new WorkId(new ProcessUuid($workIds[0]));
        expect(app(AdmissionRepository::class)->admit($first, FairnessCursor::empty(), 1)->status->value)->toBe('admitted');

        $barrier = pcConcurrencyBarrierCode();
        $settingsLower = $barrier.<<<'PHP'
        \Illuminate\Support\Facades\Event::listen(\Spatie\LaravelSettings\Events\SettingsSaved::class, static function (\Spatie\LaravelSettings\Events\SettingsSaved $event) use ($await): void {
            if (! $event->settings instanceof \App\Settings\PipelineConcurrencySettings) {
                return;
            }
            // ProcessLaneSettingsSynchronizer already holds prc_process_lanes FOR UPDATE inside this open transaction;
            // hold before commit until pg_locks confirms admit_second is actively waiting on our lock!
            \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(831021)');
            $await(static fn (): bool => (int) \Illuminate\Support\Facades\DB::selectOne(
                'SELECT count(*) AS n FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))',
            )->n > 0);
            \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(831021)');
        });

        $s = app(\App\Settings\PipelineConcurrencySettings::class);
        $s->max_concurrent_windows_per_document = 1;
        $s->save();

        return ['saved' => $s->max_concurrent_windows_per_document];
        PHP;

        $admitSecond = $barrier.sprintf(
            '$secondId = %s;',
            var_export($workIds[1], true),
        ).<<<'PHP'
        app(\App\Services\Procurement\Process\Execution\StageRegistry::class)->register(\App\Enums\Procurement\Process\Core\StageCode::Extraction, 'fixture-extraction/1');
        // Warm stale in-memory settings cache at 2 before settings_lower commits 1.
        $staleCached = app(\App\Settings\PipelineConcurrencySettings::class)->max_concurrent_windows_per_document;

        $await(static fn (): bool => $signal(831021));

        $cursor = \App\Dto\Procurement\Process\Authority\FairnessCursor::empty()->advance('manual', \App\Enums\Procurement\Process\Core\StageCode::Extraction);
        $res = app(\App\Repositories\Procurement\Process\Work\AdmissionRepository::class)->admit(
            new \App\Dto\Procurement\Process\Primitives\WorkId(new \App\Dto\Procurement\Process\Primitives\ProcessUuid($secondId)),
            $cursor,
            1,
        );

        return ['stale_cached' => $staleCached, 'status' => $res->status->value];
        PHP;

        $results = ConcurrentTransactions::concurrently([
            'settings_lower' => $settingsLower,
            'admit_second' => $admitSecond,
        ]);

        expect($results['settings_lower'])->toBe(['saved' => 1])
            ->and($results['admit_second'])->toBe(['stale_cached' => 2, 'status' => 'document_capped'])
            ->and(DB::table('prc_process_work')->where('id', $workIds[1])->value('state'))->toBe('ready')
            ->and(DB::table('prc_process_work')->whereIn('id', $workIds)->where('state', 'admitted')->count())->toBe(1);
    } finally {
        app(SettingsCacheFactory::class)->build()->clear();
        ProcessSettingsReset::forgetAll();
        $restore = app(PipelineConcurrencySettings::class);
        if ($restore->max_concurrent_windows_per_document !== $originalMaxWindows) {
            $restore->max_concurrent_windows_per_document = $originalMaxWindows;
            $restore->save();
        }
    }
});

// ---------------------------------------------------------------------------
// PC-6: Live multi-connection PG 19 test proving merged sorted
//       lockStorageDomains() prevents AB-BA deadlock across two domains!
// ---------------------------------------------------------------------------

test('PC-6 real PG: объединение storage_domain_id в один отсортированный lockStorageDomains устраняет AB-BA дедлок', function (): void {
    ExecutionFixtures::authority([StageCode::Download]);
    $domainA = new ProcessUuid('00000000-0000-4000-8000-0000000000aa');
    $domainB = new ProcessUuid('ffffffff-ffff-4fff-bfff-ffffffffffff');
    $capacity = app(StorageCapacityRepository::class);
    $capacity->ensureDomain($domainB, 'pc6.conc.b', 100_000, 90_000);
    $capacity->ensureDomain($domainA, 'pc6.conc.a', 100_000, 90_000);

    $doc1 = Document::factory()->create();
    $doc2 = Document::factory()->create();
    $work1 = app(ProcessTransaction::class)->run(fn (): WorkId => ExecutionFixtures::store(LedgerFixtures::downloadInput($doc1->id, LedgerFixtures::uuid()), 'manual', 100));
    $work2 = app(ProcessTransaction::class)->run(fn (): WorkId => ExecutionFixtures::store(LedgerFixtures::downloadInput($doc2->id, LedgerFixtures::uuid()), 'manual', 100));
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');

    $makeWorker = static fn (WorkId $work, ProcessUuid $direct, ProcessUuid $viaPublication): string => sprintf(
        '$workId = %s; $direct = %s; $viaPub = %s;',
        var_export($work->value->value, true),
        var_export($direct->value, true),
        var_export($viaPublication->value, true),
    ).<<<'PHP'
    \Tests\Support\ProcessCore\ExecutionFixtures::registerHandler(\App\Enums\Procurement\Process\Core\StageCode::Download);
    $authority = app(\App\Repositories\Procurement\Process\Authority\AuthorityRepository::class);
    $snapshot = $authority->readAuthoritySnapshot(new \App\Dto\Procurement\Process\Primitives\WorkId(new \App\Dto\Procurement\Process\Primitives\ProcessUuid($workId)));

    for ($i = 0; $i < 5; $i++) {
        app(\App\Services\Procurement\Process\Infrastructure\ProcessTransaction::class)->run(function () use ($authority, $snapshot, $direct, $viaPub): void {
            $authority->lockPrefix(
                $snapshot,
                skipLockedWork: false,
                publication: new \App\Repositories\Procurement\Document\DownloadCapacityLocks([new \App\Dto\Procurement\Process\Primitives\ProcessUuid($viaPub)]),
                storageDomains: [new \App\Dto\Procurement\Process\Primitives\ProcessUuid($direct)],
                readOnlyLane: true,
            );
            usleep(10_000);
        }, maxAttempts: 1);
    }

    return ['ok' => true];
    PHP;

    // Both workers use readOnlyLane: true so lane locks don't mask storage domain ordering;
    // direct vs publication domains are reversed (B+A vs A+B) — merged sorted lockStorageDomains guarantees ZERO deadlock!
    $results = ConcurrentTransactions::concurrently([
        'w1' => $makeWorker($work1, $domainB, $domainA),
        'w2' => $makeWorker($work2, $domainA, $domainB),
    ]);

    expect($results['w1'])->toBe(['ok' => true])
        ->and($results['w2'])->toBe(['ok' => true]);
});
