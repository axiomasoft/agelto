<?php

declare(strict_types=1);

use App\Dto\Organization\OrganizationIdentifierData;
use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Control\ProcurementIdentity;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\Platform\Completeness;
use App\Models\Organization\Organization;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentReferenceLocks;
use App\Services\Organization\OrganizationResolver;
use App\Services\Platforms\Eis\Card\CommonInfoParser;
use App\Services\Platforms\Eis\Card\DocumentsParser;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Platforms\Eis\Card\PartiesParser;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use App\Services\Procurement\Acquisition\Detail\HeadSnapshot;
use App\Services\Procurement\Acquisition\Detail\SnapshotFinalizer;
use Illuminate\Config\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\ProcessCore\ContractFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

function eisXmlMetadataNotice(string $regNumber = '0338200009125000001'): string
{
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<ns2:export xmlns:ns2="http://zakupki.gov.ru/oos/export/1" xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
  <epNotificationEF2020>
    <commonInfo>
      <purchaseNumber>{$regNumber}</purchaseNumber>
      <docType>epNotificationEF2020</docType>
      <purchaseObjectInfo>Капитальный ремонт здания школы</purchaseObjectInfo>
      <purchaseStage>Подача заявок</purchaseStage>
    </commonInfo>
    <purchaseResponsibleInfo>
      <responsibleOrgInfo>
        <regNum>01013000002</regNum>
        <fullName>АДМИНИСТРАЦИЯ ГОРОДСКОГО ОКРУГА ГОРОД АГИДЕЛЬ</fullName>
      </responsibleOrgInfo>
    </purchaseResponsibleInfo>
    <notificationInfo>
      <contractConditionsInfo>
        <maxPriceInfo>
          <maxPrice>2500000.00</maxPrice>
        </maxPriceInfo>
      </contractConditionsInfo>
      <customerRequirementsInfo>
        <customerRequirementInfo>
          <customer>
            <regNum>03382000092</regNum>
            <fullName>МКУ «Отдел строительства»</fullName>
          </customer>
          <IKZInfo>
            <purchaseCode>253025302055102530100100040014321244</purchaseCode>
          </IKZInfo>
        </customerRequirementInfo>
      </customerRequirementsInfo>
    </notificationInfo>
    <attachmentsInfo>
      <attachmentInfo>
        <publishedContentId>AAAABBBBCCCCDDDDEEEEFFFF00001111</publishedContentId>
        <fileName>ЛСР.xlsx</fileName>
        <docDescription>Обоснование  НМЦК</docDescription>
        <url>https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=AAAABBBBCCCCDDDDEEEEFFFF00001111</url>
      </attachmentInfo>
    </attachmentsInfo>
  </epNotificationEF2020>
</ns2:export>
XML;
}

function eisDetailRequestFor(string $regNumber): DetailRequest
{
    return new DetailRequest(
        registry: 'fz44',
        identity: new SourceIdentity(
            new PlatformCode(EisDefinition::CODE),
            new SourceIdentifierType('registry:44fz'),
            new SourceIdentifierValue($regNumber),
        ),
        locator: new CursorEnvelope('eis.card', 1, 'ea20'),
    );
}

function createEisProcurement(string $regNumber = '0338200009125000001', ?string $regionCode = null): Procurement
{
    $platform = Platform::query()->firstOrCreate(['code' => EisDefinition::CODE], ['name' => 'ЕИС', 'is_public' => true]);
    $registry = Registry::query()->firstOrCreate(
        ['platform_id' => $platform->id, 'code' => 'fz44'],
        ['name' => '44-ФЗ'],
    );

    return Procurement::factory()->create([
        'platform_id' => $platform->id,
        'registry_id' => $registry->id,
        'source_identity_type' => 'registry:44fz',
        'source_identity_value' => $regNumber,
        'source_updated_has_day_precision' => false,
        'revision_count' => 0,
        'region_code' => $regionCode,
    ])->refresh();
}

/**
 * @param  list<DocumentReference>  $refs
 */
