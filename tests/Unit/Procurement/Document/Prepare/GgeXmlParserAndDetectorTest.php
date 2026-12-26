<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Tracks\Native\GgeEstimateMapper;
use App\Services\Procurement\Prepare\Gge\GgeXmlParser;
use App\Services\Procurement\Prepare\NativeEstimateFormatDetector;

function nativeEstimateFile(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'native_estimate_');
    if ($path === false || file_put_contents($path, $bytes) === false) {
        throw new RuntimeException('Cannot create native estimate fixture.');
    }

    return $path;
}

test('потоково извлекает секции позиции и работы из выгрузки Минстроя', function (): void {
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod.xsd">
  <Sections>
    <Section Num="1" Name="Земляные работы">
      <Item Prefix="ФЕР" Code="01-01" Name="Разработка грунта" Unit="1000 м2" Quantity="0.00355" QuantityFormula="355/100000" QuantityTotal="0.00355">
        <Cost Num="7"/><Totals><PriceCur>7873.07</PriceCur><PriceBase Value="6000.00"/></Totals>
        <Overheads><PriceCur>200.00</PriceCur></Overheads><Profits><PriceCur>100.00</PriceCur></Profits>
        <Resources><Resource Code="М-1" Name="Материал" Unit="т" Quantity="2" PriceCur="120.00"/></Resources>
      </Item>
      <Work Num="8" Type="volume" Name="Разработка" Unit="м3" Quantity="3" QuantityFormula="1+2">
        <Links><Link Num="7"/></Links><Resources><Resource Code="Т-1" Name="Труд" Quantity="4"/></Resources>
      </Work>
    </Section>
    <Section Num="2" Name="Следующая"><Item Num="9" Name="Позиция"/></Section>
  </Sections>
</Construction>
XML;
    $path = nativeEstimateFile($xml);
    try {
        $parser = new GgeXmlParser;
        $items = iterator_to_array($parser->streamItems($path));
        $parsed = $parser->parse($path);

        expect($items)->toHaveCount(3)
            ->and($parsed['schema_family'])->toBe('gge_bim')
            ->and($parsed['sections'])->toBe([
                ['num' => '1', 'name' => 'Земляные работы'],
                ['num' => '2', 'name' => 'Следующая'],
            ])
            ->and($parsed['items'])->toBe($items)
            ->and($items[0]['num'])->toBe('7')
            ->and($items[0]['price_cur'])->toBe('7873.07')
            ->and($items[0]['price_base'])->toBe('6000.00')
            ->and($items[0]['overheads_price_cur'])->toBe('200.00')
            ->and($items[0]['profits_price_cur'])->toBe('100.00')
            ->and($items[0]['resources'][0]['code'])->toBe('М-1')
            ->and($items[1]['kind'])->toBe('work')
            ->and($items[1]['links'][0]['num'])->toBe('7')
            ->and($items[2]['section_num'])->toBe('2');
    } finally {
        unlink($path);
    }
});

test('распознаёт семейства БИМ РИМ и ВОР по сигнатуре схемы', function (string $schema, string $family): void {
    $xml = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="'.$schema.'">'
        .'<Section Num="1" Name="Раздел"><Work Num="1" Name="Работа"/></Section></Construction>';
    $path = nativeEstimateFile($xml);
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBe($family)
            ->and((new GgeXmlParser)->parse($path)['schema_family'])->toBe($family);
    } finally {
        unlink($path);
    }
})->with([
    ['LocalEstimateBaseIndexMethod.xsd', 'gge_bim'],
    ['LocalEstimateResourceIndexMethod.xsd', 'gge_rim'],
    ['QuantityTakeoff.xsd', 'gge_vor'],
]);

test('распознаёт самостоятельный XML ГРАНД-Сметы по структуре или версии', function (string $xml): void {
    $path = nativeEstimateFile($xml);
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBe('grand_smeta_xml');
    } finally {
        unlink($path);
    }
})->with([
    '<Document><Chapters><Chapter Caption="Глава"/></Chapters></Document>',
    '<Document ProgramVersion="GRAND 2026"/>',
]);

