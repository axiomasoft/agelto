<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateItemRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateResourceRecord;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateSummaryService;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Resource as EstimateResourceModel;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\MixedOfferSectionExtractor;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReviewBuilder;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Analyzers\TechSpec\Validation\TechSpecProposalValidator;
use App\Services\Procurement\Intelligence\Demand\DemandLedgerBuilder;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

use function Pest\Laravel\actingAs;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

function mixedOfferDocumentText(): string
{
    return "[page:1]\n"
        ."Локальный сметный расчёт № 01-01 на поставку и монтаж насосного оборудования.\n"
        ."Итого по смете: 150 000,00 руб.\n\n"
        ."[page:2]\n"
        ."Скриншот Ozon — карточка товара (пример аналога)\n"
        .'Насос циркуляционный Grundfos UPS 25-60, арт. 149283741, цена 18 450 ₽ за 1 шт., упаковка 1 шт. '
        ."Контакт: Иванов Иван Иванович, тел. +7 (916) 111-22-33, data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=\n\n"
        ."[page:3]\n"
        ."Скриншот Wildberries — карточка товара\n"
        ."Клапан обратный фланцевый Danfoss 402, артикул WB: 987654321, цена 6 200 руб. за 1 шт., упаковка 2 шт.\n\n"
        ."[page:4]\n"
        ."Конъюнктурный анализ цен (КАЦ) — Коммерческое предложение № 45 от ООО «ТеплоСнаб»\n"
        ."Поз. | Наименование | Артикул | Кол-во | Ед. | Цена\n"
        ."1 | Задвижка стальная DN100 Wilo V100 | арт. ZS-100 | 3 | шт | 12 500,50 руб.\n\n"
        ."[page:5]\n"
        ."Прайс-лист поставщика на запорную арматуру\n"
        ."1 | Манометр технический Rosma ТМ-510 | арт. RM-510 | 5 | шт | 1 890 ₽\n";
}

function mixedOfferBuildManifest(int $procurementId, int $documentVersionId, int $representationId, string $text, int $pageCount = 5): FragmentManifest
{
    $pages = [];
    for ($p = 1; $p <= $pageCount; $p++) {
        $pages[] = ['page' => $p, 'status' => 'native_text'];
    }

    return FragmentManifest::build(
        subject: SubjectRef::procurement($procurementId),
        documentVersionId: $documentVersionId,
        representationId: $representationId,
        text: $text,
        expectedContentHash: hash('sha256', $text),
        coverageManifest: [
            'unit' => 'page',
            'source_units' => $pageCount,
            'complete' => true,
            'pages' => $pages,
        ],
    );
}

