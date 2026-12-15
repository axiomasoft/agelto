<?php

declare(strict_types=1);

namespace Tests\Unit\Platforms\Eis;

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisRssParseResult;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Fetch\FetchItemRejected;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\FailureScope;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Services\Platforms\Eis\Card\CardDomHelper;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Platforms\Eis\EisListingSource;
use App\Services\Platforms\Eis\EisXmlLoader;
use App\Services\Platforms\Eis\Listing\EisRssListingParser;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\Platforms\Eis\EisContractManifest;
use Tests\Support\ProcessCore\ContractFixtures;

test('varnish empty response detection matches only empty 200', function (): void {
    self::assertTrue(EisDefaultParsingRules::isVarnishEmptyResponse(200, ''));
    self::assertTrue(EisDefaultParsingRules::isVarnishEmptyResponse(200, "  \r\n "));
    self::assertFalse(EisDefaultParsingRules::isVarnishEmptyResponse(200, '<html>ok</html>'));
    self::assertFalse(EisDefaultParsingRules::isVarnishEmptyResponse(404, ''));
    self::assertFalse(EisDefaultParsingRules::isVarnishEmptyResponse(502, ''));
});

test('xml notice parser extracts common info parties and documents', function (): void {
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ns2:export xmlns:ns2="http://zakupki.gov.ru/oos/export/1" xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
  <epNotificationEF2020>
<commonInfo>
  <purchaseNumber>0338200009125000001</purchaseNumber>
  <docType>epNotificationEF2020</docType>
  <purchaseObjectInfo>Капитальный ремонт кровли здания школы № 12</purchaseObjectInfo>
  <ETP>
    <name>АО «Сбербанк-АСТ»</name>
    <url>https://www.sberbank-ast.ru</url>
  </ETP>
</commonInfo>
<purchaseResponsibleInfo>
  <responsibleOrgInfo>
    <regNum>03382000091</regNum>
    <fullName>ГКУ «Центр закупок»</fullName>
    <INN>3808123456</INN>
    <KPP>380801001</KPP>
    <OGRN>1023801012345</OGRN>
  </responsibleOrgInfo>
  <contactPersonInfo>
    <lastName>Иванов</lastName>
    <firstName>Пётр</firstName>
    <middleName>Сергеевич</middleName>
  </contactPersonInfo>
  <contactEMail>zakupki@example.ru</contactEMail>
</purchaseResponsibleInfo>
<notificationInfo>
  <contractConditionsInfo>
    <maxPriceInfo>
      <maxPrice>12500450.50</maxPrice>
    </maxPriceInfo>
  </contractConditionsInfo>
  <customerRequirementsInfo>
    <customerRequirementInfo>
      <customer>
        <regNum>03382000092</regNum>
        <fullName>МБОУ СОШ № 12</fullName>
        <INN>3808654321</INN>
        <KPP>380801002</KPP>
      </customer>
      <IKZInfo>
        <purchaseCode>252380865432138080100100010014399244</purchaseCode>
      </IKZInfo>
    </customerRequirementInfo>
  </customerRequirementsInfo>
</notificationInfo>
<attachmentsInfo>
  <attachmentInfo>
    <publishedContentId>AABBCCDD11223344556677889900AABB</publishedContentId>
    <fileName>Локальный сметный расчёт.xlsx</fileName>
    <url>https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=AABBCCDD11223344556677889900AABB</url>
  </attachmentInfo>
  <attachmentInfo>
    <publishedContentId>BADHOST1111</publishedContentId>
    <fileName>evil.bin</fileName>
    <url>https://evil.example.com/file.bin</url>
  </attachmentInfo>
</attachmentsInfo>
  </epNotificationEF2020>
</ns2:export>
XML;

    $identity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('0338200009125000001'),
    );

    $parsed = (new EisXmlNoticeParser)->parse($xml, $identity);
    self::assertNotNull($parsed);
    self::assertTrue($parsed['complete']);
    self::assertFalse($parsed['itemsComplete']);
    self::assertFalse($parsed['financingComplete']);
    self::assertFalse($parsed['stageConfirmed']);
    self::assertTrue($parsed['partiesComplete']);
    self::assertTrue($parsed['documentsComplete']);
    self::assertSame(1, $parsed['documentsStats']['excludedByPolicy']);
    self::assertSame(0, $parsed['documentsStats']['skipped']);
    self::assertSame(0, $parsed['documentsStats']['conflicting']);
    self::assertSame('Капитальный ремонт кровли здания школы № 12', $parsed['title']);
    self::assertSame('12500450.50', $parsed['commonInfo']->initialPrice);
    $extension = $parsed['commonInfo']->extension;
    self::assertInstanceOf(EisDetailExtension::class, $extension);
    self::assertSame(25, $extension->ikzYear);
    self::assertSame('23808654321380801001', $extension->ikzCustomerCode);
    self::assertSame('0001', $extension->ikzPlanNumber);
    self::assertSame('001', $extension->ikzPlangraphNumber);
    self::assertSame('43', $extension->ikzOkpdClass);
    self::assertSame('Иванов Пётр Сергеевич', $parsed['commonInfo']->contactPersonName);
    self::assertSame('zakupki@example.ru', $parsed['commonInfo']->contactPersonEmail);
    self::assertCount(2, $parsed['parties']);
    self::assertSame(ProcurementPartyRole::Customer, $parsed['parties'][0]->role);
    self::assertSame('3808654321', $parsed['parties'][0]->organization->inn);
    self::assertSame('03382000092', $parsed['parties'][0]->organization->identifiers[0]->value);
    self::assertCount(1, $parsed['documents']);
    self::assertSame('AABBCCDD11223344556677889900AABB', $parsed['documents'][0]->externalId);
    self::assertSame('Локальный сметный расчёт.xlsx', $parsed['documents'][0]->title);

    // Identity mismatch must be rejected
    $wrongIdentity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('9999999999999999999'),
    );
    self::assertNull((new EisXmlNoticeParser)->parse($xml, $wrongIdentity));
    self::assertSame(EisXmlParseFailure::IdentityMismatch, (new EisXmlNoticeParser)->parseOrFailure($xml, $wrongIdentity));
});