function persistDocumentReferences(Procurement $procurement, array $refs): void
{
    DB::transaction(function () use ($procurement, $refs): void {
        $locks = new DocumentReferenceLocks($procurement->platform_id, $procurement->id, $refs);
        $locks->lockIdentities();
        $locks->lockSubjects();
        $catalog = app(DocumentCatalogRepository::class);
        foreach ($refs as $ref) {
            $catalog->upsertReference($procurement, $ref, LedgerFixtures::hash('metadata propagation access'));
        }
    });
}

test('AC-1: docDescription/kind сквозным образом пишется в prc_documents.kind через XML и HTML, а повтор с NULL не стирает kind', function (): void {
    $procurement = createEisProcurement('0338200009125000001');
    $request = eisDetailRequestFor($procurement->source_identity_value);
    $identity = $request->identity;

    // 1. XML -> EisDetailSource (documents) -> DocumentCatalogRepository -> prc_documents.kind
    $xml = eisXmlMetadataNotice($procurement->source_identity_value);
    $base = require base_path('config/platforms/eis.php');
    $base['detail_source_mode'] = 'xml';
    $policy = new EisPolicy(new Repository(['platforms' => ['eis' => $base]]));
    $routes = new EisCardRoutes(['ea20' => [
        'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={regNumber}',
        'documents' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber={regNumber}',
        'event-journal' => null,
        'supplier-results' => null,
    ]]);
    $outbound = new RecordingOutbound([
        new TransportSucceeded(new ResponseEnvelope(
            200,
            ['content-type' => ['application/xml; charset=UTF-8']],
            new DecodedTextBody($xml, 'UTF-8'),
            strlen($xml),
            strlen($xml),
        )),
    ]);
    $xmlSource = new EisDetailSource($policy, $routes, app(EisDetailParser::class), $outbound, ContractFixtures::id());
    $fetched = $xmlSource->fetchPart($request, 'documents', ContractRuntime::context());
    expect($fetched)->toBeInstanceOf(DetailFetched::class);
    assert($fetched instanceof DetailFetched);
    expect($fetched->snapshot->documents)->toHaveCount(1)
        ->and($fetched->snapshot->documents[0]->kind)->toBe('Обоснование НМЦК');

    $ref = $fetched->snapshot->documents[0];
    $boundRef = new DocumentReference(
        procurement: $identity,
        externalId: $ref->externalId,
        title: $ref->title,
        url: $ref->url,
        sourceKey: $ref->sourceKey,
        expiresAt: $ref->expiresAt,
        kind: $ref->kind,
    );
    persistDocumentReferences($procurement, [$boundRef]);

    $doc = Document::query()
        ->where('procurement_id', $procurement->id)
        ->where('external_id', 'AAAABBBBCCCCDDDDEEEEFFFF00001111')
        ->firstOrFail();
    expect($doc->kind)->toBe('Обоснование НМЦК');

    // Идемпотентность: повторный sync с тем же kind не плодит дубль, а с kind=null не затирает заполненный kind.
    persistDocumentReferences($procurement, [$boundRef]);
    persistDocumentReferences($procurement, [new DocumentReference(
        procurement: $identity,
        externalId: $boundRef->externalId,
        title: $boundRef->title,
        url: $boundRef->url,
        sourceKey: $boundRef->sourceKey,
        kind: null,
    )]);
    expect(Document::query()->where('procurement_id', $procurement->id)->count())->toBe(1)
        ->and($doc->refresh()->kind)->toBe('Обоснование НМЦК');

    // 2. HTML DocumentsParser -> EisDetailSource::parse -> DocumentCatalogRepository -> prc_documents.kind
    $html = '<a class="cardMainInfo__purchaseLink">№ '.$procurement->source_identity_value.'</a>'
        .'<div class="row no-gutters notice-documents blockInfo__section">'
        .'<div class="col-sm-6 b-r"><div class="section__title">Проект контракта</div></div>'
        .'<div class="col-sm-6"><div class="blockFilesTabDocs">'
        .'<div class="section__title mb-3">Прикрепленные файлы</div>'
        .'<div class="attachment row"><span class="section__value">'
        .'<a href="https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=BBBBCCCCDDDDEEEEFFFF000011112222" title="contract.docx">contract.docx</a>'
        .'</span></div></div></div></div>';
    $htmlSource = new EisDetailSource(new EisPolicy(config()), $routes, app(EisDetailParser::class), new RecordingOutbound, ContractFixtures::id());
    $htmlFetched = $htmlSource->parse($request, [
        'documents' => ContractRuntime::response($html, 'text/html; charset=UTF-8'),
    ]);
    expect($htmlFetched)->toBeInstanceOf(DetailFetched::class);
    assert($htmlFetched instanceof DetailFetched);
    expect($htmlFetched->snapshot->documents[0]->kind)->toBe('Проект контракта');

    $htmlRef = $htmlFetched->snapshot->documents[0];
    persistDocumentReferences($procurement, [new DocumentReference(
        procurement: $identity,
        externalId: $htmlRef->externalId,
        title: $htmlRef->title,
        url: $htmlRef->url,
        sourceKey: $htmlRef->sourceKey,
        kind: $htmlRef->kind,
    )]);
    expect(Document::query()->where('external_id', 'BBBBCCCCDDDDEEEEFFFF000011112222')->firstOrFail()->kind)
        ->toBe('Проект контракта');
});

