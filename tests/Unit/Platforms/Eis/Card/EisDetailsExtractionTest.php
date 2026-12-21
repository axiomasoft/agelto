<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Models\Platforms\Eis\EisDetails;
use App\Models\Procurement\Procurement;
use App\Repositories\Platforms\Eis\EisDetailStoreRepository;
use App\Services\Platforms\Eis\Card\CommonInfoParser;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshTestDatabase;

uses(RefreshTestDatabase::class);

function eisTestIdentity(string $regNumber = '0338200009125000001'): SourceIdentity
{
    return new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue($regNumber),
    );
}

test('CommonInfoParser извлекает полный 36-значный ikz и все 17 полей prc_eis_details и идемпотентен', function (): void {
    $ikz = '252410001365041010100100020011811244';
    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="ru"><body>
    <section class="blockInfo__section section">
        <span class="section__title">Идентификационный код закупки (ИКЗ)</span>
        <span class="section__info">{$ikz}</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Номер позиции плана-графика</span>
        <span class="section__info"><a href="https://zakupki.gov.ru/epz/orderplan/pg2020/position.html?id=101">20250338200009100002</a></span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Требование обеспечения заявки</span>
        <span class="section__info">Требуется</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Размер обеспечения заявки</span>
        <span class="section__info">12 500,50 ₽</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Размер обеспечения заявки (в процентах)</span>
        <span class="section__info">1,5 %</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Требование обеспечения исполнения контракта</span>
        <span class="section__info">Требуется</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Размер обеспечения исполнения контракта</span>
        <span class="section__info">50 000,00 ₽</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Размер обеспечения исполнения контракта (в процентах)</span>
        <span class="section__info">5%</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Ограничение участия (СМП, СОНО)</span>
        <span class="section__info">Установлено</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Применение антидемпинговых мер</span>
        <span class="section__info">Не применяется</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Казначейское сопровождение</span>
        <span class="section__info">Нет</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Преимущества</span>
        <span class="section__info"><ul><li>Организациям инвалидов</li><li>СМП и СОНО</li></ul></span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Национальный режим</span>
        <span class="section__info"><ul><li>Ограничение допуска по ПП № 1875</li></ul></span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Требования к участникам закупки</span>
        <span class="section__info"><ul><li>Единые требования по ч. 1 ст. 31</li></ul></span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Дата начала исполнения контракта</span>
        <span class="section__info">с даты заключения контракта</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Дата окончания исполнения контракта</span>
        <span class="section__info">31.12.2026</span>
    </section>
    <section class="blockInfo__section section">
        <span class="section__title">Ссылки на печатные формы</span>
        <span class="section__info">
            <a href="https://zakupki.gov.ru/epz/order/notice/printForm/view.html?regNumber=0338200009125000001">HTML</a>
            <a href="https://zakupki.gov.ru/epz/order/notice/printForm/viewXml.html?regNumber=0338200009125000001">XML</a>
        </span>
    </section>
    </body></html>
    HTML;

    $parser = app(CommonInfoParser::class);
    $first = $parser->parse($html)->commonInfo->extension;
    $second = $parser->parse($html)->commonInfo->extension;

    expect($first)->toBeInstanceOf(EisDetailExtension::class)
        ->and($first)->toEqual($second)
        ->and($first->ikz)->toBe($ikz)
        ->and($first->ikzYear)->toBe(25)
        ->and($first->planGraphPosition)->toBe('20250338200009100002')
        ->and($first->planGraphUrl)->toBe('https://zakupki.gov.ru/epz/orderplan/pg2020/position.html?id=101')
        ->and($first->bidSecurityRequired)->toBeTrue()
        ->and($first->bidSecurityAmount)->toBe('12500.50')
        ->and($first->bidSecurityPercent)->toBe('1.50')
        ->and($first->performanceSecurityRequired)->toBeTrue()
        ->and($first->performanceSecurityAmount)->toBe('50000.00')
        ->and($first->performanceSecurityPercent)->toBe('5.00')
        ->and($first->isSmpOnly)->toBeTrue()
        ->and($first->antiDumpingApplied)->toBeFalse()
        ->and($first->treasurySupport)->toBeFalse()
        ->and($first->advantages)->toBe(['Организациям инвалидов', 'СМП и СОНО'])
        ->and($first->nationalRegime)->toBe(['Ограничение допуска по ПП № 1875'])
        ->and($first->participantRequirements)->toBe(['Единые требования по ч. 1 ст. 31'])
        ->and($first->executionStartsAt)->toBe('с даты заключения контракта')
        ->and($first->executionEndsAt)->toBe('31.12.2026')
        ->and($first->printFormUrls)->toBe([
            'https://zakupki.gov.ru/epz/order/notice/printForm/view.html?regNumber=0338200009125000001',
            'https://zakupki.gov.ru/epz/order/notice/printForm/viewXml.html?regNumber=0338200009125000001',
        ]);
});