test('AC-1 & AC-2: смешанный файл извлекает kac (role=6), marketplace_offer (role=7, все 4 канала) рядом с estimate_ref (role=8), строго DemandKind::OfferExample, и не меняет ProcurementEstimateSummaryService побитово', function (): void {
    $analyst = DB::transaction(static function (): User {
        $user = User::factory()->create();
        $user->assignRole(AnalystRole::class);

        return $user;
    });
    actingAs($analyst);

    $procurement = Procurement::factory()->create([
        'published_at' => '2026-12-15 10:00:00',
        'currency' => 'RUB',
        'initial_price' => '200000.00',
    ]);

    // Смешанный документ: содержит ЛСР (уже разобранную EstimateAnalyzer в prc_estimates)
    // + скриншоты Ozon/Wildberries + КАЦ/КП + прайс-лист на последующих страницах.
    $mixedDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-01-01-и-КАЦ-Ozon-WB.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $mixedVer = DocumentVersion::factory()->for($mixedDoc)->create();
    $mixedDoc->forceFill(['current_version_id' => $mixedVer->id])->save();

    $lsrEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $mixedVer->id,
        'estimate_number' => '01-01',
        'total_amount' => '150000.00',
        'currency' => 'RUB',
        'rows_extracted' => 1,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);
    $lsrItem = Item::factory()->for($lsrEst)->create([
        'row_index' => 1,
        'code' => 'ФЕР07-01',
        'name' => 'Монтаж насосного агрегата',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '2',
        'total_price_curr' => '150000.00',
    ]);
    EstimateResourceModel::factory()->for($lsrItem)->create([
        'resource_type' => ResourceType::Equipment,
        'is_deductible' => false,
        'code' => 'ОБ-10',
        'name' => 'Насос центробежный по ЛСР',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '2',
    ]);

    // Фиксируем baseline ProcurementEstimateSummaryService ДО публикации секций kac/marketplace_offer.
    $summaryService = app(ProcurementEstimateSummaryService::class);
    $baselineSummary = $summaryService->summarize($procurement);
    $baselineSummaryJson = CanonicalJson::encode($baselineSummary);
    expect($baselineSummary['canonical_total'])->toBe('150000.00')
        ->and($baselineSummary['included_count'])->toBe(1);

    // Извлекаем секции смешанного файла (без затрагивания EstimateAnalyzer!).
    $extractor = new MixedOfferSectionExtractor;
    $manifest = mixedOfferBuildManifest($procurement->id, $mixedVer->id, 9101, mixedOfferDocumentText());
    $built = $extractor->buildMixedDocumentEnvelope(
        manifest: $manifest,
        linkedEstimateId: $lsrEst->id,
        promptVersion: 'deterministic:mixed_offer@1',
        sourceObservedAt: '2026-12-15T10:05:00Z',
    );

    expect($built)->not->toBeNull()
        ->and($built['pii_state'])->toBe(PiiStateCode::Redacted);

    /** @var DocumentExtractionEnvelope $envelope */
    $envelope = $built['envelope'];

    // Проверяем состав секций: estimate_ref (8) + kac vendor_kp (6,3) + kac price_list (6,4)
    // + marketplace_offer ozon (7,1) + marketplace_offer wildberries (7,2).
    $sectionsByKey = [];
    foreach ($envelope->sections as $section) {
        $key = $section['role'].':'.($section['source_channel'] ?? 'none');
        $sectionsByKey[$key] = $section;
    }

    expect(array_keys($sectionsByKey))->toEqualCanonicalizing([
        'estimate_ref:none',
        'kac:vendor_kp',
        'kac:price_list',
        'marketplace_offer:ozon',
        'marketplace_offer:wildberries',
    ]);

    // estimate_ref — строго ref_only, ссылается на prc_estimates.id, payload=null.
    expect($sectionsByKey['estimate_ref:none']['status'])->toBe(SectionStatusCode::RefOnly->key())
        ->and($sectionsByKey['estimate_ref:none']['estimate_id'])->toBe($lsrEst->id)
        ->and($sectionsByKey['estimate_ref:none']['payload'])->toBeNull();

    // Ozon: марка/артикул/цена/упаковка, роль строго example/offer, ПДн очищены, base64-изображение вырезано!
    $ozonItem = $sectionsByKey['marketplace_offer:ozon']['payload']['items'][0];
    expect($ozonItem['source_channel'])->toBe('ozon')
        ->and($ozonItem['role'])->toBe('example')
        ->and($ozonItem['demand_kind'])->toBe(DemandKind::OfferExample->value)
        ->and($ozonItem['article'])->toBe('149283741')
        ->and($ozonItem['price'])->toBe('18450')
        ->and($ozonItem['currency'])->toBe('RUB')
        ->and($ozonItem['unit_raw'])->toBe('шт')
        ->and($ozonItem['packaging'])->toContain('упаковка 1 шт')
        ->and($ozonItem['image_republished'])->toBeFalse()
        ->and($ozonItem['evidence'][0]['quote'])->not->toContain('data:image/')
        ->and($ozonItem['evidence'][0]['quote'])->not->toContain('111-22-33');

    // Wildberries: channel=wildberries, role=offer.
    $wbItem = $sectionsByKey['marketplace_offer:wildberries']['payload']['items'][0];
    expect($wbItem['source_channel'])->toBe('wildberries')
        ->and($wbItem['role'])->toBe('offer')
        ->and($wbItem['demand_kind'])->toBe(DemandKind::OfferExample->value)
        ->and($wbItem['article'])->toBe('987654321')
        ->and($wbItem['price'])->toBe('6200')
        ->and($wbItem['image_republished'])->toBeFalse();

    // КАЦ / КП (vendor_kp) и Прайс-лист (price_list).
    $kpItem = $sectionsByKey['kac:vendor_kp']['payload']['items'][0];
    expect($kpItem['source_channel'])->toBe('vendor_kp')
        ->and($kpItem['role'])->toBe('offer')
        ->and($kpItem['article'])->toBe('ZS-100')
        ->and($kpItem['price'])->toBe('12500.50');

    $priceListItem = $sectionsByKey['kac:price_list']['payload']['items'][0];
    expect($priceListItem['source_channel'])->toBe('price_list')
        ->and($priceListItem['role'])->toBe('offer')
        ->and($priceListItem['article'])->toBe('RM-510')
        ->and($priceListItem['price'])->toBe('1890');

    // Сохраняем и активируем синтез в реальной БД agelto_intel.
    $synthRepo = new IntelSynthesisRepository;
    $runId = ProcessUuid::derived('05.2c:mixed-offer-run:1');
    $epochMonth = '2026-12-01';

    $candidate = $synthRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $mixedDoc->id,
        documentVersionId: $mixedVer->id,
        contentSha256: new ContentHash($manifest->contentHash),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('recipe:mixed-offer:v1'),
        envelope: $envelope,
        piiState: $built['pii_state'],
        redactorVersion: $built['redactor_version'],
        step: AnalysisStep::Extraction,
    );
    $activated = $synthRepo->activateSynthesis($epochMonth, $mixedVer->id, $runId, new ContentHash($candidate['payload']->sha256));
    expect($activated['is_active'])->toBeTrue();

    // Проверяем реальные строки в agelto_intel.intel_document_sections (section_role_id=6,7,8 и source_channel_id=1..4).
    $dbSections = DB::connection('intel')
        ->table('intel_document_sections')
        ->where('epoch_month', $epochMonth)
        ->where('synthesis_id', $candidate['synthesis_id']->value)
        ->orderBy('section_role_id')
        ->orderBy('source_channel_id')
        ->get();

    expect($dbSections)->toHaveCount(5);

    $roleChannelPairs = $dbSections->map(static fn (object $row): array => [
        'role_id' => (int) $row->section_role_id,
        'channel_id' => $row->source_channel_id !== null ? (int) $row->source_channel_id : null,
        'estimate_id' => $row->estimate_id !== null ? (int) $row->estimate_id : null,
        'status_id' => (int) $row->status_id,
    ])->all();

    expect($roleChannelPairs)->toBe([
        ['role_id' => SectionRoleCode::Kac->value, 'channel_id' => SourceChannelCode::VendorKp->value, 'estimate_id' => null, 'status_id' => SectionStatusCode::Accepted->value],
        ['role_id' => SectionRoleCode::Kac->value, 'channel_id' => SourceChannelCode::PriceList->value, 'estimate_id' => null, 'status_id' => SectionStatusCode::Accepted->value],
        ['role_id' => SectionRoleCode::MarketplaceOffer->value, 'channel_id' => SourceChannelCode::Ozon->value, 'estimate_id' => null, 'status_id' => SectionStatusCode::Accepted->value],
        ['role_id' => SectionRoleCode::MarketplaceOffer->value, 'channel_id' => SourceChannelCode::Wildberries->value, 'estimate_id' => null, 'status_id' => SectionStatusCode::Accepted->value],
        ['role_id' => SectionRoleCode::EstimateRef->value, 'channel_id' => null, 'estimate_id' => $lsrEst->id, 'status_id' => SectionStatusCode::RefOnly->value],
    ]);

    // AC-2 (побитовая инвариантность ProcurementEstimateSummaryService): итог после публикации идентичен baseline!
    $afterSummary = $summaryService->summarize($procurement);
    expect(CanonicalJson::encode($afterSummary))->toBe($baselineSummaryJson)
        ->and($afterSummary['canonical_total'])->toBe('150000.00');

    // DemandLedgerBuilder: читает kac + marketplace_offer из IntelSynthesisRepository строго как OfferExample,
    // не искажая supply (строго 2 шт. из ЛСР) и lsrMoneyTotalsByCurrency (строго 150000.00 RUB)!
    $ledger = (new DemandLedgerBuilder)->buildForProcurement($procurement->id);

    expect($ledger->lsrMoneyTotalsByCurrency)->toBe(['RUB' => '150000.00'])
        ->and($ledger->supplyQuantityTotalsByDimension)->toHaveKeys(['count:pcs'])
        ->and($ledger->supplyQuantityTotalsByDimension['count:pcs']->totalValueSi)->toBe('2');

    $intelOfferLines = array_values(array_filter(
        $ledger->lines,
        static fn ($line): bool => in_array($line->sourceOrigin, [
            DemandLedgerBuilder::SOURCE_ORIGIN_KAC_OFFER,
            DemandLedgerBuilder::SOURCE_ORIGIN_MARKETPLACE_OFFER,
        ], true),
    ));

    expect($intelOfferLines)->toHaveCount(4);
    $channelsSeen = [];
    foreach ($intelOfferLines as $offerLine) {
        expect($offerLine->demandKind)->toBe(DemandKind::OfferExample)
            ->and($offerLine->demandSubkind)->toBe(DemandSubkind::OfferExample)
            ->and($offerLine->estimateLevel)->toBe(EstimateLevel::OfferExample)
            ->and($offerLine->includedInSupplyTotals)->toBeFalse()
            ->and($offerLine->includedInMoneyTotals)->toBeFalse()
            ->and($offerLine->bucket)->not->toBe(DemandSheetBucket::Confirmed)
            ->and($offerLine->evidenceRefs)->toContain('estimate_ref:'.$lsrEst->id);

        if ($offerLine->workTypeTitle !== null) {
            $channelsSeen[] = $offerLine->workTypeTitle;
        }
    }

    expect($channelsSeen)->toEqualCanonicalizing(['ozon', 'wildberries', 'vendor_kp', 'price_list']);
});