test('rss listing parser extracts summaries and deduplicates', function (): void {
    $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
<title>ЕИС Расширенный поиск</title>
<item>
  <title>№ 0338200009125000001</title>
  <link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001</link>
  <pubDate>Tue, 08 Dec 2026 10:15:00 +0300</pubDate>
  <description><![CDATA[
    <strong>Наименование объекта закупки:</strong> Ремонт фасада<br/>
    <strong>Этап размещения:</strong> Подача заявок<br/>
    <strong>Начальная цена контракта:</strong> 4 500 000,00<br/>
    <strong>Наименование Заказчика:</strong> МКУ Стройзаказчик
  ]]></description>
</item>
<item>
  <title>№ 0338200009125000001</title>
  <link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001</link>
  <description>Дубликат</description>
</item>
  </channel>
</rss>
XML;

    $summaries = (new EisRssListingParser)->parse($rss);
    self::assertNotNull($summaries);
    self::assertCount(1, $summaries->items);
    $item = $summaries->items[0];
    self::assertSame('0338200009125000001', $item->identity->value->value);
    self::assertSame('Ремонт фасада', $item->title);
    self::assertSame('Подача заявок', $item->sourceStage);
    self::assertSame('4500000.00', $item->initialPrice);
    self::assertSame('ea20', $item->detailLocator?->serializedPayload);
    self::assertSame('МКУ Стройзаказчик', $item->facts?->customerName);
});

test('eis policy validates new switchable source modes', function (): void {
    $base = require base_path('config/platforms/eis.php');
    self::assertIsArray($base);
    $base['listing_source_mode'] = 'rss';
    $base['detail_source_mode'] = 'xml_with_html_fallback';
    $base['detail_transport'] = 'desktop_browser';
    $base['detail_desktop'] = ['route_profile' => 'eis.audit', 'poll_defer_seconds' => 20, 'max_attempts' => 4, 'allow_direct' => false];
    $base['varnish_empty_retry_seconds'] = 6;

    $policy = new EisPolicy(new Repository(['platforms' => ['eis' => $base]]));
    self::assertSame('rss', $policy->listingSourceMode);
    self::assertSame('xml_with_html_fallback', $policy->detailSourceMode);
    self::assertSame('desktop_browser', $policy->detailTransport);
    self::assertSame('eis.audit', $policy->detailDesktopRouteProfile);
    self::assertSame(20, $policy->detailDesktopPollDeferSeconds);
    self::assertSame(4, $policy->detailDesktopMaxAttempts);
    self::assertSame(6, $policy->varnishEmptyRetrySeconds);

    $invalid = $base;
    $invalid['detail_transport'] = 'unsupported';
    $this->expectException(InvalidPlatformDefinition::class);
    new EisPolicy(new Repository(['platforms' => ['eis' => $invalid]]));
});

