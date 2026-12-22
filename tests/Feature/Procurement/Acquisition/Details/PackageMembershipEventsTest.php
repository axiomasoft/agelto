<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentReferenceLocks;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\DownloadFinalizer;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEvent;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEventKind;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Intelligence\Storage\IntelPartitionRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DownloadStageCodec;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    PackageMembershipEventRepository::resetWriteFailureCount();
    Storage::fake('local');
    Storage::fake('p31_tmp');
});

/**
 * @param  list<DocumentReference>  $references
 */
function runDetailFinalization(
    array $fixture,
    array $references,
    DateTimeImmutable $observedAt,
    ?string $sourceRevision = null,
    Completeness $documentsCompleteness = Completeness::Complete,
): void {
    /** @var Procurement $procurement */
    $procurement = Procurement::query()->findOrFail($fixture['p']->id);
    $existingWorkId = DB::table('prc_process_work')
        ->where('procurement_id', $procurement->id)
        ->where('stage', StageCode::Detail->value)
        ->whereIn('state', ['ready', 'queued', 'running'])
        ->value('id');

    if (is_string($existingWorkId) && $existingWorkId !== '') {
        $work = new WorkId(new ProcessUuid($existingWorkId));
    } else {
        $intent = LedgerFixtures::uuid();
        $cycle = ((int) DB::table('prc_operation_intents')
            ->where('stage', StageCode::Detail->value)
            ->where('subject_kind', SubjectKind::Procurement->value)
            ->where('subject_id', (string) $procurement->id)
            ->max('cycle_seq')) + 1;
        $input = new DetailInput(
            $procurement->id,
            $intent,
            $procurement->head_generation,
            ContentHash::of('semantic'),
            ContentHash::of('access'),
            'fixture-detail/1',
        );
        $work = DB::transaction(static function () use ($procurement, $intent, $input, $fixture, $cycle) {
            app(WorkStoreRepository::class)->storeIntent(
                $intent,
                ContentHash::of($intent->value),
                StageCode::Detail,
                new SubjectKey(SubjectKind::Procurement, $procurement->id),
                $input->semanticPolicyHash,
                $input->accessPolicyHash,
                $cycle,
                $procurement->head_generation,
                IntentState::Active,
            );
            app(DetailSnapshotRepository::class)->saveRequest($procurement->id, $procurement->head_generation, $intent, $fixture['request']);

            $run = LedgerFixtures::uuid();
            app(RunStoreRepository::class)->storeRun(
                $run,
                RunKind::Manual,
                null,
                null,
                new VersionedPayload('{"fixture":"detail-membership"}', 1),
                null,
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
            );

            return LedgerFixtures::storeWork($input, $intent, $run);
        });
    }

    $snapshot = new ProcurementSnapshot(
        identity: $fixture['request']->identity,
        title: 'Поставка бумаги офисной',
        sourceStage: 'Подача заявок',
        items: [],
        financing: [],
        parties: [],
        documents: $references,
        parts: [
            new SnapshotPart('documents', $documentsCompleteness, true, ContentHash::of('docs-'.$observedAt->format('U.u')), $observedAt),
        ],
        sourceRevision: $sourceRevision,
    );

    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($work),
        new StageSucceeded(new DetailResult(
            $snapshot,
            new DetailProgress,
            SnapshotConsistency::BoundedRevalidated,
            $observedAt,
        )),
    );
}