test('Негатив: попытка протолкнуть marketplace_offer, kac или MarketAnalysis/CommercialProposal в demand_kind = supply / role = required отклоняется жёстким инвариантом', function (): void {
    $validator = new DocumentExtractionSchemaValidator;
    $extractor = new MixedOfferSectionExtractor;

    $baseLocator = [
        'document_version_id' => 101,
        'representation_id' => 201,
        'navigation_type' => 'original_page',
        'page' => 2,
        'block_index' => 2,
        'char_start' => 10,
        'char_end' => 60,
    ];

    // 1. Попытка протолкнуть marketplace_offer с role="required" -> отклоняется валидатором и assertOfferSectionAllowed.
    $badRoleSection = [
        'role' => SectionRoleCode::MarketplaceOffer->key(),
        'fragment_span' => ['representation_id' => 201, 'fragment_ids' => ['p2-1']],
        'schema' => MixedOfferSectionExtractor::MARKETPLACE_OFFER_SECTION_SCHEMA,
        'status' => SectionStatusCode::Accepted->key(),
        'null_reason' => null,
        'source_channel' => SourceChannelCode::Ozon->key(),
        'span_hash' => ContentHash::of('bad-role-ozon')->hex,
        'payload' => [
            'schema' => MixedOfferSectionExtractor::MARKETPLACE_OFFER_SECTION_SCHEMA,
            'source_channel' => 'ozon',
            'image_republished' => false,
            'items' => [
                [
                    'id' => 'mo_1',
                    'name' => 'Насос Ozon',
                    'role' => 'required',
                    'demand_kind' => 'offer_example',
                    'quantity' => '10',
                    'unit_raw' => 'шт',
                    'evidence' => [
                        ['fragment_id' => 'p2-1', 'quote' => 'Насос Ozon 10 шт', 'locator' => $baseLocator],
                    ],
                ],
            ],
        ],
    ];
    expect($validator->validateOfferSection($badRoleSection)->valid)->toBeFalse();
    expect(static fn () => $extractor->assertOfferSectionAllowed($badRoleSection))->toThrow(DomainException::class);

    // 2. Попытка протолкнуть kac с demand_kind="supply" -> отклоняется валидатором и assertOfferSectionAllowed.
    $badDemandKindSection = [
        'role' => SectionRoleCode::Kac->key(),
        'fragment_span' => ['representation_id' => 201, 'fragment_ids' => ['p3-1']],
        'schema' => MixedOfferSectionExtractor::KAC_SECTION_SCHEMA,
        'status' => SectionStatusCode::Accepted->key(),
        'null_reason' => null,
        'source_channel' => SourceChannelCode::VendorKp->key(),
        'span_hash' => ContentHash::of('bad-demand-kind-kac')->hex,
        'payload' => [
            'schema' => MixedOfferSectionExtractor::KAC_SECTION_SCHEMA,
            'source_channel' => 'vendor_kp',
            'image_republished' => false,
            'items' => [
                [
                    'id' => 'kac_1',
                    'name' => 'Задвижка из КП',
                    'role' => 'offer',
                    'demand_kind' => 'supply',
                    'quantity' => '5',
                    'unit_raw' => 'шт',
                    'evidence' => [
                        ['fragment_id' => 'p3-1', 'quote' => 'Задвижка из КП 5 шт', 'locator' => $baseLocator],
                    ],
                ],
            ],
        ],
    ];
    expect($validator->validateOfferSection($badDemandKindSection)->valid)->toBeFalse();
    expect(static fn () => $extractor->assertOfferSectionAllowed($badDemandKindSection))->toThrow(DomainException::class);

    // 3. Попытка републикации исходного изображения в marketplace_offer (ст. 1259 ГК РФ) -> отклоняется.
    $imageRepublishSection = $badDemandKindSection;
    $imageRepublishSection['role'] = SectionRoleCode::MarketplaceOffer->key();
    $imageRepublishSection['schema'] = MixedOfferSectionExtractor::MARKETPLACE_OFFER_SECTION_SCHEMA;
    $imageRepublishSection['source_channel'] = SourceChannelCode::Wildberries->key();
    $imageRepublishSection['payload']['items'][0]['demand_kind'] = 'offer_example';
    $imageRepublishSection['payload']['items'][0]['image_base64'] = 'iVBORw0KGgoAAAANSUhEUg==';
    expect($validator->validateOfferSection($imageRepublishSection)->valid)->toBeFalse();

    // 4. Жёсткий инвариант DemandLedgerBuilder::assertOfferExampleDemandKind для всех 4 источников оферт.
    foreach ([
        SectionRoleCode::Kac,
        SectionRoleCode::MarketplaceOffer,
        EstimateType::MarketAnalysis,
        EstimateType::CommercialProposal,
    ] as $offerSource) {
        expect(DemandLedgerBuilder::assertOfferExampleDemandKind($offerSource, DemandKind::OfferExample))
            ->toBe(DemandKind::OfferExample);

        expect(static fn () => DemandLedgerBuilder::assertOfferExampleDemandKind($offerSource, DemandKind::Supply))
            ->toThrow(DomainException::class);
    }

    // 5. DemandLedgerBuilder: даже если в buildFromRecords переданы подмененные kac/marketplace_offer
    //    ИЛИ EstimateType::MarketAnalysis / CommercialProposal с флагами confirmed_supply=true и is_supply=true
    //    и даже с ошибочным EstimateLevel::Local — ни одна строка НЕ становится Supply и НЕ попадает в supply/ЛСР итоги!
    $kacRecord = new DemandEstimateRecord(
        id: 501,
        procurementId: 77,
        documentId: 11,
        documentVersionId: 101,
        documentTitle: 'КАЦ.gge',
        documentExtension: 'gge',
        estimateNumber: 'КАЦ-01',
        title: 'КАЦ-01',
        totalAmount: '99999.00',
        currency: 'RUB',
        validationStatus: EstimateValidationStatus::Valid->value,
        duplicateOfEstimateId: null,
        estimateLevel: EstimateLevel::Local, // Намеренная подмена уровня — паспорт содержит MarketAnalysis!
        sourceFormat: EstimateSourceFormat::GgeXml,
        representationKind: 'structured_xml',
        ocrPageRatio: null,
        analysisTrack: 'native',
        rowsExtracted: 1,
        passport: [
            'type' => EstimateType::MarketAnalysis->value,
            'form_variant' => EstimateFormVariant::MarketAnalysis402->value,
        ],
        items: [
            new DemandEstimateItemRecord(
                id: 1,
                estimateId: 501,
                sectionId: null,
                sectionTitle: null,
                workTypeId: null,
                workTypeTitle: null,
                rowIndex: 1,
                sourcePositionNumber: '1',
                code: 'ОБ-100',
                name: 'Насос из КАЦ',
                unit: 'шт',
                unitBase: 'шт',
                unitMultiplier: '1',
                quantity: '25',
                unitPriceBase: null,
                unitPriceCurr: '4000.00',
                totalPriceBase: null,
                totalPriceCurr: '100000.00',
                attributes: ['confirmed_supply' => true, 'is_supply' => true],
                resources: [
                    new DemandEstimateResourceRecord(
                        id: 10,
                        itemId: 1,
                        resourceType: ResourceType::Equipment,
                        isDeductible: false,
                        code: 'ОБ-100',
                        name: 'Насос из КАЦ ресурс',
                        unit: 'шт',
                        unitBase: 'шт',
                        unitMultiplier: '1',
                        quantity: '25',
                        priceBase: null,
                        priceCurr: '4000.00',
                        transportCost: null,
                        zsrCost: null,
                        analysisProvenance: ['confirmed_supply' => true],
                    ),
                ],
            ),
        ],
    );

    $kpRecord = new DemandEstimateRecord(
        id: 502,
        procurementId: 77,
        documentId: 12,
        documentVersionId: 102,
        documentTitle: 'КП.xlsx',
        documentExtension: 'xlsx',
        estimateNumber: 'КП-01',
        title: 'КП-01',
        totalAmount: '88888.00',
        currency: 'RUB',
        validationStatus: EstimateValidationStatus::Valid->value,
        duplicateOfEstimateId: null,
        estimateLevel: EstimateLevel::OfferExample,
        sourceFormat: EstimateSourceFormat::Xlsx,
        representationKind: 'text_grid',
        ocrPageRatio: null,
        analysisTrack: 'hybrid',
        rowsExtracted: 1,
        passport: ['type' => EstimateType::CommercialProposal->value],
        items: [
            new DemandEstimateItemRecord(
                id: 2,
                estimateId: 502,
                sectionId: null,
                sectionTitle: null,
                workTypeId: null,
                workTypeTitle: null,
                rowIndex: 1,
                sourcePositionNumber: '1',
                code: 'МАТ-200',
                name: 'Труба из КП',
                unit: 'м',
                unitBase: 'м',
                unitMultiplier: '1',
                quantity: '100',
                unitPriceBase: null,
                unitPriceCurr: '888.88',
                totalPriceBase: null,
                totalPriceCurr: '88888.00',
                attributes: ['confirmed_supply' => true, 'is_supply' => true],
            ),
        ],
    );

    $ledger = (new DemandLedgerBuilder)->buildFromRecords(
        procurementId: 77,
        records: [$kacRecord, $kpRecord],
        offerSources: [
            [
                'synthesis_id' => ProcessUuid::derived('tampered:ozon')->value,
                'document_id' => 13,
                'document_version_id' => 103,
                'document_title' => 'tampered-ozon.pdf',
                'document_extension' => 'pdf',
                'section_role' => SectionRoleCode::MarketplaceOffer,
                'source_channel' => SourceChannelCode::Ozon,
                'linked_estimate_id' => null,
                'span_hash' => $badRoleSection['span_hash'],
                'section' => $badRoleSection,
            ],
            [
                'synthesis_id' => ProcessUuid::derived('tampered:kac')->value,
                'document_id' => 14,
                'document_version_id' => 104,
                'document_title' => 'tampered-kac.pdf',
                'document_extension' => 'pdf',
                'section_role' => SectionRoleCode::Kac,
                'source_channel' => SourceChannelCode::VendorKp,
                'linked_estimate_id' => null,
                'span_hash' => $badDemandKindSection['span_hash'],
                'section' => $badDemandKindSection,
            ],
        ],
    );

    expect($ledger->lsrMoneyTotalsByCurrency)->toBe([])
        ->and($ledger->supplyQuantityTotalsByDimension)->toBe([])
        ->and($ledger->linesInBucket(DemandSheetBucket::Confirmed))->toBe([]);

    // Все строки КАЦ/КП — строго OfferExample; подмененные секции с role=required/demand_kind=supply отброшены!
    expect($ledger->lines)->toHaveCount(3);
    foreach ($ledger->lines as $line) {
        expect($line->demandKind)->toBe(DemandKind::OfferExample)
            ->and($line->demandSubkind)->toBe(DemandSubkind::OfferExample)
            ->and($line->includedInSupplyTotals)->toBeFalse()
            ->and($line->includedInMoneyTotals)->toBeFalse();
    }
});