test('EisXmlNoticeParser извлекает полный 36-значный ikz и все 17 полей prc_eis_details и идемпотентен', function (): void {
    $ikz = '252380865432138080100100010014399244';
    $xml = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <ns2:export xmlns:ns2="http://zakupki.gov.ru/oos/export/1" xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
      <epNotificationEF2020>
        <commonInfo>
          <purchaseNumber>0338200009125000001</purchaseNumber>
          <purchaseObjectInfo>Поставка оборудования</purchaseObjectInfo>
        </commonInfo>
        <printFormInfo>
          <url>https://zakupki.gov.ru/epz/order/notice/printForm/view.html?regNumber=0338200009125000001</url>
        </printFormInfo>
        <notificationInfo>
          <contractConditionsInfo>
            <maxPriceInfo><maxPrice>1000000.00</maxPrice></maxPriceInfo>
            <executionDate>
              <startDate>с даты заключения контракта</startDate>
              <endDate>2026-12-31</endDate>
            </executionDate>
            <antiDumpingInfo><applied>false</applied></antiDumpingInfo>
            <treasurySupportInfo><isRequired>false</isRequired></treasurySupportInfo>
          </contractConditionsInfo>
          <preferensesInfo>
            <preferenseInfo>
              <shortName>ORG_INV</shortName>
              <name>Организациям инвалидов</name>
              <prefValue>15</prefValue>
            </preferenseInfo>
          </preferensesInfo>
          <requirementsInfo>
            <requirementInfo>
              <shortName>REQ_31</shortName>
              <name>Единые требования к участникам</name>
              <content>ч. 1 ст. 31 44-ФЗ</content>
            </requirementInfo>
          </requirementsInfo>
          <restrictionsInfo>
            <restrictionInfo>
              <shortName>SUBJ_SMP</shortName>
              <name>Участникам из числа субъектов малого предпринимательства</name>
            </restrictionInfo>
          </restrictionsInfo>
          <customerRequirementsInfo>
            <customerRequirementInfo>
              <IKZInfo>
                <purchaseCode>25-23808654321380801001-0001-001-43-99-244</purchaseCode>
              </IKZInfo>
              <tenderPlan2020Info>
                <positionNumber>20250338200009100001</positionNumber>
                <url>https://zakupki.gov.ru/epz/orderplan/pg2020/position.html?id=1</url>
              </tenderPlan2020Info>
              <applicationGuarantee>
                <amount>10000.00</amount>
                <part>1</part>
              </applicationGuarantee>
              <contractGuarantee>
                <notEstablished>true</notEstablished>
              </contractGuarantee>
            </customerRequirementInfo>
          </customerRequirementsInfo>
        </notificationInfo>
      </epNotificationEF2020>
    </ns2:export>
    XML;

    $parser = new EisXmlNoticeParser;
    $first = $parser->parse($xml, eisTestIdentity())['commonInfo']->extension;
    $second = $parser->parse($xml, eisTestIdentity())['commonInfo']->extension;

    expect($first)->toBeInstanceOf(EisDetailExtension::class)
        ->and($first)->toEqual($second)
        ->and($first->ikz)->toBe($ikz)
        ->and($first->ikzYear)->toBe(25)
        ->and($first->planGraphPosition)->toBe('20250338200009100001')
        ->and($first->planGraphUrl)->toBe('https://zakupki.gov.ru/epz/orderplan/pg2020/position.html?id=1')
        ->and($first->bidSecurityRequired)->toBeTrue()
        ->and($first->bidSecurityAmount)->toBe('10000.00')
        ->and($first->bidSecurityPercent)->toBe('1.00')
        ->and($first->performanceSecurityRequired)->toBeFalse()
        ->and($first->performanceSecurityAmount)->toBeNull()
        ->and($first->performanceSecurityPercent)->toBeNull()
        ->and($first->isSmpOnly)->toBeTrue()
        ->and($first->antiDumpingApplied)->toBeFalse()
        ->and($first->treasurySupport)->toBeFalse()
        ->and($first->advantages)->toBe([
            ['code' => 'ORG_INV', 'name' => 'Организациям инвалидов', 'value' => '15', 'type' => 'preferenseInfo'],
        ])
        ->and($first->nationalRegime)->toBe([
            ['code' => 'SUBJ_SMP', 'name' => 'Участникам из числа субъектов малого предпринимательства', 'type' => 'restrictionInfo'],
        ])
        ->and($first->participantRequirements)->toBe([
            ['code' => 'REQ_31', 'name' => 'Единые требования к участникам', 'content' => 'ч. 1 ст. 31 44-ФЗ', 'type' => 'requirementInfo'],
        ])
        ->and($first->executionStartsAt)->toBe('с даты заключения контракта')
        ->and($first->executionEndsAt)->toBe('2026-12-31')
        ->and($first->printFormUrls)->toBe([
            'https://zakupki.gov.ru/epz/order/notice/printForm/view.html?regNumber=0338200009125000001',
        ]);
});