test('xml notice parser distinguishes missing partial conflicting and provably empty documents', function (): void {
    $identity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('0338200009125000001'),
    );
    $parser = new EisXmlNoticeParser;

    // 1. Missing attachmentsInfo container => NOT documentsComplete
    $withoutDocs = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020>
  <commonInfo>
<purchaseNumber>0338200009125000001</purchaseNumber>
<purchaseObjectInfo>Ремонт крыши</purchaseObjectInfo>
  </commonInfo>
  <maxPrice>100000.00</maxPrice>
</epNotificationEF2020>
XML;
    $parsedMissing = $parser->parse($withoutDocs, $identity);
    self::assertNotNull($parsedMissing);
    self::assertTrue($parsedMissing['complete']);
    self::assertFalse($parsedMissing['documentsComplete']);
    self::assertFalse($parsedMissing['documentsStats']['containerPresent']);

    // 2. Provably empty container <attachmentsInfo/> => documentsComplete = true, 0 docs
    $emptyDocs = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020>
  <commonInfo>
<purchaseNumber>0338200009125000001</purchaseNumber>
<purchaseObjectInfo>Ремонт крыши</purchaseObjectInfo>
  </commonInfo>
  <maxPrice>100000.00</maxPrice>
  <attachmentsInfo/>
</epNotificationEF2020>
XML;
    $parsedEmpty = $parser->parse($emptyDocs, $identity);
    self::assertNotNull($parsedEmpty);
    self::assertTrue($parsedEmpty['documentsComplete']);
    self::assertTrue($parsedEmpty['documentsStats']['containerPresent']);
    self::assertSame(0, $parsedEmpty['documentsStats']['raw']);
    self::assertSame([], $parsedEmpty['documents']);

    // 3. One valid + one malformed attachment (missing URL) => documentsComplete = false
    $partialDocs = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020>
  <commonInfo>
<purchaseNumber>0338200009125000001</purchaseNumber>
<purchaseObjectInfo>Ремонт крыши</purchaseObjectInfo>
  </commonInfo>
  <maxPrice>100000.00</maxPrice>
  <attachmentsInfo>
<attachmentInfo>
  <publishedContentId>DOC1</publishedContentId>
  <fileName>Смета.xlsx</fileName>
  <url>https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=DOC1</url>
</attachmentInfo>
<attachmentInfo>
  <publishedContentId>DOC2</publishedContentId>
  <fileName>Поврежденный.pdf</fileName>
</attachmentInfo>
  </attachmentsInfo>
</epNotificationEF2020>
XML;
    $parsedPartial = $parser->parse($partialDocs, $identity);
    self::assertNotNull($parsedPartial);
    self::assertFalse($parsedPartial['documentsComplete']);
    self::assertSame(1, $parsedPartial['documentsStats']['accepted']);
    self::assertSame(1, $parsedPartial['documentsStats']['skipped']);

    // 4. Identical duplicate => deduplicated cleanly; conflicting duplicate => documentsComplete = false
    $dupDocs = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<epNotificationEF2020>
  <commonInfo>
<purchaseNumber>0338200009125000001</purchaseNumber>
<purchaseObjectInfo>Ремонт крыши</purchaseObjectInfo>
  </commonInfo>
  <maxPrice>100000.00</maxPrice>
  <attachmentsInfo>
<attachmentInfo>
  <publishedContentId>DOC1</publishedContentId>
  <fileName>Смета.xlsx</fileName>
  <url>https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=DOC1</url>
</attachmentInfo>
<attachmentInfo>
  <publishedContentId>DOC1</publishedContentId>
  <fileName>Смета.xlsx</fileName>
  <url>https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=DOC1</url>
</attachmentInfo>
  </attachmentsInfo>
</epNotificationEF2020>
XML;
    $parsedDup = $parser->parse($dupDocs, $identity);
    self::assertNotNull($parsedDup);
    self::assertTrue($parsedDup['documentsComplete']);
    self::assertCount(1, $parsedDup['documents']);
    self::assertSame(1, $parsedDup['documentsStats']['duplicates']);

    $conflictDocs = str_replace('<fileName>Смета.xlsx</fileName>', '<fileName>Другой.xlsx</fileName>', $dupDocs);
    $conflictDocs = preg_replace('/Другой\.xlsx/', 'Смета.xlsx', $conflictDocs, 1) ?? $conflictDocs;
    $parsedConflict = $parser->parse($conflictDocs, $identity);
    self::assertNotNull($parsedConflict);
    self::assertFalse($parsedConflict['documentsComplete']);
    self::assertSame(1, $parsedConflict['documentsStats']['conflicting']);
});

