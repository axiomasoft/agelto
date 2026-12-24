<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Details\CommonInfoSnapshot;
use App\Dto\Procurement\Details\PurchaseItemRowData;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Enums\Procurement\DetailSnapshotStatus;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\PurchaseItem;
use App\Models\Reference\Ktru;
use App\Models\Reference\Okpd2;
use App\Services\Platforms\Eis\Card\CardDomHelper;
use App\Services\Platforms\Eis\Card\CommonInfoParser;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use App\Services\Procurement\Detail\CommonInfoProcessor;

function ktruTestIdentity(string $regNumber = '0338200009125000044'): SourceIdentity
{
    return new SourceIdentity(
        new PlatformCode('eis'),
        new SourceIdentifierType('registry:44fz'),
        new SourceIdentifierValue($regNumber),
    );
}

function htmlWithKtruCharacteristics(string $tbodyHtml, string $totalLabel = 'Итого (2 записей):'): string
{
    return <<<HTML
    <!DOCTYPE html>
    <html lang="ru"><body>
    <section class="blockInfo__section section">
      <span class="section__title">Финансовое обеспечение закупки (всего)</span>
      <table class="blockInfo__table tableBlock">
        <tbody>
          <tr class="tableBlock__row">
            <th>На 2026 год, ₽</th>
          </tr>
          <tr class="tableBlock__row">
            <td>900 000,00</td>
          </tr>
        </tbody>
      </table>
    </section>
    <div class="container" id="positionKTRU">
      <table class="blockInfo__table tableBlock">
        <thead>
          <tr class="tableBlock__row">
            <th class="tableBlock__col tableBlock__col_header"></th>
            <th class="tableBlock__col tableBlock__col_header">Код позиции</th>
            <th class="tableBlock__col tableBlock__col_header">Наименование товара, работы, услуги</th>
            <th class="tableBlock__col tableBlock__col_header">Ед. измерения</th>
            <th class="tableBlock__col tableBlock__col_header">Количество</th>
            <th class="tableBlock__col tableBlock__col_header">Цена за ед., ₽</th>
            <th class="tableBlock__col tableBlock__col_header">Стоимость, ₽</th>
          </tr>
        </thead>
        <tbody class="tableBlock__body">
          {$tbodyHtml}
        </tbody>
        <tfoot class="tableBlock__foot">
          <tr class="tableBlock__row">
            <td colspan="7" class="tableBlock__col tableBlock__col_right">
              <span class="tableBlock__resultTitle">{$totalLabel}</span>
              <span class="cost">900 000,00 ₽</span>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
    </body></html>
    HTML;
}