test('Конкурентность и идемпотентность: повторная публикация смешанного документа детерминирована и не плодит дубли в intel_document_sections по UNIQUE(epoch_month, synthesis_id, section_role_id, section_schema, span_hash)', function (): void {
    $procurement = Procurement::factory()->create([
        'published_at' => '2026-12-18 09:00:00',
        'currency' => 'RUB',
    ]);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Смешанный-файл-идемпотентность.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create();
    $doc->forceFill(['current_version_id' => $ver->id])->save();

    $estimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'estimate_number' => '02-01',
        'total_amount' => '42000.00',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);

    $extractor = new MixedOfferSectionExtractor;
    $manifest = mixedOfferBuildManifest($procurement->id, $ver->id, 9201, mixedOfferDocumentText());

    $first = $extractor->buildMixedDocumentEnvelope(
        manifest: $manifest,
        linkedEstimateId: $estimate->id,
        promptVersion: 'deterministic:mixed_offer@1',
        sourceObservedAt: '2026-12-18T09:10:00Z',
    );
    $second = $extractor->buildMixedDocumentEnvelope(
        manifest: $manifest,
        linkedEstimateId: $estimate->id,
        promptVersion: 'deterministic:mixed_offer@1',
        sourceObservedAt: '2026-12-18T09:10:00Z',
    );

    expect($first)->not->toBeNull()
        ->and($second)->not->toBeNull()
        ->and($first['envelope']->toJson())->toBe($second['envelope']->toJson())
        ->and($first['envelope']->sha256()->hex)->toBe($second['envelope']->sha256()->hex);

    $synthRepo = new IntelSynthesisRepository;
    $runId = ProcessUuid::derived('05.2c:idempotent-run:1');
    $epochMonth = '2026-12-01';

    $c1 = $synthRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $doc->id,
        documentVersionId: $ver->id,
        contentSha256: new ContentHash($manifest->contentHash),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('recipe:mixed-offer:idempotent'),
        envelope: $first['envelope'],
        piiState: $first['pii_state'],
        redactorVersion: $first['redactor_version'],
    );
    $c2 = $synthRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $doc->id,
        documentVersionId: $ver->id,
        contentSha256: new ContentHash($manifest->contentHash),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('recipe:mixed-offer:idempotent'),
        envelope: $second['envelope'],
        piiState: $second['pii_state'],
        redactorVersion: $second['redactor_version'],
    );

    expect($c2['synthesis_id']->value)->toBe($c1['synthesis_id']->value);

    $a1 = $synthRepo->activateSynthesis($epochMonth, $ver->id, $runId, new ContentHash($c1['payload']->sha256));
    $a2 = $synthRepo->activateSynthesis($epochMonth, $ver->id, $runId, new ContentHash($c1['payload']->sha256));

    expect($a1['already_active'])->toBeFalse()
        ->and($a2['already_active'])->toBeTrue();

    // Повторный upsert после активации с тем же payload тоже идемпотентен и не плодит секций.
    $c3 = $synthRepo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $doc->id,
        documentVersionId: $ver->id,
        contentSha256: new ContentHash($manifest->contentHash),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('recipe:mixed-offer:idempotent'),
        envelope: $second['envelope'],
        piiState: $second['pii_state'],
        redactorVersion: $second['redactor_version'],
    );
    expect($c3['is_active'])->toBeTrue();

    $sectionCount = DB::connection('intel')
        ->table('intel_document_sections')
        ->where('epoch_month', $epochMonth)
        ->where('synthesis_id', $c1['synthesis_id']->value)
        ->count();
    expect($sectionCount)->toBe(5);
});