test('rss listing parser reports defects and keeps deterministic fingerprints', function (): void {
    $parser = new EisRssListingParser;

    // 1. Genuinely empty channel
    $empty = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Empty</title></channel></rss>';
    $emptyResult = $parser->parseDetailed($empty);
    self::assertInstanceOf(EisRssParseResult::class, $emptyResult);
    self::assertSame(0, $emptyResult->rawCount);
    self::assertSame(0, $emptyResult->acceptedCount);
    self::assertFalse($emptyResult->hasDefects());

    // 2. Unrecognized items must NOT look like an empty channel
    $unrecognized = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <item><title>Unknown item 1</title><description>no number</description></item>
  <item><title>Unknown item 2</title><description>still no number</description></item>
</channel></rss>
XML;
    $unrecResult = $parser->parseDetailed($unrecognized);
    self::assertInstanceOf(EisRssParseResult::class, $unrecResult);
    self::assertSame(2, $unrecResult->rawCount);
    self::assertSame(0, $unrecResult->acceptedCount);
    self::assertSame(2, $unrecResult->rejectedCount);
    self::assertTrue($unrecResult->hasDefects());
    self::assertSame(2, $unrecResult->rejectionReasons['missing_reg_number'] ?? 0);

    // 3. Missing date is rejected (never synthesized from current clock)
    $noDate = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <item>
<title>№ 0338200009125000001</title>
<link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001</link>
<description>Наименование объекта закупки: Без даты</description>
  </item>
</channel></rss>
XML;
    $noDateResult = $parser->parseDetailed($noDate);
    self::assertInstanceOf(EisRssParseResult::class, $noDateResult);
    self::assertSame(1, $noDateResult->rejectedCount);
    self::assertSame(1, $noDateResult->rejectionReasons['missing_date'] ?? 0);
    self::assertTrue($noDateResult->hasDefects());

    // 4. Exact duplicate is clean, fingerprints are deterministic across parses
    $validWithExactDup = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <item>
<title>№ 0338200009125000001</title>
<link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001</link>
<pubDate>Tue, 08 Dec 2026 10:15:00 +0300</pubDate>
<description><![CDATA[Наименование объекта закупки: Ремонт фасада<br/>Этап размещения: Подача заявок<br/>Начальная цена контракта: 4 500 000,00]]></description>
  </item>
  <item>
<title>№ 0338200009125000001</title>
<link>https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001</link>
<pubDate>Tue, 08 Dec 2026 10:15:00 +0300</pubDate>
<description><![CDATA[Наименование объекта закупки: Ремонт фасада<br/>Этап размещения: Подача заявок<br/>Начальная цена контракта: 4 500 000,00]]></description>
  </item>
</channel></rss>
XML;
    $r1 = $parser->parseDetailed($validWithExactDup);
    $r2 = $parser->parseDetailed($validWithExactDup);
    self::assertInstanceOf(EisRssParseResult::class, $r1);
    self::assertInstanceOf(EisRssParseResult::class, $r2);
    self::assertFalse($r1->hasDefects());
    self::assertSame(1, $r1->acceptedCount);
    self::assertSame(1, $r1->duplicateCount);
    self::assertSame($r1->summaries->items[0]->fingerprint->hex, $r2->summaries->items[0]->fingerprint->hex);
});

/**
 * Обрыв передачи, HTML-заглушка и чужой документ не должны выглядеть как изменение схемы,
 * иначе одна неудачная карточка помечает весь адаптер нарушенным контрактом.
 */