test('распознаёт сигнатуру АРПС в трёх кодировках', function (string $encoding): void {
    $header = '1#АРПС 1.10#';
    $bytes = $encoding === 'UTF-8' ? $header : mb_convert_encoding($header, $encoding, 'UTF-8');
    $path = nativeEstimateFile($bytes);
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBe('arps_1_10');
    } finally {
        unlink($path);
    }
})->with(['UTF-8', 'Windows-1251', 'CP866']);

test('отклоняет DOCTYPE и небезопасные кодировки до разбора XML', function (string $xml): void {
    $path = nativeEstimateFile($xml);
    try {
        expect(fn () => (new GgeXmlParser)->parse($path))->toThrow(RuntimeException::class);
    } finally {
        unlink($path);
    }
})->with([
    '<?xml version="1.0"?><!DOCTYPE Construction [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><Construction><Item Name="&xxe;"/></Construction>',
    '<?xml version="1.0" encoding="UTF-7"?><Construction/>',
    '<?xml version="1.0" encoding="UTF-8"?><Construction>+ADw-script</Construction>',
    "<?xml version=\"1.0\"?><Construction>\x1B</Construction>",
]);

test('не принимает URI-пути и неизвестный формат', function (): void {
    $path = nativeEstimateFile('<Unknown/>');
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBeNull()
            ->and(fn () => (new NativeEstimateFormatDetector)->detect('phar://'.$path))->toThrow(RuntimeException::class)
            ->and(fn () => iterator_to_array((new GgeXmlParser)->streamItems('phar://'.$path)))->toThrow(RuntimeException::class);
    } finally {
        unlink($path);
    }
});

test('читает номер и имя секции из дочерних элементов без загрузки секции целиком', function (): void {
    $xml = '<Construction><Section><Num>3</Num><Name>Монтаж</Name><Item><Cost><Num>5</Num></Cost><Name>Работа</Name></Item></Section></Construction>';
    $path = nativeEstimateFile($xml);
    try {
        $parsed = (new GgeXmlParser)->parse($path);
        expect($parsed['sections'])->toBe([['num' => '3', 'name' => 'Монтаж']])
            ->and($parsed['items'][0]['section_num'])->toBe('3')
            ->and($parsed['items'][0]['section_name'])->toBe('Монтаж')
            ->and($parsed['items'][0]['num'])->toBe('5');
    } finally {
        unlink($path);
    }
});

test('читает разрешённые кодировки XML с кириллицей', function (string $declaration, string $encoding, string $bom): void {
    $xml = '<?xml version="1.0" encoding="'.$declaration.'"?>'
        .'<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="QuantityTakeoff.xsd">'
        .'<Section Num="1" Name="Секция"><Work Num="2" Name="Монтаж"/></Section></Construction>';
    $path = nativeEstimateFile($bom.mb_convert_encoding($xml, $encoding, 'UTF-8'));
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBe('gge_vor')
            ->and((new GgeXmlParser)->parse($path)['items'][0]['name'])->toBe('Монтаж');
    } finally {
        unlink($path);
    }
})->with([
    'UTF-16LE с BOM' => ['UTF-16LE', 'UTF-16LE', "\xFF\xFE"],
    'Windows-1251' => ['windows-1251', 'Windows-1251', ''],
]);

test('не принимает вложенные и закомментированные сигнатуры за корень документа', function (string $xml): void {
    $path = nativeEstimateFile($xml);
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBeNull();
    } finally {
        unlink($path);
    }
})->with([
    '<Other><Construction xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod.xsd"/></Other>',
    '<!-- <Document ProgramVersion="GRAND"/> --><Other/>',
    '<Document><!-- <Chapters/> --></Document>',
]);