test('отсутствие блоков обеспечения и нацрежима в HTML и XML оставляет NULL, а не false', function (): void {
    $htmlExt = app(CommonInfoParser::class)->parse('<html><body><section class="blockInfo__section"></section></body></html>')->commonInfo->extension;
    $xmlExt = (new EisXmlNoticeParser)->parse(
        '<?xml version="1.0" encoding="UTF-8"?><epNotificationEF2020><commonInfo><purchaseNumber>0338200009125000001</purchaseNumber><purchaseObjectInfo>Тест</purchaseObjectInfo></commonInfo></epNotificationEF2020>',
        eisTestIdentity(),
    )['commonInfo']->extension;

    foreach ([$htmlExt, $xmlExt] as $ext) {
        expect($ext->bidSecurityRequired)->toBeNull()
            ->and($ext->performanceSecurityRequired)->toBeNull()
            ->and($ext->isSmpOnly)->toBeNull()
            ->and($ext->antiDumpingApplied)->toBeNull()
            ->and($ext->treasurySupport)->toBeNull()
            ->and($ext->advantages)->toBeNull()
            ->and($ext->nationalRegime)->toBeNull()
            ->and($ext->participantRequirements)->toBeNull()
            ->and($ext->printFormUrls)->toBeNull();
    }
});

test('битый или неполный ИКЗ оставляет ikz и все разряды равными null', function (string $badIkz): void {
    $html = "<section class=\"blockInfo__section\"><span class=\"section__title\">Идентификационный код закупки (ИКЗ)</span><span class=\"section__info\">{$badIkz}</span></section>";
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?><epNotificationEF2020><commonInfo><purchaseNumber>0338200009125000001</purchaseNumber></commonInfo><IKZInfo><purchaseCode>{$badIkz}</purchaseCode></IKZInfo></epNotificationEF2020>";

    $htmlExt = app(CommonInfoParser::class)->parse($html)->commonInfo->extension;
    $xmlExt = (new EisXmlNoticeParser)->parse($xml, eisTestIdentity())['commonInfo']->extension;

    foreach ([$htmlExt, $xmlExt] as $ext) {
        expect($ext->ikz)->toBeNull()
            ->and($ext->ikzYear)->toBeNull()
            ->and($ext->ikzCustomerCode)->toBeNull();
    }
})->with([
    'слишком короткий' => ['25241000136504101010010002001181124'],
    'слишком длинный' => ['2524100013650410101001000200118112449'],
    'нецифровой' => ['25241000136504101010010002001181124A'],
]);