test('xml parse failures are classified by cause', function (): void {
    $identity = new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue('0338200009125000001'),
    );
    $notice = '<?xml version="1.0" encoding="UTF-8"?><export><epNotificationEF2020><commonInfo>'
        .'<purchaseNumber>0338200009125000001</purchaseNumber><purchaseObjectInfo>Ремонт</purchaseObjectInfo>'
        .'</commonInfo></epNotificationEF2020></export>';
    $parser = new EisXmlNoticeParser;

    $cases = [
        'empty body' => ['', EisXmlParseFailure::NotXml, AssessmentReason::InvalidResponse],
        'plain text error' => ['Service Unavailable', EisXmlParseFailure::NotXml, AssessmentReason::InvalidResponse],
        'truncated transfer' => [substr($notice, 0, 120), EisXmlParseFailure::Malformed, AssessmentReason::InvalidResponse],
        'broken encoding' => ["<?xml version=\"1.0\" encoding=\"UTF-8\"?><export>\xFF\xFE</export>", EisXmlParseFailure::Malformed, AssessmentReason::InvalidResponse],
        'html stub' => ['<html><body><p>Ошибка</p><br></body></html>', EisXmlParseFailure::Malformed, AssessmentReason::InvalidResponse],
        'xml without purchase number' => ['<?xml version="1.0"?><export><other/></export>', EisXmlParseFailure::UnexpectedSchema, AssessmentReason::SchemaMismatch],
        'foreign notice' => [str_replace('0338200009125000001', '0338200009125000002', $notice), EisXmlParseFailure::IdentityMismatch, AssessmentReason::IdentityMismatch],
    ];
    foreach ($cases as $label => [$body, $failure, $reason]) {
        self::assertSame($failure, $parser->parseOrFailure($body, $identity), $label);
        self::assertSame($reason, $failure->assessmentReason(), $label);
    }
    self::assertIsArray($parser->parseOrFailure("\xEF\xBB\xBF\n".$notice, $identity));

    $rss = new EisRssListingParser;
    self::assertSame(EisXmlParseFailure::Malformed, $rss->parseDetailed('<?xml version="1.0"?><rss><channel><item><title>№ 1'));
    self::assertSame(EisXmlParseFailure::NotXml, $rss->parseDetailed('Too Many Requests'));
    self::assertSame(EisXmlParseFailure::UnexpectedSchema, $rss->parseDetailed('<?xml version="1.0"?><feed><entry/></feed>'));
    self::assertNull($rss->parse('<?xml version="1.0"?><feed/>'));
});

test('неоднозначный статус и неподтверждённое отсутствие вложений не закрывают разделы XML', function (string $attachments): void {
    $identity = new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('registry:44fz'), new SourceIdentifierValue('0338200009125000001'));
    $notice = '<epNotificationEF2020><commonInfo><purchaseNumber>0338200009125000001</purchaseNumber>'
        .'<purchaseStage>Подача заявок</purchaseStage><status>Работа комиссии</status></commonInfo>'
        .$attachments.'</epNotificationEF2020>';
    $parsed = (new EisXmlNoticeParser)->parse($notice, $identity);
    self::assertNotNull($parsed);
    self::assertFalse($parsed['stageConfirmed']);
    self::assertFalse($parsed['documentsComplete']);
})->with([
    'nil' => ['<attachmentsInfo xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:nil="true"/>'],
    'placeholder' => ['<attachmentsInfo>unavailable</attachmentsInfo>'],
    'filtered' => ['<attachmentsInfo><attachmentInfo><fileName>doc.pdf</fileName><url>https://invalid.example/doc.pdf?uid=1</url></attachmentInfo></attachmentsInfo>'],
]);

test('EisXmlLoader снимает ровно 3-байтовый UTF-8 BOM и классифицирует валидный XHTML/DOCTYPE html как NotXml', function (): void {
    $validXml = '<?xml version="1.0" encoding="UTF-8"?><export><ok/></export>';

    self::assertInstanceOf(\DOMDocument::class, EisXmlLoader::load("\xEF\xBB\xBF".$validXml));
    self::assertSame(EisXmlParseFailure::NotXml, EisXmlLoader::load("\xEF".$validXml));
    self::assertSame(EisXmlParseFailure::NotXml, EisXmlLoader::load("\xEF\xBB".$validXml));

    $doctypeHtml = '<!DOCTYPE html><html><body><p>Заглушка</p></body></html>';
    $lowercaseDoctype = '<!doctype html><html><body>stub</body></html>';
    $xhtmlWithProlog = '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><body><p>Заглушка</p></body></html>';

    self::assertSame(EisXmlParseFailure::NotXml, EisXmlLoader::load($doctypeHtml));
    self::assertSame(EisXmlParseFailure::NotXml, EisXmlLoader::load($lowercaseDoctype));
    self::assertSame(EisXmlParseFailure::NotXml, EisXmlLoader::load($xhtmlWithProlog));

    $identity = new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('registry:44fz'), new SourceIdentifierValue('0338200009125000001'));
    self::assertSame(EisXmlParseFailure::NotXml, (new EisXmlNoticeParser)->parseOrFailure($doctypeHtml, $identity));
    self::assertSame(EisXmlParseFailure::NotXml, (new EisXmlNoticeParser)->parseOrFailure($xhtmlWithProlog, $identity));
    self::assertSame(EisXmlParseFailure::NotXml, (new EisRssListingParser)->parseDetailed($doctypeHtml));
    self::assertSame(EisXmlParseFailure::NotXml, (new EisRssListingParser)->parseDetailed($xhtmlWithProlog));
});

