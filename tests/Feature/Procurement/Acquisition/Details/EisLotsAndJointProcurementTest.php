<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Details\AwardData;
use App\Dto\Procurement\Details\BidData;
use App\Dto\Procurement\Details\LotData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Details\ProtocolData;
use App\Dto\Procurement\Details\PurchaseItemRowData;
use App\Dto\Procurement\Details\SupplierResultsData;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\AwardStatus;
use App\Enums\Procurement\BidStatus;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\ProcurementStatus;
use App\Enums\Procurement\ProtocolType;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Award;
use App\Models\Procurement\Bid;
use App\Models\Procurement\Lot;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementParty;
use App\Models\Procurement\PurchaseItem;
use App\Repositories\Procurement\Crawler\DetailFinalizer;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileBindingCode;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileInput;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Repositories\Procurement\ProcurementDetailStoreRepository;
use App\Services\Platforms\Eis\Card\CommonInfoParser;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Platforms\Eis\Card\PartiesParser;
use App\Services\Platforms\Eis\Card\SupplierResultsParser;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use App\Services\Procurement\Detail\OrganizationPartiesProcessor;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    LotProfileRepository::resetWriteFailureCount();
});

function fieldAuditFixture(string $relativePath): string
{
    $contents = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/field-audit/'.$relativePath));
    expect($contents)->toBeString();

    return (string) $contents;
}

/**
 * @param  array{p: Procurement, request: DetailRequest, work: WorkId, input: DetailInput}  $fixture
 * @param  list<LotData>  $lots
 * @param  list<PurchaseItemRowData>  $items
 * @param  list<PartyData>  $parties
 */