function runDownloadFinalization(
    int $documentId,
    string $bytes,
    string $filename = 'spec.pdf',
    ?string $etag = null,
): void {
    ExecutionFixtures::authority([StageCode::Download]);
    $registry = app(StageRegistry::class);
    try {
        $registry->bindFinalization(StageCode::Download, new DownloadStageCodec, app(DownloadFinalizer::class));
    } catch (LogicException) {
        // Already bound for this test application instance.
    }

    $head = app(DocumentVersionRepository::class)->head($documentId);
    $pendingIntentId = DB::table('prc_operation_intents')
        ->where('stage', StageCode::Download->value)
        ->where('subject_kind', SubjectKind::Document->value)
        ->where('subject_id', (string) $documentId)
        ->whereIn('state', ['pending', 'active'])
        ->value('id');
    $intent = is_string($pendingIntentId) && $pendingIntentId !== ''
        ? new ProcessUuid($pendingIntentId)
        : LedgerFixtures::uuid();
    $accessPolicyHash = ContentHash::of('download-access');
    $input = new DownloadInput($documentId, $intent, $head->generation, $accessPolicyHash);
    $domain = DocumentStorageFixtures::domain(1_000_000, 'membership-dl');

    $work = DB::transaction(static function () use ($input, $intent, $documentId, $accessPolicyHash, $pendingIntentId) {
        if (is_string($pendingIntentId) && $pendingIntentId !== '') {
            DB::update(
                "UPDATE prc_operation_intents
                 SET state = 'active', pending_reason = NULL, expected_head_generation = ?, access_policy_hash = decode(?, 'hex')
                 WHERE id = ?",
                [$input->expectedDocumentHeadGeneration, $accessPolicyHash->hex, $pendingIntentId],
            );
        } else {
            $cycle = ((int) DB::table('prc_documents')->where('id', $documentId)->value('acquisition_cycle_seq')) + 1;
            app(WorkStoreRepository::class)->storeIntent(
                $intent,
                ContentHash::of('document-acquisition:'.$documentId.':'.$cycle),
                StageCode::Download,
                new SubjectKey(SubjectKind::Document, $documentId),
                LedgerFixtures::hash('semantic'),
                $accessPolicyHash,
                $cycle,
                $input->expectedDocumentHeadGeneration,
                IntentState::Active,
            );
            DB::table('prc_documents')->where('id', $documentId)->update(['acquisition_cycle_seq' => $cycle]);
        }

        $run = LedgerFixtures::uuid();
        app(RunStoreRepository::class)->storeRun(
            $run,
            RunKind::Manual,
            null,
            null,
            new VersionedPayload('{"fixture":"download-membership"}', 1),
            null,
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
        );

        return LedgerFixtures::storeWork($input, $intent, $run);
    });

    $lease = FinalizeFixtures::running($work);
    $reservation = new StorageReservationRequest(
        id: LedgerFixtures::uuid(),
        domainId: $domain,
        ownerToken: $lease->token,
        generation: $lease->generation,
        byteUpperBound: max(1, strlen($bytes)),
        phase: StoragePhase::Download,
        disk: 'local',
        workId: $work->value,
        attemptId: $lease->attemptId,
    );
    DB::transaction(static function () use ($reservation): void {
        $capacity = app(StorageCapacityRepository::class);
        $capacity->lockDomains([$reservation->domainId]);
        if (! $capacity->reserveLocked($reservation)) {
            throw new RuntimeException('Fixture capacity exhausted.');
        }
    });

    $tmp = DocumentStorageFixtures::reservation(DocumentStorageFixtures::domain(1_000_000, 'membership-tmp'), max(1, strlen($bytes)), 'p31_tmp');
    $stream = fopen('php://memory', 'w+b');
    assert(is_resource($stream));
    try {
        fwrite($stream, $bytes);
        rewind($stream);
        $artifact = app(BlobStore::class)->put($reservation, $stream, $tmp);
    } finally {
        fclose($stream);
    }

    $result = new DownloadResult(
        head: $head,
        artifact: $artifact,
        metadata: new SourceDocumentMetadata($filename, 'application/pdf', etag: $etag),
    );

    app(WorkFinalizer::class)->finish($lease, new StageSucceeded($result));
}