test('EisDetailSource в режиме xml откладывает прочие 5xx и 408 как FetchDeferred, отклоняет 404/410/400 и сигналит UnexpectedSchema', function (): void {
    $base = require base_path('config/platforms/eis.php');
    $base['detail_source_mode'] = 'xml';
    $policy = new EisPolicy(new Repository(['platforms' => ['eis' => $base]]));
    $routes = new EisCardRoutes(['ea20' => [
        'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={regNumber}',
        'documents' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber={regNumber}',
        'event-journal' => null,
        'supplier-results' => null,
    ]]);
    $request = EisContractManifest::detailRequest();

    $makeResponse = static fn (string $body, string $type, int $status): ResponseEnvelope => new ResponseEnvelope(
        $status,
        ['content-type' => [$type]],
        new DecodedTextBody($body, 'UTF-8'),
        strlen($body),
        strlen($body),
    );

    foreach ([408, 500, 507, 520, 524] as $status) {
        $outbound = new RecordingOutbound([
            new TransportSucceeded($makeResponse('Gateway Error', 'text/plain', $status)),
        ]);
        $source = new EisDetailSource($policy, $routes, app(EisDetailParser::class), $outbound, ContractFixtures::id());
        $result = $source->fetchPart($request, 'common-info', ContractRuntime::context());
        self::assertInstanceOf(FetchDeferred::class, $result, "HTTP {$status} should defer");
        self::assertSame(NetworkDeferralReason::DependencyUnavailable, $result->reason);
    }

    foreach ([400, 404, 410] as $status) {
        $outbound = new RecordingOutbound([
            new TransportSucceeded($makeResponse('Not found', 'text/plain', $status)),
        ]);
        $source = new EisDetailSource($policy, $routes, app(EisDetailParser::class), $outbound, ContractFixtures::id());
        $result = $source->fetchPart($request, 'common-info', ContractRuntime::context());
        self::assertInstanceOf(FetchItemRejected::class, $result, "HTTP {$status} should reject");
        self::assertSame(ItemFailureReason::ContractRejected, $result->reason);
    }

    Cache::forget(CardDomHelper::XML_UNEXPECTED_SCHEMA_METRIC);
    Log::spy();
    $outbound = new RecordingOutbound([
        new TransportSucceeded($makeResponse('<?xml version="1.0"?><unknownRoot><foo/></unknownRoot>', 'application/xml', 200)),
    ]);
    $source = new EisDetailSource($policy, $routes, app(EisDetailParser::class), $outbound, ContractFixtures::id());
    $rejected = $source->fetchPart($request, 'common-info', ContractRuntime::context());

    self::assertInstanceOf(FetchItemRejected::class, $rejected);
    self::assertSame(AssessmentReason::SchemaMismatch, $rejected->assessment->reason);
    self::assertSame(FailureScope::Adapter, $rejected->assessment->failureScope);
    self::assertSame(1, Cache::get(CardDomHelper::XML_UNEXPECTED_SCHEMA_METRIC));
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => ($context['alert_signal'] ?? null) === 'eis_xml_unexpected_schema')->once();
});

test('EisListingSource в режиме rss логирует alert_signal и инкрементирует счётчик при UnexpectedSchema', function (): void {
    $base = require base_path('config/platforms/eis.php');
    $base['listing_source_mode'] = 'rss';
    $policy = new EisPolicy(new Repository(['platforms' => ['eis' => $base]]));
    $source = new EisListingSource($policy, new RecordingOutbound, ContractFixtures::id());

    Cache::forget(CardDomHelper::XML_UNEXPECTED_SCHEMA_METRIC);
    Log::spy();

    $page = $source->parse(
        EisContractManifest::request(),
        ContractRuntime::response('<?xml version="1.0" encoding="UTF-8"?><feed><entry/></feed>', 'application/rss+xml', 200),
    );

    self::assertSame(AssessmentReason::SchemaMismatch, $page->assessment->reason);
    self::assertSame(FailureScope::Adapter, $page->assessment->failureScope);
    self::assertSame(1, Cache::get(CardDomHelper::XML_UNEXPECTED_SCHEMA_METRIC));
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => ($context['alert_signal'] ?? null) === 'eis_xml_unexpected_schema')->once();
});