function runLotDetailFinalization(
    array $fixture,
    string $title,
    string $sourceStage,
    ?string $initialPrice,
    array $lots,
    array $items,
    array $parties,
    ?SupplierResultsData $results,
    DateTimeImmutable $observedAt,
    ?object $extension = null,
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
            'fixture-lots-detail/1',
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
                new VersionedPayload('{"fixture":"detail-lots"}', 1),
                null,
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
            );

            return LedgerFixtures::storeWork($input, $intent, $run);
        });
    }

    $hash = ContentHash::of('lots-snapshot-'.$observedAt->format('U.u').'-'.count($lots).'-'.count($items));
    $parts = [
        new SnapshotPart('attributes', Completeness::Complete, true, $hash, $observedAt),
        new SnapshotPart('parties', $parties === [] ? Completeness::CompleteEmpty : Completeness::Complete, true, $hash, $observedAt),
        new SnapshotPart('items', $items === [] ? Completeness::CompleteEmpty : Completeness::Complete, true, $hash, $observedAt),
        new SnapshotPart('lots', $lots === [] ? Completeness::CompleteEmpty : Completeness::Complete, true, $hash, $observedAt),
    ];
    if ($results !== null) {
        $parts[] = new SnapshotPart('results', Completeness::Complete, false, $hash, $observedAt);
    }

    $snapshot = new ProcurementSnapshot(
        identity: $fixture['request']->identity,
        title: $title,
        sourceStage: $sourceStage,
        parties: $parties,
        items: $items,
        financing: [],
        documents: [],
        parts: $parts,
        extension: $extension ?? new EisDetailExtension(hasCommonInfo: true),
        results: $results,
        initialPrice: $initialPrice,
        lots: $lots,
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

test('AC-1: миграции intel_lot_profiles (FK на таксономию) и prc_bids lot_id UNIQUE (NULLS NOT DISTINCT) корректны и чисто откатываются через down()', function (): void {
    $intel = DB::connection('intel');
    $pgsql = DB::connection('pgsql');

    // 1. intel_lot_profiles существует только в agelto_intel_test, не партиционирована и ссылается только на термин таксономии.
    expect($pgsql->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname = 'intel_lot_profiles'"))->toBe([])
        ->and($intel->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname = 'intel_lot_profiles'"))->toHaveCount(1)
        ->and($intel->select("SELECT 1 FROM pg_partitioned_table pt JOIN pg_class c ON c.oid = pt.partrelid WHERE c.relname = 'intel_lot_profiles'"))->toBe([])
        ->and($intel->select("SELECT conname, confrelid::regclass::text AS target FROM pg_constraint WHERE conrelid = 'public.intel_lot_profiles'::regclass AND contype = 'f'"))
        ->toEqual([(object) ['conname' => 'intel_lot_profiles_primary_category_fk', 'target' => 'intel_taxonomy_terms']]);

    $intelIndexes = array_column(
        $intel->select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'intel_lot_profiles'"),
        'indexdef',
        'indexname',
    );
    expect($intelIndexes)->toHaveKeys([
        'intel_lot_profiles_pkey',
        'intel_lot_profiles_procurement_lot_key_unique',
        'intel_lot_profiles_primary_category_procurement_idx',
    ])
        ->and((string) $intelIndexes['intel_lot_profiles_procurement_lot_key_unique'])->toContain('(procurement_id, lot_external_key)')
        ->and((string) $intelIndexes['intel_lot_profiles_primary_category_procurement_idx'])->toContain('(primary_category_term_id, procurement_id)')
        ->and((string) $intelIndexes['intel_lot_profiles_primary_category_procurement_idx'])->toContain('WHERE (tenant_id IS NULL)');

    // CHECK на согласованность binding_id и lot_id отклоняет binding_id=1 при lot_id=NULL.
    expect(fn () => $intel->table('intel_lot_profiles')->insert([
        'id' => (string) Str::uuid7(),
        'procurement_id' => 999999,
        'lot_id' => null,
        'lot_external_key' => 'lot:bad',
        'binding_id' => 1,
        'tenant_id' => null,
        'input_signature_hash' => str_repeat('a', 64),
        'observed_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        'updated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
    ]))->toThrow(QueryException::class);

    // Откат и повторное применение intel миграции.
    // Откат DDL возвращает также внешний ключ из следующей миграции таксономии.
    $intel->beginTransaction();
    try {
        $intelMigrationPath = 'database/migrations/intel/2026_12_21_000001_create_intel_lot_profiles_table.php';
        expect(Artisan::call('migrate:rollback', [
            '--database' => 'intel',
            '--path' => $intelMigrationPath,
            '--force' => true,
            '--no-interaction' => true,
        ]))->toBe(0);
        expect($intel->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname = 'intel_lot_profiles'"))->toBe([]);

        expect(Artisan::call('migrate', [
            '--database' => 'intel',
            '--path' => $intelMigrationPath,
            '--force' => true,
            '--no-interaction' => true,
        ]))->toBe(0);
        expect($intel->select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relname = 'intel_lot_profiles'"))->toHaveCount(1);
    } finally {
        $intel->rollBack();
    }

    // 2. prc_bids UNIQUE индексы в pgsql содержат lot_id NULLS NOT DISTINCT и чисто откатываются через down().
    $bidsIndexes = array_column(
        $pgsql->select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'prc_bids'"),
        'indexdef',
        'indexname',
    );
    expect((string) $bidsIndexes['prc_bids_identified_participant_unique'])
        ->toContain('(procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE (organization_id IS NOT NULL)')
        ->and((string) $bidsIndexes['prc_bids_anonymous_participant_unique'])
        ->toContain('(procurement_id, lot_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE ((organization_id IS NULL) AND (participant_ordinal IS NOT NULL))');

    $migrationPath = 'database/migrations/2026_12_21_140000_update_prc_bids_lot_unique_indexes.php';
    expect(Artisan::call('migrate:rollback', [
        '--database' => 'pgsql',
        '--path' => $migrationPath,
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    $rolledBackIndexes = array_column(
        $pgsql->select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'prc_bids'"),
        'indexdef',
        'indexname',
    );
    expect((string) $rolledBackIndexes['prc_bids_identified_participant_unique'])
        ->toContain('(procurement_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE (organization_id IS NOT NULL)')
        ->and((string) $rolledBackIndexes['prc_bids_anonymous_participant_unique'])
        ->toContain('(procurement_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE (organization_id IS NULL)');

    expect(Artisan::call('migrate', [
        '--database' => 'pgsql',
        '--path' => $migrationPath,
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    $restoredIndexes = array_column(
        $pgsql->select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'prc_bids'"),
        'indexdef',
        'indexname',
    );
    expect((string) $restoredIndexes['prc_bids_identified_participant_unique'])
        ->toContain('(procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT');
});

test('AC-1 (негатив, фикстуры H0 fz44-single): однолотовая закупка 44-ФЗ даёт 0 строк в prc_lots и ровно 1 строку в intel_lot_profiles (binding_id=2, lot_id=NULL) строго afterCommit', function (): void {
    DetailFixtures::bind();
    Queue::fake();

    $html = fieldAuditFixture('fz44-single/common-info.html');
    $xml = fieldAuditFixture('fz44-single/viewXml.xml');

    $commonParsed = app(CommonInfoParser::class)->parse($html);
    expect($commonParsed->commonInfo->lots)->toBe([])
        ->and($commonParsed->commonInfo->initialPrice)->toBe('12538211.84');

    $identity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('0338200008726000058'),
    );
    $xmlParsed = (new EisXmlNoticeParser)->parse($xml, $identity);
    expect($xmlParsed)->not->toBeNull()
        ->and($xmlParsed['commonInfo']->lots)->toBe([])
        ->and($xmlParsed['commonInfo']->items)->toHaveCount(12)
        ->and($xmlParsed['commonInfo']->items[0]->classifierCodeOkpd2)->toBe('42.11.20.300')
        ->and($xmlParsed['commonInfo']->items[0]->lotNumber)->toBeNull();

    $intelWritesInsideTx = 0;
    $intelWritesAfterCommit = 0;
    DB::connection('intel')->listen(static function (QueryExecuted $query) use (&$intelWritesInsideTx, &$intelWritesAfterCommit): void {
        if (! str_contains($query->sql, 'intel_lot_profiles')) {
            return;
        }
        if (DB::connection('pgsql')->transactionLevel() > 0) {
            $intelWritesInsideTx++;
        } else {
            $intelWritesAfterCommit++;
        }
    });

    $f = DetailFixtures::work(value: '0338200008726000058');
    $t1 = new DateTimeImmutable('2026-12-21T10:00:00.000000+00:00');
    runLotDetailFinalization(
        fixture: $f,
        title: $xmlParsed['title'],
        sourceStage: 'Определение поставщика завершено',
        initialPrice: $xmlParsed['commonInfo']->initialPrice,
        lots: $xmlParsed['commonInfo']->lots,
        items: $xmlParsed['commonInfo']->items,
        parties: $xmlParsed['parties'],
        results: null,
        observedAt: $t1,
        extension: $xmlParsed['commonInfo']->extension,
    );

    expect(Lot::query()->where('procurement_id', $f['p']->id)->count())->toBe(0)
        ->and(PurchaseItem::query()->where('procurement_id', $f['p']->id)->count())->toBe(12)
        ->and(PurchaseItem::query()->where('procurement_id', $f['p']->id)->whereNotNull('lot_id')->count())->toBe(0)
        ->and($intelWritesInsideTx)->toBe(0)
        ->and($intelWritesAfterCommit)->toBeGreaterThanOrEqual(1);

    $profiles = app(LotProfileRepository::class)->findForProcurement($f['p']->id);
    expect($profiles)->toHaveCount(1)
        ->and((int) $profiles[0]['binding_id'])->toBe(LotProfileBindingCode::SingleProcurementScope->value)
        ->and($profiles[0]['lot_id'])->toBeNull()
        ->and((string) $profiles[0]['lot_external_key'])->toBe(LotProfileInput::SINGLE_PROCUREMENT_EXTERNAL_KEY)
        ->and($profiles[0]['tenant_id'])->toBeNull()
        ->and((string) $profiles[0]['okpd2_code'])->toBe('42.11.20.300')
        ->and((string) $profiles[0]['initial_price'])->toBe('12538211.84');

    $coverage = json_decode((string) $profiles[0]['coverage'], true, 512, JSON_THROW_ON_ERROR);
    expect($coverage['items_count'])->toBe(12);
});

test('AC-1 и AC-2 (фикстуры H0 multi-lot + fz223): явные лоты 223-ФЗ, привязка lot_id в prc_items/prc_bids/prc_awards, один участник на Лот 1 и Лот 2 без PG 23505, разные победители и идемпотентность intel_lot_profiles', function (): void {
    DetailFixtures::bind();
    Queue::fake();

    $parser = app(CommonInfoParser::class);
    $partiesParser = app(PartiesParser::class);

    // Проверка одиночного явного лота 223-ФЗ (fz223/lot-list.html).
    $fz223Lots = $parser->parseNotice223LotList(fieldAuditFixture('fz223/lot-list.html'));
    expect($fz223Lots)->toHaveCount(1)
        ->and($fz223Lots[0]->lotGuid)->toBe('075b1e7d-d1aa-4d24-b873-e5cd2679a5c6')
        ->and($fz223Lots[0]->initialPrice)->toBe('334800.04')
        ->and($fz223Lots[0]->okpd2Code)->toBe('80.20.10.000');

    // Разбор многолотовой закупки 223-ФЗ (multi-lot: 3 лота + позиции с lot-1..3.html + организация из common-info.html).
    $multiLotList = $parser->parseNotice223LotList(fieldAuditFixture('multi-lot/lot-list.html'));
    expect($multiLotList)->toHaveCount(3)
        ->and($multiLotList[0]->lotNumber)->toBe(1)
        ->and($multiLotList[0]->lotGuid)->toBe('5bc70565-4a3e-487a-a355-9d1559690236')
        ->and($multiLotList[0]->initialPrice)->toBe('228200.00')
        ->and($multiLotList[0]->currency)->toBe('RUB')
        ->and($multiLotList[0]->okpd2Code)->toBe('08.93.10.115')
        ->and($multiLotList[0]->okvedCode)->toBe('08.93')
        ->and($multiLotList[0]->status)->toBe(ProcurementStatus::Unknown->value)
        ->and($multiLotList[1]->lotNumber)->toBe(2)
        ->and($multiLotList[1]->lotGuid)->toBe('96da4f2c-8414-4607-a975-947df3912ba2')
        ->and($multiLotList[1]->initialPrice)->toBe('3686320.00')
        ->and($multiLotList[2]->lotNumber)->toBe(3)
        ->and($multiLotList[2]->lotGuid)->toBe('7c9a0de5-3ba8-4b89-bbb6-6f238d453374')
        ->and($multiLotList[2]->initialPrice)->toBe('2025558.00');

    $allItems = [];
    foreach ($multiLotList as $index => $lot) {
        $lotFile = sprintf('multi-lot/lot-%d.html', $index + 1);
        $lotInfo = $parser->parseNotice223LotInfo(fieldAuditFixture($lotFile), $lot->lotGuid);
        expect($lotInfo['lot'])->not->toBeNull()
            ->and($lotInfo['lot']?->lotNumber)->toBe($lot->lotNumber)
            ->and($lotInfo['items'])->not->toBeEmpty();
        array_push($allItems, ...$lotInfo['items']);
    }
    // Лот 1: 1 позиция, Лот 2: 1 позиция, Лот 3: 2 позиции (и все начинаются с position_number = 1!).
    expect($allItems)->toHaveCount(4);

    $parties223 = $partiesParser->parseWithReconciliation(fieldAuditFixture('multi-lot/common-info.html'));
    expect($parties223['complete'])->toBeTrue()
        ->and($parties223['parties'])->toHaveCount(2)
        ->and($parties223['parties'][0]->organization->inn)->toBe('2312054894')
        ->and($parties223['parties'][0]->organization->kpp)->toBe('231001001')
        ->and($parties223['parties'][0]->organization->ogrn)->toBe('1022301974420');

    // Многолотовая вкладка supplier-results:
    // Один и тот же поставщик ООО «Альфа» (ИНН 7707083893) подаётся на Лот 1 (победитель) И на Лот 2 (участник №2);
    // ООО «Бета» (ИНН 7728168971) подаётся на Лот 1 (участник №2) И на Лот 2 (победитель);
    // плюс анонимный участник с participant_ordinal=3 подаётся на оба лота.
    $resultsHtml = <<<'HTML'
        <html><body>
        <section class="blockInfo__section">
            <span class="section__title">Наименование протокола определения поставщика (подрядчика, исполнителя)</span>
            <span class="section__info">Протокол подведения итогов от 21.12.2026 № ИМЛ-223</span>
        </section>
        <div id="supplier-def-result-participant-table-1" data-lot-number="1" data-lot-guid="5bc70565-4a3e-487a-a355-9d1559690236">
            <h3>Лот № 1</h3>
            <table class="tableBlock">
                <thead><tr><th>Номер заявки</th><th>Порядковый номер</th><th>Цена</th><th>Наименование</th><th>ИНН</th><th>КПП</th></tr></thead>
                <tbody>
                    <tr><td>101</td><td>1 — победитель</td><td>210 000,00 ₽</td><td>ООО «Альфа»</td><td>7707083893</td><td>770701001</td></tr>
                    <tr><td>102</td><td>2</td><td>220 000,00 ₽</td><td>ООО «Бета»</td><td>7728168971</td><td>772801001</td></tr>
                    <tr><td>103</td><td>3</td><td>225 000,00 ₽</td><td>Участник без ИНН</td><td></td><td></td></tr>
                </tbody>
            </table>
        </div>
        <div id="supplier-def-result-participant-table-2" data-lot-number="2" data-lot-guid="96da4f2c-8414-4607-a975-947df3912ba2">
            <h3>Лот № 2</h3>
            <table class="tableBlock">
                <thead><tr><th>Номер заявки</th><th>Порядковый номер</th><th>Цена</th><th>Наименование</th><th>ИНН</th><th>КПП</th></tr></thead>
                <tbody>
                    <tr><td>201</td><td>1 — победитель</td><td>3 500 000,00 ₽</td><td>ООО «Бета»</td><td>7728168971</td><td>772801001</td></tr>
                    <tr><td>202</td><td>2</td><td>3 600 000,00 ₽</td><td>ООО «Альфа»</td><td>7707083893</td><td>770701001</td></tr>
                    <tr><td>203</td><td>3</td><td>3 650 000,00 ₽</td><td>Участник без ИНН</td><td></td><td></td></tr>
                </tbody>
            </table>
        </div>
        </body></html>
        HTML;

    $results = app(SupplierResultsParser::class)->parse($resultsHtml, strict: true);
    expect($results->hasMultipleWinners())->toBeFalse()
        ->and($results->bids)->toHaveCount(6)
        ->and($results->awards)->toHaveCount(2)
        ->and($results->award)->toBeNull()
        ->and($results->awards[0]->lotNumber)->toBe(1)
        ->and($results->awards[0]->winner?->inn)->toBe('7707083893')
        ->and($results->awards[1]->lotNumber)->toBe(2)
        ->and($results->awards[1]->winner?->inn)->toBe('7728168971');

    $f = DetailFixtures::work(value: '32616696425');
    $t1 = new DateTimeImmutable('2026-12-21T11:00:00.000000+00:00');

    runLotDetailFinalization(
        fixture: $f,
        title: 'Поставка технической соли (галит) и соли таблетированной',
        sourceStage: 'Работа комиссии',
        initialPrice: '5940078.00',
        lots: $multiLotList,
        items: $allItems,
        parties: $parties223['parties'],
        results: $results,
        observedAt: $t1,
    );

    $lotsDb = Lot::query()->where('procurement_id', $f['p']->id)->orderBy('lot_number')->get();
    expect($lotsDb)->toHaveCount(3);
    $lot1Id = (int) $lotsDb[0]->id;
    $lot2Id = (int) $lotsDb[1]->id;
    $lot3Id = (int) $lotsDb[2]->id;

    // prc_items привязаны к своим lot_id (1, 1, 2 позиции; position_number=1 сохранён в каждом лоте).
    expect(PurchaseItem::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot1Id)->count())->toBe(1)
        ->and(PurchaseItem::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot2Id)->count())->toBe(1)
        ->and(PurchaseItem::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot3Id)->count())->toBe(2);

    // prc_bids: 6 заявок (по 3 на Лот 1 и Лот 2) — 1 участник на оба лота БЕЗ PG 23505!
    expect(Bid::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot1Id)->count())->toBe(3)
        ->and(Bid::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot2Id)->count())->toBe(3);

    // prc_awards: 2 разных победителя по Лоту 1 и Лоту 2, оба с ролью winner в prc_procurement_parties!
    $award1 = Award::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot1Id)->sole();
    $award2 = Award::query()->where('procurement_id', $f['p']->id)->where('lot_id', $lot2Id)->sole();
    expect($award1->winner_org_id)->not->toBeNull()
        ->and($award2->winner_org_id)->not->toBeNull()
        ->and($award1->winner_org_id)->not->toBe($award2->winner_org_id)
        ->and((string) $award1->final_price)->toBe('210000.00')
        ->and((string) $award2->final_price)->toBe('3500000.00');

    $winnerPartyOrgIds = ProcurementParty::query()
        ->where('procurement_id', $f['p']->id)
        ->where('role', ProcurementPartyRole::Winner->value)
        ->pluck('organization_id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->sort()
        ->values()
        ->all();
    $expectedWinners = [(int) $award1->winner_org_id, (int) $award2->winner_org_id];
    sort($expectedWinners);
    expect($winnerPartyOrgIds)->toBe($expectedWinners);

    // intel_lot_profiles: 3 строки с binding_id=1 и корректными lot_id / coverage.
    $profilesBefore = app(LotProfileRepository::class)->findForProcurement($f['p']->id);
    expect($profilesBefore)->toHaveCount(3)
        ->and((int) $profilesBefore[0]['binding_id'])->toBe(LotProfileBindingCode::ExplicitLot->value)
        ->and((int) $profilesBefore[0]['lot_id'])->toBe($lot1Id)
        ->and((string) $profilesBefore[0]['lot_external_key'])->toBe('guid:5bc70565-4a3e-487a-a355-9d1559690236')
        ->and((int) $profilesBefore[1]['lot_id'])->toBe($lot2Id)
        ->and((int) $profilesBefore[2]['lot_id'])->toBe($lot3Id);

    $lot1Coverage = json_decode((string) $profilesBefore[0]['coverage'], true, 512, JSON_THROW_ON_ERROR);
    expect($lot1Coverage)->toEqual(['items_count' => 1, 'bids_count' => 3, 'awards_count' => 1]);

    // Конкурентность / идемпотентность: повторный detail sync с неизменным input_signature_hash НЕ перезаписывает intel_lot_profiles и не плодит дубли!
    $t2 = new DateTimeImmutable('2026-12-21T12:30:00.000000+00:00');
    runLotDetailFinalization(
        fixture: $f,
        title: 'Поставка технической соли (галит) и соли таблетированной',
        sourceStage: 'Работа комиссии',
        initialPrice: '5940078.00',
        lots: $multiLotList,
        items: $allItems,
        parties: $parties223['parties'],
        results: $results,
        observedAt: $t2,
    );

    $profilesAfter = app(LotProfileRepository::class)->findForProcurement($f['p']->id);
    expect(Lot::query()->where('procurement_id', $f['p']->id)->count())->toBe(3)
        ->and(PurchaseItem::query()->where('procurement_id', $f['p']->id)->count())->toBe(4)
        ->and(Bid::query()->where('procurement_id', $f['p']->id)->count())->toBe(6)
        ->and(Award::query()->where('procurement_id', $f['p']->id)->count())->toBe(2)
        ->and($profilesAfter)->toHaveCount(3)
        ->and($profilesAfter[0]['id'])->toBe($profilesBefore[0]['id'])
        ->and($profilesAfter[0]['updated_at'])->toBe($profilesBefore[0]['updated_at'])
        ->and($profilesAfter[0]['input_signature_hash'])->toBe($profilesBefore[0]['input_signature_hash']);
});

test('AC-2 (негатив): два победителя внутри ОДНОГО лота по-прежнему детектируются как неоднозначность в SupplierResultsData и DetailFinalizer::preparePublication()', function (): void {
    $ambiguousHtml = <<<'HTML'
        <html><body>
        <section class="blockInfo__section">
            <span class="section__title">Наименование протокола определения поставщика (подрядчика, исполнителя)</span>
            <span class="section__info">Протокол подведения итогов от 21.12.2026 № ИМЛ-АМБ</span>
        </section>
        <div id="supplier-def-result-participant-table-1" data-lot-number="1">
            <table class="tableBlock">
                <thead><tr><th>Номер заявки</th><th>Порядковый номер</th><th>Цена</th></tr></thead>
                <tbody>
                    <tr><td>1</td><td>1 — победитель</td><td>100 000,00</td></tr>
                    <tr><td>2</td><td>1 — победитель</td><td>105 000,00</td></tr>
                </tbody>
            </table>
        </div>
        <div id="supplier-def-result-participant-table-2" data-lot-number="2">
            <table class="tableBlock">
                <thead><tr><th>Номер заявки</th><th>Порядковый номер</th><th>Цена</th></tr></thead>
                <tbody>
                    <tr><td>3</td><td>1 — победитель</td><td>200 000,00</td></tr>
                </tbody>
            </table>
        </div>
        </body></html>
        HTML;

    $parsed = app(SupplierResultsParser::class)->parse($ambiguousHtml, strict: true);
    expect($parsed->hasMultipleWinners())->toBeTrue();

    $identity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('0338200008726099999'),
    );
    $now = new DateTimeImmutable('2026-12-21T13:00:00+00:00');
    $result = new DetailResult(
        snapshot: new ProcurementSnapshot(
            identity: $identity,
            title: 'Многолотовая с конфликтом в Лоте 1',
            sourceStage: 'Завершена',
            parties: [],
            items: [],
            financing: [],
            documents: [],
            parts: [new SnapshotPart('results', Completeness::Complete, true, ContentHash::of('ambig'), $now)],
            results: $parsed,
        ),
        progress: new DetailProgress,
        consistency: SnapshotConsistency::BoundedRevalidated,
        observedAt: $now,
    );

    try {
        app(DetailFinalizer::class)->preparePublication($result);
        $this->fail('Ожидался PublicationBlocked(PolicyReview) при двух победителях внутри одного лота.');
    } catch (PublicationBlocked $blocked) {
        expect($blocked->reason)->toBe(BlockedReason::PolicyReview);
    }
});

test('AC-1 (негатив): отказ DB::connection(intel) не срывает detail sync (fail-open), а rollback pgsql эмитит 0 строк в intel_lot_profiles', function (): void {
    DetailFixtures::bind();
    Queue::fake();

    // 1. Rollback транзакции pgsql -> 0 строк в intel_lot_profiles!
    $rollbackProc = Procurement::factory()->create();
    try {
        DB::transaction(static function () use ($rollbackProc): void {
            app(ProcurementDetailStoreRepository::class)->upsertLot($rollbackProc->id, 1, [
                'lot_guid' => 'rollback-lot-guid-1',
                'subject' => 'Лот, который будет откачен',
                'status' => ProcurementStatus::Unknown->value,
                'initial_price' => '150000.00',
                'currency' => 'RUB',
            ]);
            $profiles = app(ProcurementDetailStoreRepository::class)
                ->buildLotProfileInputs($rollbackProc, new DateTimeImmutable('2026-12-21T14:00:00+00:00'));
            app(LotProfileRepository::class)->scheduleAfterCommit($rollbackProc->id, $profiles);

            throw new RuntimeException('forced-pgsql-rollback');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(Lot::query()->where('procurement_id', $rollbackProc->id)->count())->toBe(0)
        ->and(app(LotProfileRepository::class)->findForProcurement($rollbackProc->id))->toBe([]);

    // 2. Физическая недоступность DB::connection('intel') -> fail-open, detail sync в pgsql коммитится успешно!
    $warnings = [];
    Log::listen(static function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning' && $event->message === 'intel.lot_profiles.write_failed') {
            $warnings[] = $event->context;
        }
    });

    $fDown = DetailFixtures::work(registry: $rollbackProc->registry, value: 'h1b2-intel-down');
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

        runLotDetailFinalization(
            fixture: $fDown,
            title: 'Закупка при недоступной внешней БД intel',
            sourceStage: 'Подача заявок',
            initialPrice: '500000.00',
            lots: [new LotData(lotNumber: 1, subject: 'Лот 1', lotGuid: 'down-lot-1', initialPrice: '500000.00', currency: 'RUB')],
            items: [],
            parties: [],
            results: null,
            observedAt: new DateTimeImmutable('2026-12-21T14:05:00+00:00'),
        );

        expect(Lot::query()->where('procurement_id', $fDown['p']->id)->count())->toBe(1)
            ->and(LotProfileRepository::writeFailureCount())->toBe(1)
            ->and($warnings)->not->toBeEmpty();
    } finally {
        config([
            'database.connections.intel.host' => $originalHost,
            'database.connections.intel.port' => $originalPort,
            'database.connections.intel.connect_timeout' => $originalTimeout,
        ]);
        DB::purge('intel');
    }
});

test('AC-2 (совместная закупка HTML и XML): организатор + N заказчиков сохраняются в prc_procurement_parties без схлопывания и с customer_org_id=NULL', function (): void {
    // 1. HTML совместной закупки: организатор + 3 заказчика (с валидными ИНН-10 внутри 36-значного ИКЗ).
    $jointHtml = <<<'HTML'
        <html><body>
        <section class="blockInfo__section">
            <span class="section__title">Размещение осуществляет</span>
            <span class="section__info">Организатор совместного конкурса или аукциона <a href="/epz/organization/view/info.html?organizationCode=01732000014">ГКУ «Дирекция совместных закупок»</a></span>
        </section>
        <div class="row blockInfo">
            <h2 class="blockInfo__title">Контактная информация</h2>
            <section class="blockInfo__section">
                <span class="section__title">Организация, осуществляющая размещение</span>
                <span class="section__info">ГКУ «Дирекция совместных закупок»</span>
            </section>
            <section class="blockInfo__section">
                <span class="section__title">Размещение осуществляет</span>
                <span class="section__info">Организатор совместного конкурса или аукциона</span>
            </section>
            <section class="blockInfo__section">
                <span class="section__title">Регион</span>
                <span class="section__info">г. Москва</span>
            </section>
            <section class="blockInfo__section">
                <span class="section__title">Ответственное должностное лицо</span>
                <span class="section__info">Петров П. П.</span>
            </section>
        </div>
        <div class="row lots-block">
            <div class="lots-block-title"><span class="collapse__title_text">Требования заказчика «ГБУ Школа № 1»</span></div>
            <section class="blockInfo__section">
                <span class="section__title">Идентификационный код закупки (ИКЗ)</span>
                <span class="section__info">262770708389377070100100010014211244</span>
            </section>
        </div>
        <div class="row lots-block">
            <div class="lots-block-title"><span class="collapse__title_text">Требования заказчика «ГБУ Школа № 2»</span></div>
            <section class="blockInfo__section">
                <span class="section__title">Идентификационный код закупки (ИКЗ)</span>
                <span class="section__info">262772816897177280100100020014211244</span>
            </section>
        </div>
        <div class="row lots-block">
            <div class="lots-block-title"><span class="collapse__title_text">Требования заказчика «ГБУ Школа № 3»</span></div>
            <section class="blockInfo__section">
                <span class="section__title">Идентификационный код закупки (ИКЗ)</span>
                <span class="section__info">262410112488141010100100030014211244</span>
            </section>
        </div>
        </body></html>
        HTML;

    $parsedHtmlParties = app(PartiesParser::class)->parseWithReconciliation($jointHtml, strict: true);
    expect($parsedHtmlParties['complete'])->toBeTrue();

    $procurementHtml = Procurement::factory()->create();
    app(OrganizationPartiesProcessor::class)->process($procurementHtml, $parsedHtmlParties['parties']);
    // Повторный sync идемпотентен.
    app(OrganizationPartiesProcessor::class)->process($procurementHtml, $parsedHtmlParties['parties']);

    $htmlPartiesDb = ProcurementParty::query()->where('procurement_id', $procurementHtml->id)->get();
    expect($procurementHtml->refresh()->customer_org_id)->toBeNull()
        ->and($htmlPartiesDb->where('role', ProcurementPartyRole::Placer)->count())->toBe(1)
        ->and($htmlPartiesDb->where('role', ProcurementPartyRole::AuthorizedBody)->count())->toBe(1)
        ->and($htmlPartiesDb->where('role', ProcurementPartyRole::Customer)->count())->toBe(3)
        ->and($htmlPartiesDb->where('role', ProcurementPartyRole::Customer)->pluck('organization_id')->unique()->count())->toBe(3);

    // 2. XML совместной закупки: responsibleRole=RA + 3 customerRequirementInfo с долями НМЦК.
    $jointXml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <epNotificationEF2020 xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
            <commonInfo>
                <purchaseNumber>0173200001426000777</purchaseNumber>
                <purchaseObjectInfo>Совместная закупка продуктов питания для 3 учреждений</purchaseObjectInfo>
            </commonInfo>
            <purchaseResponsibleInfo>
                <responsibleOrgInfo>
                    <regNum>01732000014</regNum>
                    <fullName>ГКУ «Центр совместных закупок»</fullName>
                    <INN>7702070139</INN>
                    <KPP>770201001</KPP>
                </responsibleOrgInfo>
                <responsibleRole>RA</responsibleRole>
            </purchaseResponsibleInfo>
            <notificationInfo>
                <contractConditionsInfo>
                    <maxPriceInfo><maxPrice>900000.00</maxPrice></maxPriceInfo>
                </contractConditionsInfo>
                <customerRequirementsInfo>
                    <customerRequirementInfo>
                        <customer><regNum>03732000001</regNum><fullName>ГБУ Больница № 1</fullName><INN>7707083893</INN><KPP>770701001</KPP></customer>
                        <contractConditionsInfo>
                            <maxPriceInfo><maxPrice>300000.00</maxPrice></maxPriceInfo>
                            <IKZInfo><purchaseCode>262770708389377070100100010011011244</purchaseCode></IKZInfo>
                        </contractConditionsInfo>
                    </customerRequirementInfo>
                    <customerRequirementInfo>
                        <customer><regNum>03732000002</regNum><fullName>ГБУ Больница № 2</fullName><INN>7728168971</INN><KPP>772801001</KPP></customer>
                        <contractConditionsInfo>
                            <maxPriceInfo><maxPrice>350000.00</maxPrice></maxPriceInfo>
                            <IKZInfo><purchaseCode>262772816897177280100100020011011244</purchaseCode></IKZInfo>
                        </contractConditionsInfo>
                    </customerRequirementInfo>
                    <customerRequirementInfo>
                        <customer><regNum>03732000003</regNum><fullName>ГБУ Больница № 3</fullName><INN>4101124881</INN><KPP>410101001</KPP></customer>
                        <contractConditionsInfo>
                            <maxPriceInfo><maxPrice>250000.00</maxPrice></maxPriceInfo>
                            <IKZInfo><purchaseCode>262410112488141010100100030011011244</purchaseCode></IKZInfo>
                        </contractConditionsInfo>
                    </customerRequirementInfo>
                </customerRequirementsInfo>
            </notificationInfo>
        </epNotificationEF2020>
        XML;

    $jointIdentity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('0173200001426000777'),
    );
    $xmlParsed = (new EisXmlNoticeParser)->parse($jointXml, $jointIdentity);
    expect($xmlParsed)->not->toBeNull()
        ->and($xmlParsed['partiesComplete'])->toBeTrue();

    $procurementXml = Procurement::factory()->create();
    app(OrganizationPartiesProcessor::class)->process($procurementXml, $xmlParsed['parties']);

    $xmlCustomers = ProcurementParty::query()
        ->where('procurement_id', $procurementXml->id)
        ->where('role', ProcurementPartyRole::Customer->value)
        ->get();

    expect($procurementXml->refresh()->customer_org_id)->toBeNull()
        ->and(ProcurementParty::query()->where('procurement_id', $procurementXml->id)->where('role', ProcurementPartyRole::Placer->value)->count())->toBe(1)
        ->and(ProcurementParty::query()->where('procurement_id', $procurementXml->id)->where('role', ProcurementPartyRole::AuthorizedBody->value)->count())->toBe(1)
        ->and($xmlCustomers)->toHaveCount(3)
        ->and($xmlCustomers->pluck('organization_id')->unique()->count())->toBe(3)
        ->and($xmlCustomers->pluck('attributes')->map(static fn (mixed $a): ?string => is_array($a) ? ($a['customer_share_price'] ?? null) : ($a instanceof Collection ? $a->get('customer_share_price') : null))->sort()->values()->all())
        ->toBe(['250000.00', '300000.00', '350000.00']);
});

test('AC-1 и AC-2: DetailValueCodec обратно совместим со старыми чекпоинтами и чисто делает round-trip для многолотовых ProcurementSnapshot / SupplierResultsData', function (): void {
    $codec = new DetailValueCodec(EisDetailExtension::class);
    $identity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('32616696425'),
    );
    $now = new DateTimeImmutable('2026-12-21T15:00:00.000000+00:00');

    $snapshot = new ProcurementSnapshot(
        identity: $identity,
        title: 'Многолотовая закупка соли',
        sourceStage: 'Работа комиссии',
        parties: [
            new PartyData(
                role: ProcurementPartyRole::Customer,
                organization: new OrganizationData(fullName: 'ООО «Заказчик»', inn: '7707083893', kpp: '770701001'),
                attributes: ['customer_share_price' => '228200.00'],
            ),
        ],
        items: [
            new PurchaseItemRowData(
                positionNumber: 1,
                name: 'Соль таблетированная',
                characteristics: null,
                classifierScheme: 'okpd2',
                classifierCodeOkpd2: '08.93.10.115',
                classifierCodeKtru: null,
                unit: 'Килограмм',
                quantity: '7000.00000',
                unitPrice: null,
                totalCost: null,
                lotNumber: 1,
                lotGuid: '5bc70565-4a3e-487a-a355-9d1559690236',
            ),
        ],
        financing: [],
        documents: [],
        parts: [new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('codec-test'), $now)],
        extension: new EisDetailExtension(hasCommonInfo: true),
        results: new SupplierResultsData(
            protocol: new ProtocolData(
                type: ProtocolType::Summary->value,
                sourceNumber: 'П-1',
                signedAt: Carbon::parse('2026-12-21'),
                publishedAt: Carbon::parse('2026-12-21'),
            ),
            bids: [
                new BidData(
                    organization: new OrganizationData(fullName: 'ООО «Альфа»', inn: '7707083893'),
                    participantOrdinal: 1,
                    price: '210000.00',
                    status: BidStatus::Winner,
                    bidNumber: '101',
                    lotNumber: 1,
                    lotGuid: '5bc70565-4a3e-487a-a355-9d1559690236',
                ),
                new BidData(
                    organization: new OrganizationData(fullName: 'ООО «Бета»', inn: '7728168971'),
                    participantOrdinal: 1,
                    price: '3500000.00',
                    status: BidStatus::Winner,
                    bidNumber: '201',
                    lotNumber: 2,
                    lotGuid: '96da4f2c-8414-4607-a975-947df3912ba2',
                ),
            ],
            award: null,
            awards: [
                new AwardData(
                    winner: new OrganizationData(fullName: 'ООО «Альфа»', inn: '7707083893'),
                    finalPrice: '210000.00',
                    status: AwardStatus::Awarded,
                    awardedAt: Carbon::parse('2026-12-21'),
                    lotNumber: 1,
                    lotGuid: '5bc70565-4a3e-487a-a355-9d1559690236',
                ),
                new AwardData(
                    winner: new OrganizationData(fullName: 'ООО «Бета»', inn: '7728168971'),
                    finalPrice: '3500000.00',
                    status: AwardStatus::Awarded,
                    awardedAt: Carbon::parse('2026-12-21'),
                    lotNumber: 2,
                    lotGuid: '96da4f2c-8414-4607-a975-947df3912ba2',
                ),
            ],
        ),
        initialPrice: '3914520.00',
        lots: [
            new LotData(
                lotNumber: 1,
                subject: 'Лот 1',
                status: ProcurementStatus::Unknown->value,
                lotGuid: '5bc70565-4a3e-487a-a355-9d1559690236',
                initialPrice: '228200.00',
                currency: 'RUB',
                okpd2Code: '08.93.10.115',
                attributes: ['source' => 'notice223_lot_list'],
            ),
        ],
    );

    $encoded = $codec->encode($snapshot);
    $decoded = $codec->decode($encoded);
    expect($decoded)->toBeInstanceOf(ProcurementSnapshot::class)
        ->and($codec->encode($decoded))->toBe($encoded);

    // Проверка обратной совместимости: старый JSON без полей lots/lotNumber/lotGuid/awards/attributes декодируется без ошибки.
    $legacyPayload = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    unset($legacyPayload['value']['lots']);
    unset($legacyPayload['value']['items']['array'][0]['value']['lotNumber'], $legacyPayload['value']['items']['array'][0]['value']['lotGuid']);
    unset($legacyPayload['value']['parties']['array'][0]['value']['attributes']);
    unset($legacyPayload['value']['results']['value']['awards']);
    unset($legacyPayload['value']['results']['value']['bids']['array'][0]['value']['lotNumber'], $legacyPayload['value']['results']['value']['bids']['array'][0]['value']['lotGuid']);
    unset($legacyPayload['value']['results']['value']['bids']['array'][1]['value']['lotNumber'], $legacyPayload['value']['results']['value']['bids']['array'][1]['value']['lotGuid']);

    $decodedLegacy = $codec->decode(json_encode($legacyPayload, JSON_THROW_ON_ERROR));
    expect($decodedLegacy)->toBeInstanceOf(ProcurementSnapshot::class);
    assert($decodedLegacy instanceof ProcurementSnapshot);
    expect($decodedLegacy->lots)->toBe([])
        ->and($decodedLegacy->items[0]->lotNumber)->toBeNull()
        ->and($decodedLegacy->parties[0]->attributes)->toBeNull();
});