test('AC-1: intel_package_membership_events партиционирована по epoch_month, подхватывается intel:partitions:ensure и имеет чистый down()', function (): void {
    $intel = DB::connection('intel');
    $pgsql = DB::connection('pgsql');

    // Таблица существует только в agelto_intel_test, а не в agelto_test.
    expect($pgsql->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname = 'intel_package_membership_events'"
    ))->toBe([]);

    $partitionDef = $intel->selectOne(<<<'SQL'
        SELECT c.relname, pt.partstrat, a.attname
        FROM pg_partitioned_table pt
        JOIN pg_class c ON c.oid = pt.partrelid
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = pt.partattrs[0]
        WHERE c.relnamespace = 'public'::regnamespace
          AND c.relname = 'intel_package_membership_events'
        SQL);

    expect($partitionDef)->not->toBeNull()
        ->and((string) $partitionDef->partstrat)->toBe('r')
        ->and((string) $partitionDef->attname)->toBe('epoch_month');

    // PK (epoch_month, id) и оба индекса на родительской таблице.
    $pkColumns = array_map(
        static fn (object $row): string => (string) $row->attname,
        $intel->select(<<<'SQL'
            SELECT a.attname
            FROM pg_constraint con
            JOIN pg_class c ON c.oid = con.conrelid
            JOIN LATERAL unnest(con.conkey) WITH ORDINALITY AS k(attnum, ord) ON true
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.attnum
            WHERE c.relname = 'intel_package_membership_events'
              AND con.contype = 'p'
            ORDER BY k.ord
            SQL),
    );
    expect($pkColumns)->toBe(['epoch_month', 'id']);

    $indexes = array_map(
        static fn (object $row): string => (string) $row->indexname,
        $intel->select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'intel_package_membership_events' ORDER BY indexname"),
    );
    expect($indexes)->toContain(
        'intel_pkg_membership_subject_observed_idx',
        'intel_pkg_membership_document_observed_idx',
    );

    // Стартовые партиции [-1 .. +3] вокруг текущего UTC месяца.
    $baseMonth = CarbonImmutable::now('UTC')->startOfMonth();
    $children = app(IntelPartitionRepository::class)->listChildPartitions('intel_package_membership_events');
    for ($offset = -1; $offset <= 3; $offset++) {
        $expected = sprintf('intel_package_membership_events_%s', $baseMonth->addMonthsNoOverflow($offset)->format('Y_m'));
        expect($children)->toContain($expected);
    }

    // CHECK на event_kind_id отклоняет недопустимый код.
    try {
        $intel->table('intel_package_membership_events')->insert([
            'epoch_month' => $baseMonth->format('Y-m-d'),
            'subject_kind_id' => 1,
            'subject_id' => 1,
            'tenant_id' => null,
            'document_id' => 1,
            'document_version_id' => null,
            'event_kind_id' => 99,
            'content_hash' => null,
            'source_revision_ref' => null,
            'observed_at' => $baseMonth->toIso8601String(),
        ]);
        $this->fail('Ожидался CheckViolation для event_kind_id=99.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23514');
    }

    // Динамическое обнаружение в intel:partitions:ensure (I0.2) без реестра.
    try {
        expect(Artisan::call('intel:partitions:ensure', [
            '--reference-month' => '2028-06',
            '--months' => '3',
            '--json' => true,
        ]))->toBe(0);

        /** @var array{tables: list<string>, created_partitions: list<string>} $ensureResult */
        $ensureResult = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        expect($ensureResult['tables'])->toContain('intel_package_membership_events')
            ->and($ensureResult['created_partitions'])->toContain(
                'intel_package_membership_events_2028_05',
                'intel_package_membership_events_2028_06',
                'intel_package_membership_events_2028_07',
                'intel_package_membership_events_2028_08',
                'intel_package_membership_events_2028_09',
            );

        $migration = '2026_12_20_000002_create_intel_package_membership_events_table';
        $steps = $intel->table('migrations')->where('migration', '>=', $migration)->orderBy('migration')->pluck('migration');
        expect($steps->first())->toBe($migration);
        expect(Artisan::call('migrate:rollback', [
            '--database' => 'intel',
            '--path' => "database/migrations/intel/{$migration}.php",
            '--step' => $steps->count(),
            '--force' => true,
            '--no-interaction' => true,
        ]))->toBe(0);

        expect($intel->select(
            "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname LIKE 'intel_package_membership_events%'"
        ))->toBe([]);

        // Повторный migrate чисто восстанавливает таблицу.
        expect(Artisan::call('migrate', [
            '--database' => 'intel',
            '--path' => 'database/migrations/intel',
            '--force' => true,
            '--no-interaction' => true,
        ]))->toBe(0);

        expect(app(IntelPartitionRepository::class)->discoverPartitionedTables())
            ->toContain('intel_package_membership_events');
    } finally {
        foreach (app(IntelPartitionRepository::class)->discoverPartitionedTables() as $parent) {
            foreach (['2028_05', '2028_06', '2028_07', '2028_08', '2028_09'] as $suffix) {
                $partition = "{$parent}_{$suffix}";
                $exists = $intel->selectOne(
                    "SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname = ?",
                    [$partition],
                );
                if ($exists !== null) {
                    $intel->statement("ALTER TABLE \"public\".\"{$parent}\" DETACH PARTITION \"public\".\"{$partition}\"");
                    $intel->statement("DROP TABLE IF EXISTS \"public\".\"{$partition}\"");
                }
            }
        }
    }
});