test('AC-1/AC-2: отсутствующий docDescription в documents.html оставляет prc_documents.kind = null без падения', function (): void {
    $procurement = Procurement::factory()->create();
    $identity = new SourceIdentity(
        new PlatformCode($procurement->registry->platform->code),
        new SourceIdentifierType($procurement->source_identity_type),
        new SourceIdentifierValue($procurement->source_identity_value),
    );
    $html = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/documents.html'));
    $snapshot = app(DocumentsParser::class)->parse($html);
    expect($snapshot->documents)->not->toBeEmpty();

    $refs = [];
    foreach ($snapshot->documents as $doc) {
        expect($doc->kind)->toBeNull();
        $refs[] = new DocumentReference(
            procurement: $identity,
            externalId: (string) $doc->externalId,
            title: $doc->title,
            url: new SafeUrl((string) $doc->sourceUrl),
            sourceKey: new SourceDocumentKey($procurement->source_identity_value.':'.$doc->externalId, 1),
            kind: $doc->kind,
        );
    }
    persistDocumentReferences($procurement, $refs);

    expect(Document::query()->where('procurement_id', $procurement->id)->whereNotNull('kind')->count())->toBe(0)
        ->and(Document::query()->where('procurement_id', $procurement->id)->count())->toBe(count($refs));
});

test('AC-1: region_code сквозным образом пишется в prc_procurements.region_code и не стирается при повторном NULL', function (): void {
    $procurement = createEisProcurement('0338200009125000002', regionCode: null);
    $identity = new SourceIdentity(
        new PlatformCode($procurement->registry->platform->code),
        new SourceIdentifierType($procurement->source_identity_type),
        new SourceIdentifierValue($procurement->source_identity_value),
    );
    $procIdentity = new ProcurementIdentity($procurement->platform_id, $procurement->registry_id, $identity);

    // HTML CommonInfoParser
    $html = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/parties-january-2.html'));
    $common = app(CommonInfoParser::class)->parse($html)->commonInfo;
    expect($common->regionCode)->toBe('55');

    // XML EisXmlNoticeParser
    $xml = eisXmlMetadataNotice($procurement->source_identity_value);
    $parsedXml = (new EisXmlNoticeParser)->parse($xml, eisDetailRequestFor($procurement->source_identity_value)->identity);
    expect($parsedXml)->not->toBeNull()
        ->and($parsedXml['commonInfo']->regionCode)->toBe('02');

    // HeadSnapshot -> SnapshotFinalizer -> prc_procurements.region_code
    $finalizer = app(SnapshotFinalizer::class);
    $heads = app(HeadSnapshot::class);
    DB::transaction(function () use ($finalizer, $heads, $procurement, $identity, $procIdentity, $common): void {
        [$locked] = $finalizer->lockIdentities([$procIdentity]);
        $finalizer->persistLocked(
            $heads->make($procurement, $identity, regionCode: $common->regionCode),
            $locked,
            observedAt: Carbon::now(),
        );
    });
    expect($procurement->refresh()->region_code)->toBe('55');

    // Идемпотентность: повторный HeadSnapshot::make(..., regionCode: null) не затирает заполненный region_code.
    DB::transaction(function () use ($finalizer, $heads, $procurement, $identity, $procIdentity): void {
        [$locked] = $finalizer->lockIdentities([$procIdentity]);
        $finalizer->persistLocked(
            $heads->make($procurement->refresh(), $identity, regionCode: null),
            $locked,
            observedAt: Carbon::now()->addSecond(),
        );
    });
    expect($procurement->refresh()->region_code)->toBe('55');
});