test('полностью разбирает MarketAnalysis-1_02.xsd (КАЦ 2023-2026) с Winner не на первом оффере, НДС и сырыми тегами', function (): void {
    // Структура на основе реальных файлов Раздел ПД №12-КА_02-01-01.gge и №12-КА_02-01-03.gge
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-1_02.xsd">
  <ObjectName>Капитальный ремонт помещения кинозала ФОК "Светлогорский"</ObjectName>
  <Resources>
    <Resource SourceNote="manual">
      <Num>5</Num>
      <Name>Акустические минеральные плиты АкуЛайт 1170*610*50 мм</Name>
      <Unit>м2</Unit>
      <CustomTag>Дополнительный тег позиции</CustomTag>
      <CustomNested>
        <Flag>alpha</Flag>
        <Tag>T1</Tag>
        <Tag>T2</Tag>
      </CustomNested>
      <Offer>
        <Code>ТЦ_12.2.05.11_42_4205388864_15.11.2023_01</Code>
        <Name>67981 Акулайт SE</Name>
        <Unit>м2</Unit>
        <OfferDate>2023-11-15</OfferDate>
        <Company>
          <Name>ООО "Гермес-Строй"</Name>
          <KPP>0</KPP>
          <INN>4205388864</INN>
          <StorePlace>Кемерово</StorePlace>
          <Status>2</Status>
        </Company>
        <Region>42</Region>
        <Price>
          <OfferWithVAT>615.00</OfferWithVAT>
          <OfferWithoutVAT>615.00</OfferWithoutVAT>
          <EstimateWithoutVAT>615.00</EstimateWithoutVAT>
        </Price>
        <Winner>false</Winner>
      </Offer>
      <Offer>
        <Code>ТЦ_12.2.05.11_39_390603188372_14.11.2023_01</Code>
        <Name>67981 Акулайт SE</Name>
        <Unit>м2</Unit>
        <OfferDate>2023-11-14</OfferDate>
        <Company>
          <Name>ИП Вольский Е.Н.</Name>
          <KPP>0</KPP>
          <INN>390603188372</INN>
          <StorePlace>Калининград</StorePlace>
          <Status>2</Status>
        </Company>
        <Region>39</Region>
        <Price>
          <OfferWithVAT>585.00</OfferWithVAT>
          <OfferWithoutVAT>585.00</OfferWithoutVAT>
          <EstimateWithoutVAT>585.00</EstimateWithoutVAT>
        </Price>
        <Winner>false</Winner>
      </Offer>
      <Offer Delivery="included">
        <Code>ТЦ_12.2.05.11_42_420508217568_29.10.2023_01</Code>
        <Name>Акустические минеральные плиты АкуЛайт</Name>
        <Unit>м2</Unit>
        <OfferDate>2023-10-29</OfferDate>
        <Company>
          <Name>ИП СТЕРЕХОВА ЕЛЕНА ВАЛЕРЬЕВНА (KENIGZVUK)</Name>
          <KPP>0</KPP>
          <INN>420508217568</INN>
          <StorePlace>Гурьевск</StorePlace>
          <Status>2</Status>
        </Company>
        <Region>42</Region>
        <Price>
          <OfferWithVAT>200.00</OfferWithVAT>
          <OfferWithoutVAT>200.00</OfferWithoutVAT>
          <EstimateWithoutVAT>200.00</EstimateWithoutVAT>
        </Price>
        <OfferExtra>сырое значение оффера</OfferExtra>
        <Winner>true</Winner>
      </Offer>
    </Resource>
    <Resource>
      <Num>1</Num>
      <Name>Независимый расцепитель 24В, 50Гц</Name>
      <Unit>шт</Unit>
      <Offer>
        <Code>ТЦ_62.1.00.00_39_3917046788_08.11.2023_01</Code>
        <Name>Расцепитель независимый OptiDin BM63-НР24</Name>
        <Unit>шт</Unit>
        <OfferDate>2023-11-08</OfferDate>
        <Company>
          <Name>ООО "Профи-Центр" (PRO.электро)</Name>
          <KPP>391701001</KPP>
          <INN>3917046788</INN>
          <Status>2</Status>
        </Company>
        <Region>39</Region>
        <Price>
          <OfferWithVAT>3326.40</OfferWithVAT>
          <OfferWithoutVAT>2772.00</OfferWithoutVAT>
          <EstimateWithoutVAT>2772.00</EstimateWithoutVAT>
        </Price>
        <Winner>true</Winner>
      </Offer>
      <Offer>
        <Code>ТЦ_62.1.00.00_39_390611637381_08.11.2023_01</Code>
        <Name>Расцепитель независимый OptiDin BM63-НР24</Name>
        <Unit>шт</Unit>
        <OfferDate>2023-11-08</OfferDate>
        <Company>
          <Name>ИП Бирюков Кирилл Александрович</Name>
          <KPP>0</KPP>
          <INN>390611637381</INN>
        </Company>
        <Price>
          <OfferWithVAT>3659.04</OfferWithVAT>
          <OfferWithoutVAT>3659.04</OfferWithoutVAT>
          <EstimateWithoutVAT>3659.04</EstimateWithoutVAT>
        </Price>
        <Winner>false</Winner>
      </Offer>
    </Resource>
  </Resources>
</Construction>
XML;

    $path = nativeEstimateFile($xml);
    try {
        $detector = new NativeEstimateFormatDetector;
        $parser = new GgeXmlParser;

        expect($detector->detect($path))->toBe('gge_market_analysis');
        $parsed = $parser->parse($path);

        expect($parsed['schema_family'])->toBe('gge_market_analysis')
            ->and($parsed['schema_version'])->toBe('1_02')
            ->and($parsed['object_name'])->toBe('Капитальный ремонт помещения кинозала ФОК "Светлогорский"')
            ->and($parsed['items'])->toHaveCount(2);

        $first = $parsed['items'][0];
        expect($first['num'])->toBe('5')
            ->and($first['code'])->toBe('ТЦ_12.2.05.11_42_420508217568_29.10.2023_01')
            ->and($first['price_cur'])->toBe('200.00')
            ->and($first['supplier_name'])->toBe('ИП СТЕРЕХОВА ЕЛЕНА ВАЛЕРЬЕВНА (KENIGZVUK)')
            ->and($first['inn'])->toBe('420508217568')
            ->and($first['kpp'])->toBe('0')
            ->and($first['offer_date'])->toBe('2023-10-29')
            ->and($first['winner_offer_index'])->toBe(2)
            ->and($first['offers'])->toHaveCount(3)
            ->and($first['offers'][0]['supplier_name'])->toBe('ООО "Гермес-Строй"')
            ->and($first['offers'][0]['winner'])->toBeFalse()
            ->and($first['offers'][2]['winner'])->toBeTrue()
            ->and($first['offers'][2]['raw_fields']['@Delivery'])->toBe('included')
            ->and($first['offers'][2]['raw_fields']['OfferExtra'])->toBe('сырое значение оффера')
            ->and($first['offers'][2]['raw_fields']['Company']['StorePlace'])->toBe('Гурьевск')
            ->and($first['raw_fields']['@SourceNote'])->toBe('manual')
            ->and($first['raw_fields']['CustomTag'])->toBe('Дополнительный тег позиции')
            ->and($first['raw_fields']['CustomNested'])->toBe(['Flag' => 'alpha', 'Tag' => ['T1', 'T2']]);

        $second = $parsed['items'][1];
        expect($second['code'])->toBe('ТЦ_62.1.00.00_39_3917046788_08.11.2023_01')
            ->and($second['price_cur'])->toBe('2772.00')
            ->and($second['estimate_without_vat'])->toBe('2772.00')
            ->and($second['offer_without_vat'])->toBe('2772.00')
            ->and($second['offer_with_vat'])->toBe('3326.40')
            ->and($second['supplier_name'])->toBe('ООО "Профи-Центр" (PRO.электро)')
            ->and($second['inn'])->toBe('3917046788')
            ->and($second['kpp'])->toBe('391701001')
            ->and($second['offers'][0]['offer_with_vat'])->toBe('3326.40');
    } finally {
        unlink($path);
    }
});

