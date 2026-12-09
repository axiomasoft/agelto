<?php

declare(strict_types=1);

namespace Tests\Unit\Platforms\Eis;

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Enums\Organization\ProcurementPartyRole;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Platforms\Eis\Listing\EisRssListingParser;
use Illuminate\Config\Repository;
use Tests\TestCase;

final class EisAlternativeSourcesTest extends TestCase
{
    public function test_varnish_empty_response_detection_matches_only_empty_200(): void
    {
        self::assertTrue(EisDefaultParsingRules::isVarnishEmptyResponse(200, ''));
        self::assertTrue(EisDefaultParsingRules::isVarnishEmptyResponse(200, "  \r\n "));
        self::assertFalse(EisDefaultParsingRules::isVarnishEmptyResponse(200, '<html>ok</html>'));
        self::assertFalse(EisDefaultParsingRules::isVarnishEmptyResponse(404, ''));
        self::assertFalse(EisDefaultParsingRules::isVarnishEmptyResponse(502, ''));
    }

    public function test_xml_notice_parser_extracts_common_info_parties_and_documents(): void
    {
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
        self::assertTrue($parsed['partiesComplete']);
        self::assertTrue($parsed['documentsComplete']);
        self::assertSame('Капитальный ремонт кровли здания школы № 12', $parsed['title']);
        self::assertSame('12500450.50', $parsed['commonInfo']->initialPrice);
        $extension = $parsed['commonInfo']->extension;
        self::assertInstanceOf(EisDetailExtension::class, $extension);
        self::assertSame(2025, $extension->ikzYear);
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
    }

    public function test_rss_listing_parser_extracts_summaries_and_deduplicates(): void
    {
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
    }

    public function test_eis_policy_validates_new_switchable_source_modes(): void
    {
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
    }
}