test('AC-1/AC-2: валидированные inn/kpp/region_code пишутся в org_organizations, битый ИКЗ не фабрикует реквизиты, обогащение работает без ложного конфликта, разные записи не сливаются', function (): void {
    // 1. Валидный XML без явного <INN> извлекает inn/kpp/region_code из ИКЗ
    $validIdentity = eisDetailRequestFor('0338200009125000001')->identity;
    $parsedValid = (new EisXmlNoticeParser)->parse(eisXmlMetadataNotice(), $validIdentity);
    expect($parsedValid)->not->toBeNull();
    $customer = collect($parsedValid['parties'])->firstWhere('role', ProcurementPartyRole::Customer);
    expect($customer->organization->inn)->toBe('0253020551')
        ->and($customer->organization->kpp)->toBe('025301001')
        ->and($customer->organization->regionCode)->toBe('02');

    // 2. Невалидная контрольная сумма ИНН в ИКЗ и битый ИКЗ не фабрикуют реквизиты
    $badChecksumXml = str_replace('253025302055102530100100040014321244', '253025302055202530100100040014321244', eisXmlMetadataNotice());
    $parsedBad = (new EisXmlNoticeParser)->parse($badChecksumXml, $validIdentity);
    $badCustomer = collect($parsedBad['parties'])->firstWhere('role', ProcurementPartyRole::Customer);
    expect($badCustomer->organization->inn)->toBeNull()
        ->and($badCustomer->organization->kpp)->toBeNull()
        ->and($badCustomer->organization->regionCode)->toBeNull()
        ->and($parsedBad['commonInfo']->regionCode)->toBeNull();

    $brokenIkzXml = str_replace('253025302055102530100100040014321244', 'broken', eisXmlMetadataNotice());
    $parsedBroken = (new EisXmlNoticeParser)->parse($brokenIkzXml, $validIdentity);
    $brokenCustomer = collect($parsedBroken['parties'])->firstWhere('role', ProcurementPartyRole::Customer);
    expect($brokenCustomer->organization->inn)->toBeNull()
        ->and($brokenCustomer->organization->kpp)->toBeNull()
        ->and($brokenCustomer->organization->regionCode)->toBeNull()
        ->and($parsedBroken['commonInfo']->regionCode)->toBeNull();

    // 3. Обогащение существующей customer_code-only записи (inn=NULL) проходит чисто и пишет region_code
    $resolver = app(OrganizationResolver::class);
    $legacyOrg = $resolver->resolve(new OrganizationData(
        fullName: 'МКУ «Отдел строительства»',
        identifiers: [new OrganizationIdentifierData(EisDefinition::CODE, 'customer_code', '30253020551025301001')],
    ));
    expect($legacyOrg->inn)->toBeNull()
        ->and($legacyOrg->kpp)->toBeNull()
        ->and($legacyOrg->region_code)->toBeNull();

    $html = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/parties-january-1.html'));
    $htmlCustomer = collect(app(PartiesParser::class)->parse($html))->firstWhere('role', ProcurementPartyRole::Customer);
    $enriched = $resolver->resolve($htmlCustomer->organization);
    expect($enriched->id)->toBe($legacyOrg->id)
        ->and($enriched->inn)->toBe('0253020551')
        ->and($enriched->kpp)->toBe('025301001')
        ->and($enriched->region_code)->toBe('02');

    // Повторный resolve с пустым region_code не стирает заполненный region_code.
    $reResolved = $resolver->resolve(new OrganizationData(
        fullName: 'МКУ «Отдел строительства»',
        inn: '0253020551',
        kpp: '025301001',
        regionCode: null,
        identifiers: [new OrganizationIdentifierData(EisDefinition::CODE, 'customer_code', '30253020551025301001')],
    ));
    expect($reResolved->id)->toBe($legacyOrg->id)
        ->and($reResolved->region_code)->toBe('02');

    // 4. Негатив: две реально разные существующие записи (одна по organization_code, другая по (inn, kpp)) -> явный отказ слияния
    $byOrgCode = $resolver->resolve(new OrganizationData(
        fullName: 'Организация А',
        identifiers: [new OrganizationIdentifierData(EisDefinition::CODE, 'organization_code', '09999999999')],
    ));
    $byTaxId = $resolver->resolve(new OrganizationData(
        fullName: 'Организация Б',
        inn: '5509007093',
        kpp: '550901001',
        regionCode: '55',
    ));
    expect($byOrgCode->id)->not->toBe($byTaxId->id);

    expect(fn () => $resolver->resolve(new OrganizationData(
        fullName: 'Конфликт',
        inn: '5509007093',
        kpp: '550901001',
        identifiers: [new OrganizationIdentifierData(EisDefinition::CODE, 'organization_code', '09999999999')],
    )))->toThrow(RuntimeException::class, 'автоматическое слияние запрещено');

    // 5. Итого в org_organizations нет дублей для 0253020551/025301001
    expect(Organization::query()->where('inn', '0253020551')->where('kpp', '025301001')->count())->toBe(1);
});