test('MarketAnalysis соблюдает приоритет цен EstimateWithoutVAT -> OfferWithoutVAT -> OfferWithVAT, fallback на 1-й оффер и поддерживает 4_02', function (): void {
    $xml102PriorityAndFallback = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-1_02.xsd">
  <Resources>
    <Resource>
      <Num>1</Num>
      <Name>Приоритет OfferWithoutVAT без EstimateWithoutVAT и без Winner</Name>
      <Unit>шт</Unit>
      <Offer>
        <Code>CODE-01</Code>
        <Company><Name>Поставщик А</Name><INN>7701000001</INN></Company>
        <Price><OfferWithVAT>1220.00</OfferWithVAT><OfferWithoutVAT>1000.00</OfferWithoutVAT></Price>
      </Offer>
      <Offer>
        <Code>CODE-02</Code>
        <Company><Name>Поставщик Б</Name></Company>
        <Price><EstimateWithoutVAT>950.00</EstimateWithoutVAT></Price>
      </Offer>
    </Resource>
    <Resource>
      <Num>2</Num>
      <Name>Только OfferWithVAT при Winner=false у всех</Name>
      <Unit>шт</Unit>
      <Offer>
        <Code>VAT-ONLY-01</Code>
        <Company><Name>Поставщик В</Name></Company>
        <Price><OfferWithVAT>610.00</OfferWithVAT></Price>
        <Winner>false</Winner>
      </Offer>
      <Offer>
        <Code>VAT-ONLY-02</Code>
        <Price><OfferWithVAT>700.00</OfferWithVAT></Price>
        <Winner>false</Winner>
      </Offer>
    </Resource>
  </Resources>
</Construction>
XML;

    $xml402Winner = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-4_02.xsd">
  <ItemFSBC>
    <Num>1</Num>
    <FSBCCode>01.2.03.04-0001</FSBCCode>
    <Name>Бетон В25</Name>
    <Measure>м3</Measure>
    <Quantity>10</Quantity>
    <Offers>
      <Offer>
        <SupplierName>Поставщик 1</SupplierName>
        <INN>1111111111</INN>
        <PriceCur>6200.00</PriceCur>
        <Winner>false</Winner>
      </Offer>
      <Offer>
        <SupplierName>Поставщик 2</SupplierName>
        <INN>2222222222</INN>
        <PriceCur>5900.00</PriceCur>
        <Transport><PriceTotalCur>410.00</PriceTotalCur></Transport>
        <Winner>true</Winner>
      </Offer>
    </Offers>
  </ItemFSBC>
</Construction>
XML;

    $path102 = nativeEstimateFile($xml102PriorityAndFallback);
    $path402 = nativeEstimateFile($xml402Winner);
    try {
        $parser = new GgeXmlParser;

        $p102 = $parser->parse($path102);
        expect($p102['items'][0]['winner_offer_index'])->toBe(0)
            ->and($p102['items'][0]['code'])->toBe('CODE-01')
            ->and($p102['items'][0]['price_cur'])->toBe('1000.00')
            ->and($p102['items'][0]['offer_without_vat'])->toBe('1000.00')
            ->and($p102['items'][0]['offer_with_vat'])->toBe('1220.00')
            ->and($p102['items'][0]['estimate_without_vat'])->toBeNull()
            ->and($p102['items'][1]['winner_offer_index'])->toBe(0)
            ->and($p102['items'][1]['code'])->toBe('VAT-ONLY-01')
            ->and($p102['items'][1]['price_cur'])->toBe('610.00')
            ->and($p102['items'][1]['offer_with_vat'])->toBe('610.00');

        $p402 = $parser->parse($path402);
        expect($p402['schema_family'])->toBe('gge_market_analysis')
            ->and($p402['schema_version'])->toBe('4_02')
            ->and($p402['items'][0]['code'])->toBe('01.2.03.04-0001')
            ->and($p402['items'][0]['winner_offer_index'])->toBe(1)
            ->and($p402['items'][0]['price_cur'])->toBe('5900.00')
            ->and($p402['items'][0]['supplier_name'])->toBe('Поставщик 2')
            ->and($p402['items'][0]['transport_cost'])->toBe('410.00')
            ->and($p402['items'][0]['offers'])->toHaveCount(2);
    } finally {
        unlink($path102);
        unlink($path402);
    }
});