test('AC-2 и AC-3: полный цикл added -> hash_changed -> removed -> restored через DetailFinalizer/DownloadFinalizer, 0 дублей, 0 intel-запросов внутри TX и точный membershipAsOf()', function (): void {
    DetailFixtures::bind();
    Queue::fake();

    $f = DetailFixtures::work(value: 'h3-full-lifecycle');
    $publishedAt = CarbonImmutable::now('UTC')->setDay(15)->setTime(9, 30, 0);
    $expectedEpochMonth = $publishedAt->startOfMonth()->format('Y-m-d');
    DB::table('prc_procurements')->where('id', $f['p']->id)->update(['published_at' => $publishedAt->toIso8601String()]);
    $f['p']->refresh();

    $refA = new DocumentReference($f['request']->identity, 'doc-a', 'ТЗ.pdf', new SafeUrl('https://example.org/a.pdf'), new SourceDocumentKey('h3:doc-a', 1));
    $refB = new DocumentReference($f['request']->identity, 'doc-b', 'Смета.pdf', new SafeUrl('https://example.org/b.pdf'), new SourceDocumentKey('h3:doc-b', 1));

    // Отслеживаем, что НИ ОДИН INSERT к agelto_intel не выполняется пока открыта транзакция pgsql.
    $intelInsertsInsidePgsqlTx = 0;
    $intelInsertsAfterCommit = 0;
    DB::connection('intel')->listen(static function (QueryExecuted $query) use (&$intelInsertsInsidePgsqlTx, &$intelInsertsAfterCommit): void {
        if (! str_starts_with(ltrim($query->sql), 'INSERT INTO intel_package_membership_events')) {
            return;
        }
        if (DB::connection('pgsql')->transactionLevel() > 0) {
            $intelInsertsInsidePgsqlTx++;
        } else {
            $intelInsertsAfterCommit++;
        }
    });

    $t0 = new DateTimeImmutable('2026-12-20T09:00:00.000000+00:00');
    $t1 = new DateTimeImmutable('2026-12-20T10:00:00.000000+00:00');
    $t2 = new DateTimeImmutable('2026-12-20T11:00:00.000000+00:00');

    // Шаг 1: первичная синхронизация detail -> 2 события added.
    runDetailFinalization($f, [$refA, $refB], $t1, sourceRevision: 'rev-1');

    $docAId = (int) DB::table('prc_documents')->where('source_document_key', 'h3:doc-a')->value('id');
    $docBId = (int) DB::table('prc_documents')->where('source_document_key', 'h3:doc-b')->value('id');

    $eventsAfterAdd = DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->orderBy('id')
        ->get();

    expect($intelInsertsInsidePgsqlTx)->toBe(0)
        ->and($intelInsertsAfterCommit)->toBe(1)
        ->and($eventsAfterAdd)->toHaveCount(2)
        ->and((string) $eventsAfterAdd[0]->epoch_month)->toBe($expectedEpochMonth)
        ->and((int) $eventsAfterAdd[0]->subject_kind_id)->toBe(SubjectKindCode::Procurement->value)
        ->and((int) $eventsAfterAdd[0]->event_kind_id)->toBe(MembershipEventKind::Added->value)
        ->and((string) $eventsAfterAdd[0]->source_revision_ref)->toBe('rev-1')
        ->and($eventsAfterAdd[0]->tenant_id)->toBeNull();

    // Шаг 2 (негатив): повторная синхронизация detail с неизменным списком -> 0 дублей.
    runDetailFinalization($f, [$refA, $refB], $t2, sourceRevision: 'rev-2');

    expect(DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->count())->toBe(2);

    // Шаг 3: первая загрузка docA через DownloadFinalizer (head->versionId был null) -> 0 hash_changed.
    $bytesV1 = "%PDF-1.4\nversion-1\n%%EOF\n";
    runDownloadFinalization($docAId, $bytesV1, 'tz-v1.pdf', etag: '"etag-v1"');

    expect(DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->count())->toBe(2);

    // Повторная загрузка тех же байтов -> 0 hash_changed.
    runDownloadFinalization($docAId, $bytesV1, 'tz-v1.pdf', etag: '"etag-v1"');

    expect(DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->count())->toBe(2);

    // Шаг 4: загрузка новых байтов на существующем head -> 1 событие hash_changed.
    $bytesV2 = "%PDF-1.4\nversion-2-updated\n%%EOF\n";
    $hashV2 = hash('sha256', $bytesV2);
    runDownloadFinalization($docAId, $bytesV2, 'tz-v2.pdf', etag: '"etag-v2"');

    $docAVersion2Id = (int) DB::table('prc_documents')->where('id', $docAId)->value('current_version_id');
    $hashChangedRow = DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->where('event_kind_id', MembershipEventKind::HashChanged->value)
        ->sole();

    expect((int) $hashChangedRow->document_id)->toBe($docAId)
        ->and((int) $hashChangedRow->document_version_id)->toBe($docAVersion2Id)
        ->and(trim((string) $hashChangedRow->content_hash))->toBe($hashV2)
        ->and((string) $hashChangedRow->epoch_month)->toBe($expectedEpochMonth)
        ->and($intelInsertsInsidePgsqlTx)->toBe(0);

    $tHashChanged = CarbonImmutable::parse((string) $hashChangedRow->observed_at, 'UTC')->utc()->toDateTimeImmutable();

    // Создаём дочерний документ архива под docA — его снятие не должно плодить события корневого членства.
    $archiveChild = Document::factory()->create([
        'procurement_id' => $f['p']->id,
        'platform_id' => $f['p']->platform_id,
        'parent_document_id' => $docAId,
        'archive_depth' => 1,
        'title' => 'inner.xlsx',
    ]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $f['p']->id,
        'document_id' => $archiveChild->id,
        'observed_at' => now(),
    ]);

    // Шаг 5: снятие docA при complete documents reconcile -> 1 removed только для корневого docA (не archiveChild).
    $tRemoved = CarbonImmutable::instance($tHashChanged)->addMinutes(10)->toDateTimeImmutable();
    runDetailFinalization($f, [$refB], $tRemoved, sourceRevision: 'rev-3');

    $removedRows = DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->where('event_kind_id', MembershipEventKind::Removed->value)
        ->get();

    expect($removedRows)->toHaveCount(1)
        ->and((int) $removedRows[0]->document_id)->toBe($docAId)
        ->and((int) $removedRows[0]->document_version_id)->toBe($docAVersion2Id)
        ->and(trim((string) $removedRows[0]->content_hash))->toBe($hashV2)
        ->and((string) $removedRows[0]->source_revision_ref)->toBe('rev-3');

    // Шаг 6: восстановление docA -> 1 restored (НЕ added!) с актуальной версией и хешем; повтор даёт 0 дублей.
    $tRestored = CarbonImmutable::instance($tRemoved)->addMinutes(10)->toDateTimeImmutable();
    runDetailFinalization($f, [$refA, $refB], $tRestored, sourceRevision: 'rev-4');
    runDetailFinalization($f, [$refA, $refB], CarbonImmutable::instance($tRestored)->addMinutes(5)->toDateTimeImmutable(), sourceRevision: 'rev-5');

    $restoredRows = DB::connection('intel')->table('intel_package_membership_events')
        ->where('subject_id', $f['p']->id)
        ->where('event_kind_id', MembershipEventKind::Restored->value)
        ->get();

    expect($restoredRows)->toHaveCount(1)
        ->and((int) $restoredRows[0]->document_id)->toBe($docAId)
        ->and((int) $restoredRows[0]->document_version_id)->toBe($docAVersion2Id)
        ->and(trim((string) $restoredRows[0]->content_hash))->toBe($hashV2)
        ->and((string) $restoredRows[0]->source_revision_ref)->toBe('rev-4')
        ->and(DB::connection('intel')->table('intel_package_membership_events')->where('subject_id', $f['p']->id)->count())->toBe(5)
        ->and($intelInsertsInsidePgsqlTx)->toBe(0);

    // Вставляем строку с tenant_id != NULL, чтобы проверить инвариант v1 (tenant_id IS NULL) в membershipAsOf().
    DB::connection('intel')->table('intel_package_membership_events')->insert([
        'epoch_month' => $expectedEpochMonth,
        'subject_kind_id' => SubjectKindCode::Procurement->value,
        'subject_id' => $f['p']->id,
        'tenant_id' => 42,
        'document_id' => 999999,
        'document_version_id' => null,
        'event_kind_id' => MembershipEventKind::Added->value,
        'content_hash' => null,
        'source_revision_ref' => 'tenant-leak-probe',
        'observed_at' => $t0->format('Y-m-d H:i:s.u+00:00'),
    ]);

    $repo = app(PackageMembershipEventRepository::class);

    // Проверка membershipAsOf() на каждый срез времени:
    // t0: до добавления -> пусто (tenant_id=42 не протекает!)
    expect($repo->membershipAsOf($f['p']->id, $t0))->toBe([]);

    // t1: после added -> [docA (v=null), docB (v=null)]
    $atT1 = $repo->membershipAsOf($f['p']->id, $t1);
    expect(array_map(static fn ($m): int => $m->documentId, $atT1))->toBe([$docAId, $docBId])
        ->and($atT1[0]->lastEventKind)->toBe(MembershipEventKind::Added)
        ->and($atT1[0]->documentVersionId)->toBeNull()
        ->and($atT1[0]->contentHash)->toBeNull();

    // tHashChanged: после hash_changed -> docA имеет v2 и hashV2
    $atHash = $repo->membershipAsOf($f['p']->id, $tHashChanged);
    expect(array_map(static fn ($m): int => $m->documentId, $atHash))->toBe([$docAId, $docBId])
        ->and($atHash[0]->lastEventKind)->toBe(MembershipEventKind::HashChanged)
        ->and($atHash[0]->documentVersionId)->toBe($docAVersion2Id)
        ->and($atHash[0]->contentHash)->toBe($hashV2);

    // tRemoved: после removed -> только docB
    $atRemoved = $repo->membershipAsOf($f['p']->id, $tRemoved);
    expect(array_map(static fn ($m): int => $m->documentId, $atRemoved))->toBe([$docBId])
        ->and($atRemoved[0]->lastEventKind)->toBe(MembershipEventKind::Added);

    // tRestored: после restored -> снова [docA (v2, hashV2, Restored), docB] + проверка partition pruning по epochMonth
    $atRestored = $repo->membershipAsOf($f['p']->id, $tRestored, epochMonth: $expectedEpochMonth);
    expect(array_map(static fn ($m): int => $m->documentId, $atRestored))->toBe([$docAId, $docBId])
        ->and($atRestored[0]->lastEventKind)->toBe(MembershipEventKind::Restored)
        ->and($atRestored[0]->documentVersionId)->toBe($docAVersion2Id)
        ->and($atRestored[0]->contentHash)->toBe($hashV2)
        ->and($atRestored[0]->sourceRevisionRef)->toBe('rev-4');
});