test('AC-2: DetailValueCodec обратно совместим со старыми снимками без kind и regionCode', function (): void {
    $codec = new DetailValueCodec;
    $identity = eisDetailRequestFor('0338200009125000001')->identity;

    // DocumentReference
    $ref = new DocumentReference(
        procurement: $identity,
        externalId: 'doc-1',
        title: 'Смета.xlsx',
        url: new SafeUrl('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=doc-1'),
        sourceKey: new SourceDocumentKey('key-1', 1),
        kind: 'Обоснование НМЦК',
    );
    $encodedRef = $codec->encode($ref);
    expect($codec->decode($encodedRef))->toEqual($ref);
    $legacyRef = new DocumentReference(
        procurement: $identity,
        externalId: 'doc-1',
        title: 'Смета.xlsx',
        url: new SafeUrl('https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=doc-1'),
        sourceKey: new SourceDocumentKey('key-1', 1),
    );
    $legacyRefPayload = json_decode($codec->encode($legacyRef), true, 32, JSON_THROW_ON_ERROR);
    expect($legacyRefPayload['value'])->not->toHaveKey('kind');
    expect($codec->decode(json_encode($legacyRefPayload, JSON_THROW_ON_ERROR)))->toEqual($legacyRef);

    // OrganizationData
    $org = new OrganizationData(fullName: 'ООО Тест', inn: '4806000980', kpp: '480601001', regionCode: '48');
    expect($codec->decode($codec->encode($org)))->toEqual($org);
    $legacyOrg = new OrganizationData(fullName: 'ООО Тест', inn: '4806000980', kpp: '480601001');
    $legacyOrgPayload = json_decode($codec->encode($legacyOrg), true, 32, JSON_THROW_ON_ERROR);
    expect($legacyOrgPayload['value'])->not->toHaveKey('regionCode');
    expect($codec->decode(json_encode($legacyOrgPayload, JSON_THROW_ON_ERROR)))->toEqual($legacyOrg);

    // ProcurementSnapshot
    $part = new SnapshotPart('attributes', Completeness::Complete, true, ContentHash::of('ok'), new DateTimeImmutable('2026-12-21T00:00:00+00:00'));
    $snapshot = new ProcurementSnapshot($identity, 'Ремонт', 'Подача заявок', [], [], [], [$ref], [$part], regionCode: '48');
    expect($codec->decode($codec->encode($snapshot)))->toEqual($snapshot);
    $legacySnapshot = new ProcurementSnapshot($identity, 'Ремонт', 'Подача заявок', [], [], [], [$legacyRef], [$part]);
    $legacySnapshotPayload = json_decode($codec->encode($legacySnapshot), true, 32, JSON_THROW_ON_ERROR);
    expect($legacySnapshotPayload['value'])->not->toHaveKey('regionCode');
    expect($codec->decode(json_encode($legacySnapshotPayload, JSON_THROW_ON_ERROR)))->toEqual($legacySnapshot);
});