test('единственный Material с собственным номером в Item сохраняется как самостоятельная позиция ГГЭ', function (): void {
    // Синтетическая геометрия 37803. В четырёх файлах свой номер и цена есть у 134 таких материалов.
    $xml = <<<'XML'
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod.xsd">
  <Section Num="1" Name="Стенд">
    <Item><Cost Num="7" Name="Монтаж"><Resources><Material Name="Клей" Quantity="3"/></Resources></Cost></Item>
    <Item><IsReturnMat>0</IsReturnMat><Material>
      <Num>8</Num><Code>M-01</Code><Name>Блок</Name><Unit>шт</Unit><Consumption>2.5</Consumption>
      <PricePerUnitCur>12</PricePerUnitCur><PriceTotalCur>30</PriceTotalCur>
      <PricePerUnitBase>4</PricePerUnitBase><PriceTotalBase>10</PriceTotalBase>
    </Material><Totals><Materials>30</Materials></Totals></Item>
    <Item><Material Num="9" Name="Возврат" Consumption="-2" PriceTotalCur="-10"/><IsReturnMat>1</IsReturnMat></Item>
    <Item Name="Работа"><Material Num="10" Name="Деталь" Consumption="7" PriceTotalCur="20"/></Item>
    <Item><Material Num="11" Name="Песок"/><Material Num="12" Name="Цемент"/></Item>
  </Section>
</Construction>
XML;
    $path = nativeEstimateFile($xml);
    try {
        $payload = (new GgeXmlParser)->parse($path);
        $items = $payload['items'];
        expect($items)->toHaveCount(5)
            ->and($items[0]['resources'][0]['name'])->toBe('Клей')
            ->and($items[1])->toMatchArray(['num' => '8', 'code' => 'M-01', 'name' => 'Блок', 'unit' => 'шт',
                'quantity' => '2.5', 'price_cur' => '30', 'price_base' => '10', 'resources' => []])
            ->and($items[2])->toMatchArray(['name' => 'Возврат', 'price_cur' => '-10', 'is_deductible' => true])
            ->and($items[3]['name'])->toBe('Работа')
            ->and($items[3]['resources'])->toHaveCount(1)
            ->and($items[4]['resources'])->toHaveCount(2);
        $mapped = (new GgeEstimateMapper)->map($payload, [], null);
        $block = collect($mapped['rows'])->firstWhere('code', 'M-01');
        expect($block)->toMatchArray(['source_position_number' => '8', 'name' => 'Блок', 'total_price_curr' => '30.00', 'resources' => []])
            ->and(bccomp($block['unit_price_curr'], '12', 6))->toBe(0);
    } finally {
        unlink($path);
    }
});