test('EisDetailStoreRepository сохраняет все колонки, различает NULL и false и не затирает данные при частичном обновлении', function (): void {
    $procurement = Procurement::factory()->create();
    $repo = app(EisDetailStoreRepository::class);
    $ikz = '252410001365041010100100020011811244';

    $full = new EisDetailExtension(
        ikzYear: 25,
        ikzCustomerCode: '24100013650410101001',
        ikzPlanNumber: '0002',
        ikzPlangraphNumber: '001',
        ikzOkpdClass: '18',
        ikzOkpdSubclass: '1',
        ikzOkpdGroup: '1',
        ikzKvr: '244',
        etpName: 'АО «Сбербанк-АСТ»',
        etpUrl: 'https://www.sberbank-ast.ru',
        contactPersonName: 'Иванов И. И.',
        contactPersonEmail: 'test@example.invalid',
        ikz: $ikz,
        etpNumber: 'ETP-1',
        registryGuid: 'GUID-1',
        hasCommonInfo: true,
        planGraphPosition: 'POS-1',
        planGraphUrl: 'https://zakupki.gov.ru/pg/1',
        bidSecurityRequired: true,
        bidSecurityPercent: '1.50',
        bidSecurityAmount: '1500.25',
        performanceSecurityRequired: false,
        performanceSecurityPercent: null,
        performanceSecurityAmount: null,
        isSmpOnly: null,
        antiDumpingApplied: false,
        treasurySupport: null,
        advantages: ['СМП'],
        nationalRegime: ['ПП-1875'],
        participantRequirements: ['ст.31'],
        executionStartsAt: 'с даты заключения',
        executionEndsAt: '31.12.2026',
        printFormUrls: ['https://zakupki.gov.ru/pf/1'],
    );

    DB::transaction(static function () use ($repo, $procurement, $full): void {
        $repo->write($procurement->id, $full);
        // Повторный вызов идемпотентен.
        $repo->write($procurement->id, $full);
        // Частичное обновление не затирает заполненные поля NULL, но принимает явный false.
        $repo->write($procurement->id, new EisDetailExtension(
            ikz: $full->ikz,
            hasCommonInfo: false,
            treasurySupport: false,
        ));
    });

    $row = EisDetails::query()->findOrFail($procurement->id);
    expect($row->ikz)->toBe($ikz)
        ->and($row->etp_number)->toBe('ETP-1')
        ->and($row->registry_guid)->toBe('GUID-1')
        ->and($row->plan_graph_position)->toBe('POS-1')
        ->and($row->plan_graph_url)->toBe('https://zakupki.gov.ru/pg/1')
        ->and($row->bid_security_required)->toBeTrue()
        ->and($row->bid_security_percent)->toBe('1.50')
        ->and($row->bid_security_amount)->toBe('1500.25')
        ->and($row->performance_security_required)->toBeFalse()
        ->and($row->is_smp_only)->toBeNull()
        ->and($row->anti_dumping_applied)->toBeFalse()
        ->and($row->treasury_support)->toBeFalse()
        ->and($row->advantages?->all())->toBe(['СМП'])
        ->and($row->national_regime?->all())->toBe(['ПП-1875'])
        ->and($row->participant_requirements?->all())->toBe(['ст.31'])
        ->and($row->execution_starts_at)->toBe('с даты заключения')
        ->and($row->execution_ends_at)->toBe('31.12.2026')
        ->and($row->print_form_urls?->all())->toBe(['https://zakupki.gov.ru/pf/1']);
});