test('AC-2 (негатив): rollback транзакции pgsql после upsertReference, reconcile и observeBlobLocked генерирует ровно 0 фантомных строк в intel', function (): void {
    $procurement = Procurement::factory()->create(['published_at' => CarbonImmutable::now('UTC')]);
    $identity = new SourceIdentity(
        new PlatformCode($procurement->registry->platform->code),
        new SourceIdentifierType($procurement->source_identity_type),
        new SourceIdentifierValue($procurement->source_identity_value),
    );
    $ref = new DocumentReference(
        $identity,
        'rb-ext-1',
        'rollback.pdf',
        new SafeUrl('https://example.org/rb.pdf'),
        new SourceDocumentKey('rb:doc-1', 1),
    );

    // 1. Rollback после upsertReference -> 0 фантомных событий added.
    try {
        DB::transaction(static function () use ($procurement, $ref): void {
            $locks = new DocumentReferenceLocks($procurement->platform_id, $procurement->id, [$ref]);
            $locks->lockIdentities();
            $locks->lockSubjects();
            app(DocumentCatalogRepository::class)->upsertReference($procurement, $ref, ContentHash::of('rb-access'));
            throw new RuntimeException('forced-rollback-after-upsert');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(DB::connection('intel')->table('intel_package_membership_events')->count())->toBe(0);

    // Коммитим базовый документ и первую версию для проверки rollback на reconcile и observeBlobLocked.
    $docId = DB::transaction(static function () use ($procurement, $ref): int {
        $locks = new DocumentReferenceLocks($procurement->platform_id, $procurement->id, [$ref]);
        $locks->lockIdentities();
        $locks->lockSubjects();

        return app(DocumentCatalogRepository::class)->upsertReference($procurement, $ref, ContentHash::of('rb-access'))->reference->value;
    });
    expect(DB::connection('intel')->table('intel_package_membership_events')->count())->toBe(1);

    $domain = DocumentStorageFixtures::domain(1_000_000, 'rb-domain');
    $artifactV1 = DocumentStorageFixtures::upload("%PDF-1.4\nv1\n%%EOF\n", $domain);
    DocumentStorageFixtures::observe(new DocumentHead($docId, 1, null), $artifactV1);
    expect(DB::connection('intel')->table('intel_package_membership_events')->count())->toBe(1);

    // 2. Rollback после reconcile (removed) -> 0 фантомных событий removed.
    try {
        DB::transaction(static function () use ($procurement): void {
            app(DocumentCatalogRepository::class)->reconcile($procurement->id, []);
            throw new RuntimeException('forced-rollback-after-reconcile');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(DB::connection('intel')->table('intel_package_membership_events')->count())->toBe(1);

    // 3. Rollback после observeBlobLocked (hash_changed) -> 0 фантомных событий hash_changed.
    $head = app(DocumentVersionRepository::class)->head($docId);
    $artifactV2 = DocumentStorageFixtures::upload("%PDF-1.4\nv2-rolled-back\n%%EOF\n", $domain);
    try {
        DB::transaction(static function () use ($head, $artifactV2): void {
            app(StorageCapacityRepository::class)->lockDomains([$artifactV2->reservation->domainId]);
            app(DocumentVersionRepository::class)->observeLocked($head, $artifactV2, new SourceDocumentMetadata('rb-v2.pdf', 'application/pdf'));
            throw new RuntimeException('forced-rollback-after-observe');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(DB::connection('intel')->table('intel_package_membership_events')->count())->toBe(1)
        ->and(DB::connection('intel')->table('intel_package_membership_events')->where('event_kind_id', MembershipEventKind::HashChanged->value)->count())->toBe(0);
});

test('AC-2 (негатив): недоступность DB::connection(intel) и отсутствующая партиция перехватываются fail-open, а detail/download в pgsql коммитятся успешно', function (): void {
    DetailFixtures::bind();
    Queue::fake();

    $warnings = [];
    Log::listen(static function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning' && $event->message === 'intel.package_membership.write_failed') {
            $warnings[] = $event->context;
        }
    });

    // Сценарий 1: отсутствующая партиция (published_at = 2019-03-15) -> fail-open, detail в pgsql закоммичен!
    $fOld = DetailFixtures::work(value: 'h3-missing-partition');
    DB::table('prc_procurements')->where('id', $fOld['p']->id)->update(['published_at' => '2019-03-15 10:00:00+00']);
    $fOld['p']->refresh();

    $refOld = new DocumentReference(
        $fOld['request']->identity,
        'old-1',
        'old.pdf',
        new SafeUrl('https://example.org/old.pdf'),
        new SourceDocumentKey('h3:old-1', 1),
    );
    runDetailFinalization($fOld, [$refOld], new DateTimeImmutable('2026-12-20T12:00:00+00:00'), sourceRevision: 'rev-old');

    expect(DB::table('prc_documents')->where('source_document_key', 'h3:old-1')->exists())->toBeTrue()
        ->and(DB::table('prc_procurement_documents')->where('procurement_id', $fOld['p']->id)->count())->toBe(1)
        ->and(PackageMembershipEventRepository::writeFailureCount())->toBe(1)
        ->and($warnings)->not->toBeEmpty()
        ->and($warnings[0]['sqlstate'] ?? null)->toBe('23514');

    $warningsAfterFirstFailure = count($warnings);

    // Сценарий 2: физическая недоступность DB::connection('intel') при download (hash_changed) -> fail-open, download в pgsql закоммичен!
    $fDown = DetailFixtures::work(registry: $fOld['p']->registry, value: 'h3-intel-down');
    DB::table('prc_procurements')->where('id', $fDown['p']->id)->update(['published_at' => CarbonImmutable::now('UTC')->toIso8601String()]);
    $fDown['p']->refresh();

    $refDown = new DocumentReference(
        $fDown['request']->identity,
        'down-1',
        'down.pdf',
        new SafeUrl('https://example.org/down.pdf'),
        new SourceDocumentKey('h3:down-1', 1),
    );
    runDetailFinalization($fDown, [$refDown], new DateTimeImmutable('2026-12-20T12:05:00+00:00'), sourceRevision: 'rev-down-1');
    $docDownId = (int) DB::table('prc_documents')->where('source_document_key', 'h3:down-1')->value('id');
    runDownloadFinalization($docDownId, "%PDF-1.4\ndown-v1\n%%EOF\n", 'down-v1.pdf');

    $originalHost = config('database.connections.intel.host');
    $originalPort = config('database.connections.intel.port');
    $originalTimeout = config('database.connections.intel.connect_timeout');
    try {
        config([
            'database.connections.intel.host' => '127.0.0.1',
            'database.connections.intel.port' => 1,
            'database.connections.intel.connect_timeout' => 1,
        ]);
        DB::purge('intel');

        runDownloadFinalization($docDownId, "%PDF-1.4\ndown-v2-while-intel-unavailable\n%%EOF\n", 'down-v2.pdf');

        // Основная БД pgsql успешно сохранила новую версию документа несмотря на отказ intel!
        expect(DB::table('prc_document_versions')->where('document_id', $docDownId)->count())->toBe(2)
            ->and(PackageMembershipEventRepository::writeFailureCount())->toBe(2)
            ->and(count($warnings))->toBeGreaterThan($warningsAfterFirstFailure);
    } finally {
        config([
            'database.connections.intel.host' => $originalHost,
            'database.connections.intel.port' => $originalPort,
            'database.connections.intel.connect_timeout' => $originalTimeout,
        ]);
        DB::purge('intel');
    }
});

test('AC-3: membershipAsOf() корректно разрешает тай-брейк по id при одинаковом observed_at и сохраняет хеш при restored с null content_hash', function (): void {
    $month = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
    $repo = app(PackageMembershipEventRepository::class);
    $sameTs = new DateTimeImmutable('2026-12-20T15:00:00.123456+00:00');
    $hash = str_repeat('a', 64);

    $ok = $repo->recordBatchFailOpen([
        new MembershipEvent($month, SubjectKindCode::Procurement, 55501, 701, MembershipEventKind::Added, $sameTs),
        new MembershipEvent($month, SubjectKindCode::Procurement, 55501, 701, MembershipEventKind::HashChanged, $sameTs, documentVersionId: 901, contentHash: $hash),
        new MembershipEvent($month, SubjectKindCode::Procurement, 55501, 701, MembershipEventKind::Removed, $sameTs),
        new MembershipEvent($month, SubjectKindCode::Procurement, 55501, 701, MembershipEventKind::Restored, $sameTs),
        new MembershipEvent($month, SubjectKindCode::Procurement, 55501, 702, MembershipEventKind::Added, $sameTs),
        new MembershipEvent($month, SubjectKindCode::Procurement, 55501, 702, MembershipEventKind::Removed, $sameTs),
    ]);

    expect($ok)->toBeTrue();

    $members = $repo->membershipAsOf(55501, $sameTs, epochMonth: $month);
    expect($members)->toHaveCount(1)
        ->and($members[0]->documentId)->toBe(701)
        ->and($members[0]->lastEventKind)->toBe(MembershipEventKind::Restored)
        ->and($members[0]->documentVersionId)->toBe(901)
        ->and($members[0]->contentHash)->toBe($hash);
});