test('Интеграция с TechSpecProposalValidator: оферты из ТЗ (role=offer/example) обогащают секции kac/marketplace_offer без попадания в required', function (): void {
    $text = "[page:1]\n"
        ."Техническое задание на поставку шкафа управления.\n\n"
        ."Подрядчик поставляет 1 шкаф управления ШУ-1.\n\n"
        ."[page:2]\n"
        ."Скриншот Ozon — пример аналога шкафа\n\n"
        ."Шкаф управления ШУ-1 ABB, арт. 555666777, цена 24 000 ₽ за 1 шт., для примера.\n";

    $manifest = mixedOfferBuildManifest(42, 301, 9301, $text, 2);

    $proposalJson = CanonicalJson::encode([
        'schema' => 'tech-spec-proposal/2',
        'claims' => [
            [
                'id' => 'c1',
                'value_kind' => 'quantity',
                'item' => 'shu_1',
                'name' => 'шкаф управления ШУ-1',
                'role' => 'required',
                'actor' => 'contractor',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => '1',
                'unit_raw' => 'шт',
                'evidence' => [
                    ['fragment_id' => 'p1-2', 'quote' => 'Подрядчик поставляет 1 шкаф управления ШУ-1.'],
                ],
            ],
            [
                'id' => 'c2',
                'value_kind' => 'quantity',
                'item' => 'shu_1_ozon',
                'name' => 'шкаф управления ШУ-1 ABB',
                'role' => 'example',
                'actor' => 'unknown',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => '1',
                'unit_raw' => 'шт',
                'evidence' => [
                    ['fragment_id' => 'p2-2', 'quote' => 'Шкаф управления ШУ-1 ABB, арт. 555666777, цена 24 000 ₽ за 1 шт., для примера.'],
                ],
            ],
        ],
        'tags' => [],
        'review' => [
            ['text' => 'Подрядчик поставляет 1 шкаф управления ШУ-1.', 'claim_ids' => ['c1']],
        ],
        'issues' => [],
    ]);

    $validated = (new TechSpecProposalValidator)->validate($proposalJson, $manifest);
    expect($validated->valid)->toBeTrue();

    $review = (new TechSpecReviewBuilder)->build($validated, $manifest);
    $sections = (new MixedOfferSectionExtractor)->extract(
        manifest: $manifest,
        promptVersion: 'extraction:tech_spec_proposal_v2@3',
        validated: $validated,
        review: $review,
    );

    expect($sections)->toHaveCount(1)
        ->and($sections[0]['role'])->toBe(SectionRoleCode::MarketplaceOffer->key())
        ->and($sections[0]['source_channel'])->toBe(SourceChannelCode::Ozon->key())
        ->and($sections[0]['payload']['items'])->toHaveCount(1)
        ->and($sections[0]['payload']['items'][0]['role'])->toBe('example')
        ->and($sections[0]['payload']['items'][0]['demand_kind'])->toBe(DemandKind::OfferExample->value)
        ->and($sections[0]['payload']['items'][0]['article'])->toBe('555666777')
        ->and($sections[0]['payload']['items'][0]['price'])->toBe('24000');
});