test('AC-1: HTML CommonInfoParser разбирает характеристики КТРУ (вложенная таблица + плоские строки truInfo с rowspan/colspan) и сохраняет канонический JSON в prc_items.characteristics', function (): void {
    $tbody = <<<'HTML'
    <tr class="tableBlock__row">
      <td class="tableBlock__col">1</td>
      <td class="tableBlock__col">26.20.11.110-00000001</td>
      <td class="tableBlock__col">Ноутбук</td>
      <td class="tableBlock__col">Штука</td>
      <td class="tableBlock__col">10</td>
      <td class="tableBlock__col">85 000,00</td>
      <td class="tableBlock__col">850 000,00</td>
    </tr>
    <tr class="truInfo_101 tableBlock__row" style="display: none">
      <td colspan="7" class="tableBlock__col pt-0">
        <table class="blockInfo__table tableBlock">
          <thead>
            <tr class="tableBlock__row">
              <th class="tableBlock__col tableBlock__col_header">Код характеристики</th>
              <th class="tableBlock__col tableBlock__col_header">Наименование характеристики</th>
              <th class="tableBlock__col tableBlock__col_header">Тип характеристики</th>
              <th class="tableBlock__col tableBlock__col_header">Значение характеристики</th>
              <th class="tableBlock__col tableBlock__col_header">Единица измерения характеристики</th>
              <th class="tableBlock__col tableBlock__col_header">Вид характеристики</th>
              <th class="tableBlock__col tableBlock__col_header">Инструкция по заполнению характеристик в заявке</th>
            </tr>
          </thead>
          <tbody>
            <tr class="tableBlock__row">
              <td class="tableBlock__col">26.20.11.110-00000001-2</td>
              <td class="tableBlock__col">Объем оперативной памяти</td>
              <td class="tableBlock__col">Количественная</td>
              <td class="tableBlock__col">&gt; 8 и ≤ 32</td>
              <td class="tableBlock__col">Гбайт</td>
              <td class="tableBlock__col">Необязательная</td>
              <td class="tableBlock__col">Участник закупки указывает конкретное значение</td>
            </tr>
            <tr class="tableBlock__row">
              <td class="tableBlock__col">26.20.11.110-00000001-1</td>
              <td class="tableBlock__col">Диагональ экрана</td>
              <td class="tableBlock__col">Количественная</td>
              <td class="tableBlock__col">≥ 15,6<br>≤ 17,3</td>
              <td class="tableBlock__col">Дюйм</td>
              <td class="tableBlock__col">Обязательная</td>
              <td class="tableBlock__col">Участник закупки указывает в заявке конкретное значение характеристики</td>
            </tr>
          </tbody>
        </table>
      </td>
    </tr>
    <tr class="tableBlock__row">
      <td class="tableBlock__col">2</td>
      <td class="tableBlock__col">26.20.16.110-00000005</td>
      <td class="tableBlock__col">Мышь компьютерная</td>
      <td class="tableBlock__col">Штука</td>
      <td class="tableBlock__col">50</td>
      <td class="tableBlock__col">1 000,00</td>
      <td class="tableBlock__col">50 000,00</td>
    </tr>
    <tr class="truInfo_102 tableBlock__row" style="display: none">
      <td class="tableBlock__col pt-0"></td>
      <td class="tableBlock__col tableBlock__col_header" colspan="2">Наименование характеристики</td>
      <td class="tableBlock__col tableBlock__col_header">Значение характеристики</td>
      <td class="tableBlock__col tableBlock__col_header">Единица измерения характеристики</td>
      <td class="tableBlock__col tableBlock__col_header" colspan="2">Инструкция по заполнению характеристик в заявке</td>
    </tr>
    <tr class="truInfo_102 tableBlock__row" style="display: none">
      <td class="tableBlock__col pt-0"></td>
      <td class="tableBlock__col" colspan="2" rowspan="2">Цвет корпуса</td>
      <td class="tableBlock__col">Черный</td>
      <td class="tableBlock__col" rowspan="2">-</td>
      <td class="tableBlock__col" colspan="2" rowspan="2">Значение характеристики не может изменяться участником закупки</td>
    </tr>
    <tr class="truInfo_102 tableBlock__row" style="display: none">
      <td class="tableBlock__col pt-0"></td>
      <td class="tableBlock__col">Серый</td>
    </tr>
    HTML;

    $snapshot = app(CommonInfoParser::class)->parse(htmlWithKtruCharacteristics($tbody), strict: true);
    expect($snapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and($snapshot->commonInfo->items)->toHaveCount(2);

    $procurement = Procurement::factory()->create();
    app(CommonInfoProcessor::class)->process($procurement, $snapshot);

    $items = PurchaseItem::query()
        ->where('procurement_id', $procurement->id)
        ->orderBy('position_number')
        ->get();

    expect($items)->toHaveCount(2);

    $laptopChars = json_decode((string) $items[0]->characteristics, true, 32, JSON_THROW_ON_ERROR);
    expect($laptopChars)->toBe([
        'schema' => CardDomHelper::KTRU_CHARACTERISTICS_SCHEMA,
        'items' => [
            [
                'code' => '26.20.11.110-00000001-1',
                'name' => 'Диагональ экрана',
                'value_type' => 'quantitative',
                'values' => [],
                'min' => '15.6',
                'min_inclusive' => true,
                'max' => '17.3',
                'max_inclusive' => true,
                'unit' => 'Дюйм',
                'mandatory' => true,
                'filling_instruction' => 'Участник закупки указывает в заявке конкретное значение характеристики',
            ],
            [
                'code' => '26.20.11.110-00000001-2',
                'name' => 'Объем оперативной памяти',
                'value_type' => 'quantitative',
                'values' => [],
                'min' => '8',
                'min_inclusive' => false,
                'max' => '32',
                'max_inclusive' => true,
                'unit' => 'Гбайт',
                'mandatory' => false,
                'filling_instruction' => 'Участник закупки указывает конкретное значение',
            ],
        ],
    ]);

    $mouseChars = json_decode((string) $items[1]->characteristics, true, 32, JSON_THROW_ON_ERROR);
    expect($mouseChars)->toBe([
        'schema' => CardDomHelper::KTRU_CHARACTERISTICS_SCHEMA,
        'items' => [
            [
                'code' => null,
                'name' => 'Цвет корпуса',
                'value_type' => 'qualitative',
                'values' => ['Серый', 'Черный'],
                'min' => null,
                'min_inclusive' => null,
                'max' => null,
                'max_inclusive' => null,
                'unit' => null,
                'mandatory' => null,
                'filling_instruction' => 'Значение характеристики не может изменяться участником закупки',
            ],
        ],
    ]);
});

test('AC-1: XML 44-ФЗ EisXmlNoticeParser разбирает позиции и характеристики КТРУ (rangeSet, valueSet, qualityDescription, mandatory, instruction) и пишет в prc_items.characteristics', function (): void {
    $xml = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <ns2:export xmlns:ns2="http://zakupki.gov.ru/oos/export/1" xmlns="http://zakupki.gov.ru/oos/EPtypes/1">
      <epNotificationEF2020>
        <commonInfo>
          <purchaseNumber>0338200009125000044</purchaseNumber>
          <purchaseObjectInfo>Поставка ноутбуков и комплектующих</purchaseObjectInfo>
        </commonInfo>
        <notificationInfo>
          <contractConditionsInfo>
            <maxPriceInfo><maxPrice>900000.00</maxPrice></maxPriceInfo>
          </contractConditionsInfo>
          <purchaseObjectsInfo>
            <notDrugPurchaseObjectsInfo>
              <purchaseObject>
                <KTRU>
                  <code>26.20.11.110-00000001</code>
                  <name>Ноутбук</name>
                  <characteristics>
                    <characteristicsUsingReferenceInfo>
                      <code>26.20.11.110-00000001-1</code>
                      <name>Диагональ экрана</name>
                      <type>2</type>
                      <kind>1</kind>
                      <values>
                        <value>
                          <OKEI>
                            <code>039</code>
                            <nationalCode>дюйм</nationalCode>
                            <name>Дюйм</name>
                          </OKEI>
                          <rangeSet>
                            <valueRange>
                              <minMathNotation>greaterOrEqual</minMathNotation>
                              <min>15.60</min>
                              <maxMathNotation>lessOrEqual</maxMathNotation>
                              <max>17.3</max>
                            </valueRange>
                          </rangeSet>
                        </value>
                      </values>
                      <characteristicsFillingInstruction>
                        <code>1</code>
                        <name>Участник закупки указывает в заявке конкретное значение характеристики</name>
                      </characteristicsFillingInstruction>
                    </characteristicsUsingReferenceInfo>
                    <characteristicsUsingReferenceInfo>
                      <code>26.20.11.110-00000001-2</code>
                      <name>Объем накопителя</name>
                      <type>2</type>
                      <kind>2</kind>
                      <values>
                        <value>
                          <OKEI><name>Гбайт</name></OKEI>
                          <valueSet>
                            <concreteValue>512</concreteValue>
                            <concreteValue>1024</concreteValue>
                          </valueSet>
                        </value>
                      </values>
                    </characteristicsUsingReferenceInfo>
                    <characteristicsUsingTextForm>
                      <name>Материал корпуса</name>
                      <type>1</type>
                      <isRequired>true</isRequired>
                      <values>
                        <value>
                          <qualityDescription>Алюминий</qualityDescription>
                        </value>
                        <value>
                          <qualityDescription>Магниевый сплав</qualityDescription>
                        </value>
                      </values>
                      <characteristicsFillingInstruction>
                        <name>Допускается выбор любого указанного материала</name>
                      </characteristicsFillingInstruction>
                    </characteristicsUsingTextForm>
                  </characteristics>
                </KTRU>
                <name>Ноутбук офисный</name>
                <OKEI>
                  <code>796</code>
                  <nationalCode>шт</nationalCode>
                  <name>Штука</name>
                </OKEI>
                <price>85000.00</price>
                <quantity><value>10</value></quantity>
                <sum>850000.00</sum>
              </purchaseObject>
              <purchaseObject>
                <OKPD2>
                  <code>26.20.16.110</code>
                  <name>Устройства ввода</name>
                </OKPD2>
                <name>Кабель питания без характеристик</name>
                <OKEI><name>Штука</name></OKEI>
                <price>500.00</price>
                <quantity><value>100</value></quantity>
                <sum>50000.00</sum>
              </purchaseObject>
            </notDrugPurchaseObjectsInfo>
          </purchaseObjectsInfo>
        </notificationInfo>
      </epNotificationEF2020>
    </ns2:export>
    XML;

    $parsed = (new EisXmlNoticeParser)->parse($xml, ktruTestIdentity());
    expect($parsed)->not->toBeNull()
        ->and($parsed['itemsComplete'])->toBeTrue()
        ->and($parsed['commonInfo']->items)->toHaveCount(2);

    $procurement = Procurement::factory()->create();
    $snapshot = new CommonInfoSnapshot(
        status: DetailSnapshotStatus::Complete,
        commonInfo: $parsed['commonInfo'],
        itemsComplete: $parsed['itemsComplete'],
        financingComplete: false,
    );
    app(CommonInfoProcessor::class)->process($procurement, $snapshot);

    $dbItems = PurchaseItem::query()
        ->where('procurement_id', $procurement->id)
        ->orderBy('position_number')
        ->get();

    expect($dbItems)->toHaveCount(2)
        ->and($dbItems[0]->name)->toBe('Ноутбук офисный')
        ->and($dbItems[0]->classifier_code)->toBe('26.20.11.110')
        ->and($dbItems[1]->name)->toBe('Кабель питания без характеристик')
        ->and($dbItems[1]->characteristics)->toBeNull();

    $decoded = json_decode((string) $dbItems[0]->characteristics, true, 32, JSON_THROW_ON_ERROR);
    expect($decoded)->toBe([
        'schema' => CardDomHelper::KTRU_CHARACTERISTICS_SCHEMA,
        'items' => [
            [
                'code' => '26.20.11.110-00000001-1',
                'name' => 'Диагональ экрана',
                'value_type' => 'quantitative',
                'values' => [],
                'min' => '15.6',
                'min_inclusive' => true,
                'max' => '17.3',
                'max_inclusive' => true,
                'unit' => 'Дюйм',
                'mandatory' => true,
                'filling_instruction' => 'Участник закупки указывает в заявке конкретное значение характеристики',
            ],
            [
                'code' => '26.20.11.110-00000001-2',
                'name' => 'Объем накопителя',
                'value_type' => 'quantitative',
                'values' => ['512', '1024'],
                'min' => null,
                'min_inclusive' => null,
                'max' => null,
                'max_inclusive' => null,
                'unit' => 'Гбайт',
                'mandatory' => false,
                'filling_instruction' => null,
            ],
            [
                'code' => null,
                'name' => 'Материал корпуса',
                'value_type' => 'qualitative',
                'values' => ['Алюминий', 'Магниевый сплав'],
                'min' => null,
                'min_inclusive' => null,
                'max' => null,
                'max_inclusive' => null,
                'unit' => null,
                'mandatory' => true,
                'filling_instruction' => 'Допускается выбор любого указанного материала',
            ],
        ],
    ]);
});

test('Негатив: позиция без таблицы характеристик КТРУ оставляет characteristics = null (НЕ пустой JSON)', function (): void {
    // 1. HTML с обычной позицией и только строкой заказчика в truInfo_1
    $tbody = <<<'HTML'
    <tr class="tableBlock__row">
      <td class="tableBlock__col">1</td>
      <td class="tableBlock__col">43.21.10.110</td>
      <td class="tableBlock__col">Электромонтажные работы</td>
      <td class="tableBlock__col">Условная единица</td>
      <td class="tableBlock__col">1</td>
      <td class="tableBlock__col">900 000,00</td>
      <td class="tableBlock__col">900 000,00</td>
    </tr>
    <tr class="truInfo_1 tableBlock__row" style="display: none">
      <td colspan="4" class="tableBlock__col tableBlock__col_header">МКУ «Отдел строительства»</td>
      <td class="tableBlock__col">1</td>
      <td colspan="2"></td>
    </tr>
    HTML;

    $htmlSnapshot = app(CommonInfoParser::class)->parse(htmlWithKtruCharacteristics($tbody, 'Итого (1 запись):'), strict: true);
    expect($htmlSnapshot->status)->toBe(DetailSnapshotStatus::Complete)
        ->and($htmlSnapshot->commonInfo->items)->toHaveCount(1)
        ->and($htmlSnapshot->commonInfo->items[0]->characteristics)->toBeNull();

    // 2. HTML с пустой таблицей характеристик (только шапка без строк)
    $emptyCharTbody = <<<'HTML'
    <tr class="tableBlock__row">
      <td class="tableBlock__col">1</td>
      <td class="tableBlock__col">43.21.10.110-00000001</td>
      <td class="tableBlock__col">Работы без строк характеристик</td>
      <td class="tableBlock__col">Штука</td>
      <td class="tableBlock__col">1</td>
      <td class="tableBlock__col">900 000,00</td>
      <td class="tableBlock__col">900 000,00</td>
    </tr>
    <tr class="truInfo_2 tableBlock__row" style="display: none">
      <td colspan="7">
        <table class="tableBlock">
          <thead><tr><th>Наименование характеристики</th><th>Значение характеристики</th></tr></thead>
          <tbody></tbody>
        </table>
      </td>
    </tr>
    HTML;

    $emptyHtmlSnapshot = app(CommonInfoParser::class)->parse(htmlWithKtruCharacteristics($emptyCharTbody, 'Итого (1 запись):'), strict: true);
    expect($emptyHtmlSnapshot->commonInfo->items[0]->characteristics)->toBeNull();

    // 3. Сохранение в БД оставляет SQL NULL
    $procurement = Procurement::factory()->create();
    app(CommonInfoProcessor::class)->process($procurement, $htmlSnapshot);
    $saved = PurchaseItem::query()->where('procurement_id', $procurement->id)->sole();
    expect($saved->characteristics)->toBeNull();
});

test('Негатив: неполные/частичные XML-узлы характеристик не роняют парсинг всей позиции', function (): void {
    $xml = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <epNotificationEF2020>
      <commonInfo>
        <purchaseNumber>0338200009125000044</purchaseNumber>
        <purchaseObjectInfo>Поставка приборов</purchaseObjectInfo>
      </commonInfo>
      <notificationInfo>
        <contractConditionsInfo>
          <maxPriceInfo><maxPrice>100000.00</maxPrice></maxPriceInfo>
        </contractConditionsInfo>
        <purchaseObjectsInfo>
          <notDrugPurchaseObjectsInfo>
            <purchaseObject>
              <KTRU>
                <code>26.51.43.110-00000001</code>
                <name>Мультиметр</name>
                <characteristics>
                  <characteristicsUsingReferenceInfo>
                    <code>BROKEN-NO-NAME</code>
                  </characteristicsUsingReferenceInfo>
                  <characteristicsUsingReferenceInfo>
                    <name>Частичная характеристика</name>
                    <values>
                      <value>
                        <rangeSet>
                          <valueRange>
                            <min>not-a-number</min>
                            <maxMathNotation>less</maxMathNotation>
                            <max>1000</max>
                          </valueRange>
                        </rangeSet>
                      </value>
                    </values>
                  </characteristicsUsingReferenceInfo>
                  <characteristicsUsingTextForm>
                    <name></name>
                    <values><value><qualityDescription>Игнорируется без имени</qualityDescription></value></values>
                  </characteristicsUsingTextForm>
                </characteristics>
              </KTRU>
              <name>Мультиметр цифровой</name>
              <price>25000.00</price>
              <quantity><value>4</value></quantity>
              <sum>100000.00</sum>
            </purchaseObject>
            <purchaseObject>
              <KTRU>
                <code>26.51.43.110-00000002</code>
                <name>Щуп</name>
                <characteristics>
                  <characteristicsUsingReferenceInfo>
                    <code>ONLY-BROKEN</code>
                  </characteristicsUsingReferenceInfo>
                </characteristics>
              </KTRU>
              <name>Щуп измерительный</name>
              <price>1000.00</price>
              <quantity><value>10</value></quantity>
              <sum>10000.00</sum>
            </purchaseObject>
          </notDrugPurchaseObjectsInfo>
        </purchaseObjectsInfo>
      </notificationInfo>
    </epNotificationEF2020>
    XML;

    $parsed = (new EisXmlNoticeParser)->parse($xml, ktruTestIdentity());
    expect($parsed)->not->toBeNull()
        ->and($parsed['itemsComplete'])->toBeTrue()
        ->and($parsed['commonInfo']->items)->toHaveCount(2);

    $first = $parsed['commonInfo']->items[0];
    $decoded = json_decode((string) $first->characteristics, true, 32, JSON_THROW_ON_ERROR);
    expect($decoded['schema'])->toBe(CardDomHelper::KTRU_CHARACTERISTICS_SCHEMA)
        ->and($decoded['items'])->toHaveCount(1)
        ->and($decoded['items'][0]['name'])->toBe('Частичная характеристика')
        ->and($decoded['items'][0]['min'])->toBeNull()
        ->and($decoded['items'][0]['min_inclusive'])->toBeNull()
        ->and($decoded['items'][0]['max'])->toBe('1000')
        ->and($decoded['items'][0]['max_inclusive'])->toBeFalse();

    // Позиция, где все узлы характеристик оказались битыми, не падает и получает characteristics = null
    $second = $parsed['commonInfo']->items[1];
    expect($second->name)->toBe('Щуп измерительный')
        ->and($second->characteristics)->toBeNull();
});

test('Негатив: старый снимок PurchaseItemRowData декодируется DetailValueCodec без ошибок и новый round-trip сохраняет characteristics', function (): void {
    $codec = new DetailValueCodec(EisDetailExtension::class);

    // 1. Исторический снимок PurchaseItemRowData без ключа characteristics
    $legacyWithoutKey = json_encode([
        'type' => PurchaseItemRowData::class,
        'value' => [
            'positionNumber' => 1,
            'name' => 'Старая позиция',
            'classifierScheme' => 'okpd2',
            'classifierCodeOkpd2' => '18.11.10.000',
            'classifierCodeKtru' => null,
            'unit' => 'Штука',
            'quantity' => '2',
            'unitPrice' => '100.00',
            'totalCost' => '200.00',
        ],
    ], JSON_THROW_ON_ERROR);

    $decodedLegacy = $codec->decode($legacyWithoutKey);
    expect($decodedLegacy)->toBeInstanceOf(PurchaseItemRowData::class)
        ->and($decodedLegacy->positionNumber)->toBe(1)
        ->and($decodedLegacy->name)->toBe('Старая позиция')
        ->and($decodedLegacy->characteristics)->toBeNull();

    // 2. Исторический снимок с characteristics = null
    $legacyWithNull = new PurchaseItemRowData(
        positionNumber: 2,
        name: 'Позиция без характеристик',
        characteristics: null,
        classifierScheme: 'okpd2',
        classifierCodeOkpd2: '18.11.10.000',
        classifierCodeKtru: null,
        unit: 'Штука',
        quantity: '1',
        unitPrice: '50.00',
        totalCost: '50.00',
    );
    expect($codec->decode($codec->encode($legacyWithNull)))->toEqual($legacyWithNull);

    // 3. Новый снимок с каноническим JSON характеристик
    $canonicalJson = CardDomHelper::encodeKtruCharacteristics([
        [
            'code' => 'C-1',
            'name' => 'Мощность',
            'min' => '100',
            'min_inclusive' => true,
            'max' => '200',
            'max_inclusive' => true,
            'unit' => 'Вт',
            'mandatory' => true,
        ],
    ]);
    $withChars = new PurchaseItemRowData(
        positionNumber: 3,
        name: 'Светильник',
        characteristics: $canonicalJson,
        classifierScheme: 'okpd2',
        classifierCodeOkpd2: '27.40.25.120',
        classifierCodeKtru: '27.40.25.120-00000001',
        unit: 'Штука',
        quantity: '10',
        unitPrice: '1500.00',
        totalCost: '15000.00',
    );
    $roundTripped = $codec->decode($codec->encode($withChars));
    expect($roundTripped)->toEqual($withChars)
        ->and($roundTripped->characteristics)->toBe($canonicalJson);

    // 4. Неизвестные поля по-прежнему отклоняются
    $unknownField = json_encode([
        'type' => PurchaseItemRowData::class,
        'value' => [
            'positionNumber' => 1,
            'name' => 'Bad',
            'characteristics' => null,
            'classifierScheme' => 'okpd2',
            'classifierCodeOkpd2' => '18.11.10.000',
            'classifierCodeKtru' => null,
            'unit' => null,
            'quantity' => null,
            'unitPrice' => null,
            'totalCost' => null,
            'extraBadKey' => 'boom',
        ],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $codec->decode($unknownField))->toThrow(InvalidArgumentException::class, 'Detail fields mismatch.');
});

test('Идемпотентность: повторный CommonInfoProcessor и перестановка характеристик дают идентичный канонический JSON в prc_items.characteristics', function (): void {
    $xmlOrderA = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <epNotificationEF2020>
      <commonInfo>
        <purchaseNumber>0338200009125000044</purchaseNumber>
        <purchaseObjectInfo>Поставка светильников</purchaseObjectInfo>
      </commonInfo>
      <notificationInfo>
        <contractConditionsInfo><maxPriceInfo><maxPrice>50000.00</maxPrice></maxPriceInfo></contractConditionsInfo>
        <purchaseObjectsInfo>
          <notDrugPurchaseObjectsInfo>
            <purchaseObject>
              <KTRU>
                <code>27.40.25.120-00000001</code>
                <name>Светильник</name>
                <characteristics>
                  <characteristicsUsingReferenceInfo>
                    <code>27.40.25.120-00000001-2</code>
                    <name>Цветовая температура</name>
                    <type>2</type>
                    <kind>1</kind>
                    <values><value><OKEI><name>К</name></OKEI><valueSet><concreteValue>5000</concreteValue><concreteValue>4000</concreteValue></valueSet></value></values>
                  </characteristicsUsingReferenceInfo>
                  <characteristicsUsingReferenceInfo>
                    <code>27.40.25.120-00000001-1</code>
                    <name>Мощность</name>
                    <type>2</type>
                    <kind>1</kind>
                    <values><value><OKEI><name>Вт</name></OKEI><rangeSet><valueRange><minMathNotation>greaterOrEqual</minMathNotation><min>36.00</min><maxMathNotation>lessOrEqual</maxMathNotation><max>40.0</max></valueRange></rangeSet></value></values>
                  </characteristicsUsingReferenceInfo>
                </characteristics>
              </KTRU>
              <name>Светильник светодиодный</name>
              <price>5000.00</price>
              <quantity><value>10</value></quantity>
              <sum>50000.00</sum>
            </purchaseObject>
          </notDrugPurchaseObjectsInfo>
        </purchaseObjectsInfo>
      </notificationInfo>
    </epNotificationEF2020>
    XML;

    $xmlOrderB = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <epNotificationEF2020>
      <commonInfo>
        <purchaseNumber>0338200009125000044</purchaseNumber>
        <purchaseObjectInfo>Поставка светильников</purchaseObjectInfo>
      </commonInfo>
      <notificationInfo>
        <contractConditionsInfo><maxPriceInfo><maxPrice>50000.00</maxPrice></maxPriceInfo></contractConditionsInfo>
        <purchaseObjectsInfo>
          <notDrugPurchaseObjectsInfo>
            <purchaseObject>
              <KTRU>
                <code>27.40.25.120-00000001</code>
                <name>Светильник</name>
                <characteristics>
                  <characteristicsUsingReferenceInfo>
                    <code>27.40.25.120-00000001-1</code>
                    <name>Мощность</name>
                    <type>2</type>
                    <kind>1</kind>
                    <values><value><OKEI><name>Вт</name></OKEI><rangeSet><valueRange><minMathNotation>greaterOrEqual</minMathNotation><min>36</min><maxMathNotation>lessOrEqual</maxMathNotation><max>40</max></valueRange></rangeSet></value></values>
                  </characteristicsUsingReferenceInfo>
                  <characteristicsUsingReferenceInfo>
                    <code>27.40.25.120-00000001-2</code>
                    <name>Цветовая температура</name>
                    <type>2</type>
                    <kind>1</kind>
                    <values><value><OKEI><name>К</name></OKEI><valueSet><concreteValue>4000</concreteValue><concreteValue>5000</concreteValue></valueSet></value></values>
                  </characteristicsUsingReferenceInfo>
                </characteristics>
              </KTRU>
              <name>Светильник светодиодный</name>
              <price>5000.00</price>
              <quantity><value>10</value></quantity>
              <sum>50000.00</sum>
            </purchaseObject>
          </notDrugPurchaseObjectsInfo>
        </purchaseObjectsInfo>
      </notificationInfo>
    </epNotificationEF2020>
    XML;

    $parser = new EisXmlNoticeParser;
    $parsedA = $parser->parse($xmlOrderA, ktruTestIdentity());
    $parsedB = $parser->parse($xmlOrderB, ktruTestIdentity());

    expect($parsedA['commonInfo']->items[0]->characteristics)
        ->not->toBeNull()
        ->toBe($parsedB['commonInfo']->items[0]->characteristics);

    $procurement = Procurement::factory()->create();
    $processor = app(CommonInfoProcessor::class);

    $snapshotA = new CommonInfoSnapshot(DetailSnapshotStatus::Complete, $parsedA['commonInfo'], itemsComplete: true, financingComplete: false);
    $snapshotB = new CommonInfoSnapshot(DetailSnapshotStatus::Complete, $parsedB['commonInfo'], itemsComplete: true, financingComplete: false);

    $processor->process($procurement, $snapshotA);
    $firstSaved = PurchaseItem::query()->where('procurement_id', $procurement->id)->sole()->characteristics;

    $processor->process($procurement, $snapshotB);
    $rows = PurchaseItem::query()->where('procurement_id', $procurement->id)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->characteristics)->toBe($firstSaved);
});

test('полный код КТРУ переживает checkpoint без справочника, обе связи достраиваются без повторного чтения ЕИС', function (): void {
    $html = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/common-info.html'));
    $code = '18.11.10.000-00000009';
    $snapshot = app(CommonInfoParser::class)->parse(str_replace('18.11.10.000', $code, $html));
    $codec = new DetailValueCodec;
    $row = $snapshot->commonInfo->items[0];
    expect($codec->decode($codec->encode($row))->classifierFields)->toBe(['common-info.positionKTRU.code' => [$code]]);

    $procurement = Procurement::factory()->create();
    app(CommonInfoProcessor::class)->process($procurement, $snapshot);
    $item = PurchaseItem::query()->where('procurement_id', $procurement->id)->sole();
    $original = $item->classifier_evidence;
    expect($item->okpd2_ref_id)->toBeNull()
        ->and($item->ktru_ref_id)->toBeNull()
        ->and($item->classifier_code)->toBe('18.11.10.000')
        ->and($original['fields']['common-info.positionKTRU.code'])->toBe([$code])
        ->and($original['ktru'])->toBe($code);

    $okpd = Okpd2::factory()->create(['code' => '18.11.10.000']);
    $ktru = Ktru::factory()->create(['code' => $code, 'okpd2_code' => $okpd->code]);
    $args = ['--after' => $item->id - 1, '--limit' => 1];
    $this->artisan('ref:link-item-classifiers', $args)->expectsOutputToContain('"matched":2')->assertSuccessful();
    expect($item->refresh()->ktru_ref_id)->toBeNull()->and($item->okpd2_ref_id)->toBeNull();
    $args['--apply'] = true;
    $this->artisan('ref:link-item-classifiers', $args)->expectsOutputToContain('"matched":2')->assertSuccessful();
    $this->artisan('ref:link-item-classifiers', $args)->expectsOutputToContain('"matched":0')->assertSuccessful();
    expect($item->refresh()->ktru_ref_id)->toBe($ktru->id)
        ->and($item->okpd2_ref_id)->toBe($okpd->id)
        ->and($item->classifier_evidence)->toBe($original);
});

test('пустая ячейка и составное поле HTML не теряют позицию и не получают ложный ОКПД2', function (string $cell, array $lines, ?string $projection): void {
    $html = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/common-info.html'));
    $snapshot = app(CommonInfoParser::class)->parse(str_replace('18.11.10.000', $cell, $html));
    Okpd2::factory()->create(['code' => '18.11.10.000']);
    $procurement = Procurement::factory()->create();
    app(CommonInfoProcessor::class)->process($procurement, $snapshot);
    $item = PurchaseItem::query()->where('procurement_id', $procurement->id)->sole();
    expect($item->okpd2_ref_id)->toBeNull()
        ->and($item->ktru_ref_id)->toBeNull()
        ->and($item->classifier_code)->toBe($projection)
        ->and($item->classifier_evidence['fields']['common-info.positionKTRU.code'])->toBe($lines);
})->with([
    'пустое поле' => ['', [], null],
    'два кода' => ['18.11.10.000-00000001<br>99.88.77.555', ['18.11.10.000-00000001', '99.88.77.555'], '18.11.10.000-00000001 99.88.77.555'],
    'неизвестный суффикс' => ['18.11.10.000-ABC', ['18.11.10.000-ABC'], '18.11.10.000-ABC'],
    'длинное значение' => [str_repeat('12.34.56.789 ', 200), [trim(str_repeat('12.34.56.789 ', 200))], null],
]);

test('XML сохраняет все коды позиции и источник каждого поля без выбора первого из нескольких ОКПД2', function (): void {
    $xml = <<<'XML'
    <epNotificationEF2020>
      <commonInfo>
        <purchaseNumber>0338200009125000044</purchaseNumber>
        <purchaseObjectInfo>Комплект</purchaseObjectInfo>
      </commonInfo>
      <notificationInfo><purchaseObjectsInfo><purchaseObject>
        <name>Поставка комплекта</name>
        <OKPD2><code>18.11.10.000</code></OKPD2>
        <OKPD2><code>43.21.10.110</code></OKPD2>
        <KTRU><code>18.11.10.000-00000011</code></KTRU>
        <OKEI><code>796</code><nationalCode>шт</nationalCode><name>Штука</name></OKEI>
      </purchaseObject></purchaseObjectsInfo></notificationInfo>
    </epNotificationEF2020>
    XML;
    $parsed = (new EisXmlNoticeParser)->parse($xml, ktruTestIdentity());
    expect($parsed['itemsComplete'])->toBeTrue();
    $procurement = Procurement::factory()->create();
    Okpd2::factory()->create(['code' => '18.11.10.000']);
    app(CommonInfoProcessor::class)->process($procurement, new CommonInfoSnapshot(
        status: DetailSnapshotStatus::Complete,
        commonInfo: $parsed['commonInfo'],
        itemsComplete: $parsed['itemsComplete'],
        financingComplete: false,
    ));
    $item = PurchaseItem::query()->where('procurement_id', $procurement->id)->sole();
    $fields = $item->classifier_evidence['fields'];
    expect($fields['xml.OKPD2.code'])->toBe(['18.11.10.000', '43.21.10.110'])
        ->and($fields['xml.KTRU.code'])->toBe(['18.11.10.000-00000011'])
        ->and($fields['xml.OKEI.code'])->toBe(['796'])
        ->and($fields['xml.OKEI.nationalCode'])->toBe(['шт'])
        ->and($item->unit)->toBe('Штука')
        ->and($item->okpd2_ref_id)->toBeNull()
        ->and($item->ktru_ref_id)->toBeNull();
});

test('КТРУ пропускает неполный заголовок и продолжение без ключа, читает последнюю строку', function (): void {
    $body = <<<'HTML'
    <tr class="tableBlock__row">
      <td>1</td><td>26.20.11.110-00000001</td><td>Ноутбук</td><td>Штука</td><td>1</td><td>900000</td><td>900000</td>
    </tr>
    <tr class="truInfo_1"><th>Характеристика</th></tr>
    <tr class="truInfo_1"><td>Лишняя</td><td>Нет</td></tr>
    <tr class="truInfo_1"><th>Характеристика</th><th>Значение</th></tr>
    <tr class="truInfo_1"><td></td><td>Чужое</td></tr>
    <tr class="truInfo_1"><td>Цвет</td></tr>
    <tr class="truInfo_1"><td></td><td>Серый</td></tr>
    HTML;
    $snapshot = app(CommonInfoParser::class)->parse(htmlWithKtruCharacteristics($body, 'Итого (1 запись):'), strict: true);
    expect($snapshot->commonInfo->items)->toHaveCount(1);
    $parsed = json_decode($snapshot->commonInfo->items[0]->characteristics, true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($parsed['items'], 'name'))->toBe(['Цвет'])
        ->and($parsed['items'][0]['values'])->toBe(['Серый']);
});