test('AC-2: конкурентный OrganizationResolver сериализует (inn, kpp) через pg_advisory_xact_lock без 23505', function (): void {
    $advisoryLocks = [];
    DB::listen(static function ($query) use (&$advisoryLocks): void {
        if (str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $advisoryLocks[] = $query->bindings;
        }
    });

    $resolver = app(OrganizationResolver::class);
    $data = new OrganizationData(
        fullName: 'МБОУ «Школа № 2»',
        inn: '7431004348',
        kpp: '745501001',
        regionCode: '74',
        identifiers: [new OrganizationIdentifierData(EisDefinition::CODE, 'customer_code', '37431004348745501001')],
    );

    $first = $resolver->resolve($data);
    $second = $resolver->resolve($data);

    expect($first->id)->toBe($second->id)
        ->and($advisoryLocks)->toContain(['org_organizations.inn', '7431004348'])
        ->and(Organization::query()->where('inn', '7431004348')->where('kpp', '745501001')->count())->toBe(1);
});

test('XML совместной закупки не присваивает ИКЗ и регион первого заказчика остальным', function (): void {
    $xml = str_replace('</customerRequirementsInfo>', <<<'XML'
        <customerRequirementInfo>
          <customer><regNum>03382000093</regNum><fullName>Второй заказчик</fullName></customer>
        </customerRequirementInfo>
        </customerRequirementsInfo>
        XML, eisXmlMetadataNotice());
    $parsed = (new EisXmlNoticeParser)->parse($xml, eisDetailRequestFor('0338200009125000001')->identity);
    expect($parsed)->not->toBeNull()
        ->and($parsed['partiesComplete'])->toBeTrue()
        ->and($parsed['commonInfo']->regionCode)->toBeNull()
        ->and($parsed['commonInfo']->extension->ikzCustomerCode)->toBeNull()
        ->and($parsed['parties'][0]->organization->inn)->toBe('0253020551')
        ->and($parsed['parties'][1]->organization->inn)->toBeNull()
        ->and($parsed['parties'][1]->organization->kpp)->toBeNull()
        ->and($parsed['parties'][1]->organization->identifiers)->toHaveCount(1);
});

test('противоречие ИКЗ и явных реквизитов не позволяет принять стороны как полные', function (string $tax): void {
    $xml = str_replace('<customer>', '<customer>'.$tax, eisXmlMetadataNotice());
    $parsed = (new EisXmlNoticeParser)->parse($xml, eisDetailRequestFor('0338200009125000001')->identity);
    expect($parsed)->not->toBeNull()
        ->and($parsed['partiesComplete'])->toBeFalse()
        ->and($parsed['partiesStats']['conflicting'])->toBe(1)
        ->and($parsed['parties'])->toHaveCount(1)
        ->and($parsed['parties'][0]->role)->toBe(ProcurementPartyRole::Placer);
})->with(['<INN>7707083893</INN>', '<KPP>770701001</KPP>']);

test('реальный XML связывает организацию по regNum и consRegistryNum', function (): void {
    $xml = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/field-audit/fz44-single/viewXml.xml'));
    assert(is_string($xml));
    $parsed = (new EisXmlNoticeParser)->parse($xml, eisDetailRequestFor('0338200008726000058')->identity);
    expect($parsed)->not->toBeNull()
        ->and($parsed['partiesComplete'])->toBeTrue();
    $customer = $parsed['parties'][0]->organization;
    expect(array_column($customer->identifiers, 'value', 'type'))->toMatchArray([
        'organization_code' => '03382000087',
        'cons_registry_num' => '30200118',
    ]);
});

test('HTML хранит общий ИКЗ только при совпадении значений всех блоков', function (): void {
    $section = '<section class="blockInfo__section"><span class="section__title">Идентификационный код закупки (ИКЗ)</span>'
        .'<span class="section__info">253025302055102530100100040014321244</span></section>';
    $parser = app(CommonInfoParser::class);
    $same = $parser->parse('<html><body>'.$section.$section.'</body></html>')->commonInfo;
    $joint = $parser->parse('<html><body>'.$section.str_replace('253025302055102530100100040014321244', '262410112488141010100100880644211244', $section).'</body></html>')->commonInfo;
    expect($same->extension->ikz)->toBe('253025302055102530100100040014321244')
        ->and($joint->extension->ikz)->toBeNull()
        ->and($joint->regionCode)->toBeNull();
});