test('DetailValueCodec распаковывает исторический 14-полевой EisDetailExtension и отклоняет неизвестные ключи', function (): void {
    $codec = new DetailValueCodec(EisDetailExtension::class);
    $legacy14 = json_encode([
        'type' => EisDetailExtension::class,
        'value' => [
            'ikzYear' => 25,
            'ikzCustomerCode' => '24100013650410101001',
            'ikzPlanNumber' => '0002',
            'ikzPlangraphNumber' => '001',
            'ikzOkpdClass' => '18',
            'ikzOkpdSubclass' => '1',
            'ikzOkpdGroup' => '1',
            'ikzKvr' => '244',
            'etpName' => 'АО «Сбербанк-АСТ»',
            'etpUrl' => 'https://www.sberbank-ast.ru',
            'contactPersonName' => 'Иванов И. И.',
            'contactPersonEmail' => 'old@example.invalid',
            'ikz' => '252410001365041010100100020011811244',
            'etpNumber' => 'ETP-99',
        ],
    ], JSON_THROW_ON_ERROR);

    $decoded = $codec->decode($legacy14);
    expect($decoded)->toBeInstanceOf(EisDetailExtension::class)
        ->and($decoded->ikzYear)->toBe(25)
        ->and($decoded->ikz)->toBe('252410001365041010100100020011811244')
        ->and($decoded->registryGuid)->toBeNull()
        ->and($decoded->hasCommonInfo)->toBeFalse()
        ->and($decoded->bidSecurityRequired)->toBeNull()
        ->and($decoded->advantages)->toBeNull()
        ->and($decoded->printFormUrls)->toBeNull();

    // Сырые JSON-массивы из prc_revisions.snapshot['extension'] (как читает HeadSnapshot::make()) тоже поддерживаются.
    $revisionSnapshot = json_encode([
        'type' => EisDetailExtension::class,
        'value' => [
            'ikz' => '252410001365041010100100020011811244',
            'advantages' => ['СМП'],
            'nationalRegime' => [['code' => 'SUBJ_SMP', 'name' => 'СМП']],
        ],
    ], JSON_THROW_ON_ERROR);
    $withArrays = $codec->decode($revisionSnapshot);
    expect($withArrays)->toBeInstanceOf(EisDetailExtension::class)
        ->and($withArrays->advantages)->toBe(['СМП'])
        ->and($withArrays->nationalRegime)->toBe([['code' => 'SUBJ_SMP', 'name' => 'СМП']]);

    // Неизвестный ключ по-прежнему отклоняется.
    $unknownKey = json_encode([
        'type' => EisDetailExtension::class,
        'value' => ['ikzYear' => 25, 'unexpectedField' => 'boom'],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $codec->decode($unknownKey))->toThrow(InvalidArgumentException::class, 'Detail fields mismatch.');

    // Вложенный type-envelope внутри сырого массива запрещён.
    $nestedEnvelope = json_encode([
        'type' => EisDetailExtension::class,
        'value' => ['advantages' => [['type' => 'stdClass', 'value' => []]]],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $codec->decode($nestedEnvelope))->toThrow(InvalidArgumentException::class);

    // Несовпадение типа поля по-прежнему отклоняется.
    $wrongType = json_encode([
        'type' => EisDetailExtension::class,
        'value' => ['bidSecurityRequired' => 'true'],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $codec->decode($wrongType))->toThrow(InvalidArgumentException::class, 'Invalid detail field type.');
});

test('миграция nullable-флагов prc_eis_details корректно откатывается down() и накатывается обратно up()', function (): void {
    $procurement = Procurement::factory()->create();
    DB::table('prc_eis_details')->insert([
        'procurement_id' => $procurement->id,
        'bid_security_required' => null,
        'performance_security_required' => true,
        'is_smp_only' => null,
        'anti_dumping_applied' => false,
        'treasury_support' => null,
    ]);

    $migration = require base_path('database/migrations/2026_12_21_100000_prc_eis_details_nullable_booleans.php');
    $migration->down();

    $afterDown = DB::table('prc_eis_details')->where('procurement_id', $procurement->id)->first();
    expect($afterDown->bid_security_required)->toBeFalse()
        ->and($afterDown->performance_security_required)->toBeTrue()
        ->and($afterDown->is_smp_only)->toBeFalse()
        ->and($afterDown->anti_dumping_applied)->toBeFalse()
        ->and($afterDown->treasury_support)->toBeFalse();

    $columnsDown = DB::select(
        "SELECT column_name, is_nullable, column_default FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'prc_eis_details'
           AND column_name IN ('bid_security_required','performance_security_required','is_smp_only','anti_dumping_applied','treasury_support')
         ORDER BY column_name"
    );
    foreach ($columnsDown as $column) {
        expect($column->is_nullable)->toBe('NO')
            ->and($column->column_default)->toBe('false');
    }

    $migration->up();

    $columnsUp = DB::select(
        "SELECT column_name, is_nullable, column_default FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'prc_eis_details'
           AND column_name IN ('bid_security_required','performance_security_required','is_smp_only','anti_dumping_applied','treasury_support')
         ORDER BY column_name"
    );
    foreach ($columnsUp as $column) {
        expect($column->is_nullable)->toBe('YES')
            ->and($column->column_default)->toBeNull();
    }
});