test('у самостоятельного материала цена единицы не вытесняет напечатанную сумму и знак возврата', function (): void {
    $path = nativeEstimateFile(gzdecode(file_get_contents(dirname(__DIR__, 5).'/resources/corpus/common/sources/MAT-GGE-001.gge.gz')));
    try {
        $payload = (new GgeXmlParser)->parse($path);
        expect($payload['items'])->toHaveCount(2);
        $mapped = (new GgeEstimateMapper)->map($payload, [], null);
        foreach ([['Л-1', '1.25', '3.13', false], ['Л-2', '-0.25', '-0.63', true]] as $i => [$code, $qty, $total, $returned]) {
            $item = $payload['items'][$i];
            expect($item)->toMatchArray(['code' => $code, 'quantity' => $qty, 'price_per_unit_cur' => '2.50',
                'price_cur' => $total, 'is_deductible' => $returned, 'resources' => []]);
            $row = collect($mapped['rows'])->firstWhere('code', $code);
            expect($row['total_price_curr'])->toBe($total)
                ->and(bccomp($row['unit_price_curr'], '2.50', 6))->toBe(0)
                ->and(bcround(bcmul($qty, $row['unit_price_curr'], 8), 2))->toBe($total);
        }
    } finally {
        unlink($path);
    }
});
