<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Gge;

use App\Support\Files\PipelineTemporaryFile;
use DOMDocument;
use Generator;
use RuntimeException;
use SimpleXMLElement;
use XMLReader;

final class GgeXmlParser
{
    private const int XML_OPTIONS = LIBXML_NONET | LIBXML_NSCLEAN | LIBXML_COMPACT;

    private const int MAX_XML_BYTES = 128 * 1024 * 1024;

    private const array CYRILLIC_TAG_HOMOGLYPHS = [
        'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M',
        'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X',
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x',
    ];

    /** @var list<string> */
    private const array MARKET_RESOURCE_KNOWN_LEAF_PATHS = [
        'Num', 'Code', 'FSBCCode', 'Name', 'Unit', 'Measure', 'Quantity',
        'PriceCur', 'PriceBase', 'Cost',
        'Price/EstimateWithoutVAT', 'Price/OfferWithoutVAT', 'Price/OfferWithVAT', 'Price/PriceBase',
        'EstimateWithoutVAT', 'OfferWithoutVAT', 'OfferWithVAT',
        'SupplierName', 'INN', 'KPP', 'OfferDate',
        'Supplier/Name', 'Supplier/INN', 'Supplier/KPP',
        'Company/Name', 'Company/INN', 'Company/KPP',
        'Organization/Name', 'Organization/INN', 'Organization/KPP',
        'Transport/PriceTotalCur', 'Transport/PriceCur', 'TransportCur', 'Transport',
        'WarehouseCur', 'ZsrCost',
    ];

    /** @var list<string> */
    private const array MARKET_OFFER_KNOWN_LEAF_PATHS = [
        'Code', 'FSBCCode', 'Name', 'Unit', 'Measure', 'OfferDate',
        'SupplierName', 'INN', 'KPP',
        'Supplier/Name', 'Supplier/INN', 'Supplier/KPP',
        'Company/Name', 'Company/INN', 'Company/KPP',
        'Organization/Name', 'Organization/INN', 'Organization/KPP',
        'PriceCur', 'PriceBase', 'Cost', 'Price',
        'Price/EstimateWithoutVAT', 'Price/OfferWithoutVAT', 'Price/OfferWithVAT', 'Price/PriceBase',
        'EstimateWithoutVAT', 'OfferWithoutVAT', 'OfferWithVAT',
        'Transport/PriceTotalCur', 'Transport/PriceCur', 'TransportCur', 'Transport',
        'WarehouseCur', 'ZsrCost',
        'Winner', 'winner', 'IsWinner', 'isWinner',
    ];

    /** @var list<string> */
    private const array ITEM_KNOWN_LEAF_PATHS = [
        'Num', 'Prefix', 'Code', 'Name', 'Unit', 'Quantity', 'QuantityFormula', 'QuantityTotal',
        'isReturn', 'IsReturnMat', 'isReturnMat', 'IsDeductible', 'is_deductible',
        'Cost/Num', 'Cost/Prefix', 'Cost/Code', 'Cost/Name', 'Cost/Unit',
        'Cost/Quantity', 'Cost/QuantityFormula', 'Cost/QuantityTotal',
        'Cost/isReturn', 'Cost/IsReturnMat', 'Cost/IsDeductible',
        'Cost/Totals/PriceCur', 'Cost/Totals/PriceBase', 'Totals/PriceCur', 'Totals/PriceBase',
        'Overheads/PriceCur', 'Profits/PriceCur',
        'Natural/LaborCosts', 'Natural/MachinistLaborCosts',
    ];

    /** @var list<string> */
    private const array WORK_KNOWN_LEAF_PATHS = [
        'Num', 'Type', 'Name', 'Unit', 'Quantity', 'QuantityFormula', 'Comment',
    ];

    /** @return Generator<int, array<string, mixed>> */
    public function streamItems(string $xmlFilePath): Generator
    {
        foreach ($this->streamNodes($xmlFilePath) as $node) {
            if ($node['kind'] === 'item' || $node['kind'] === 'work') {
                yield $node;
            }
        }
    }

    /**
     * @return array{
     *     schema_family: string,
     *     schema_version: ?string,
     *     guid: ?string,
     *     object_name: ?string,
     *     sections: list<array<string, mixed>>,
     *     items: list<array<string, mixed>>
     * }
     */
    public function parse(string $xmlFilePath): array
    {
        $result = [
            'schema_family' => 'gge_unknown',
            'schema_version' => null,
            'guid' => null,
            'object_name' => null,
            'sections' => [],
            'items' => [],
        ];

        foreach ($this->streamNodes($xmlFilePath) as $node) {
            if ($node['kind'] === 'schema') {
                $family = $node['schema_family'] ?? null;
                $version = $node['schema_version'] ?? null;
                $result['schema_family'] = is_string($family) ? $family : 'gge_unknown';
                $result['schema_version'] = is_string($version) ? $version : null;
            } elseif ($node['kind'] === 'guid') {
                $result['guid'] ??= is_string($node['guid'] ?? null) ? $node['guid'] : null;
            } elseif ($node['kind'] === 'object_name') {
                $result['object_name'] ??= is_string($node['object_name'] ?? null) ? $node['object_name'] : null;
            } elseif ($node['kind'] === 'section') {
                $num = $node['num'] ?? null;
                $name = $node['name'] ?? null;
                $result['sections'][] = [
                    'num' => is_string($num) ? $num : null,
                    'name' => is_string($name) ? $name : null,
                ];
            } elseif ($node['kind'] === 'section_update') {
                $last = count($result['sections']) - 1;
                if ($last >= 0) {
                    $num = $node['num'] ?? null;
                    $name = $node['name'] ?? null;
                    $sectionEntry = [
                        'num' => is_string($num) ? $num : null,
                        'name' => is_string($name) ? $name : null,
                    ];
                    if (isset($node['section_price'])) {
                        $sectionEntry['section_price'] = $node['section_price'];
                    }
                    $result['sections'][$last] = $sectionEntry;
                }
            } else {
                $result['items'][] = $node;
            }
        }

        return $result;
    }

    public static function schemaFamily(?string $schema): string
    {
        if ($schema === null || $schema === '') {
            return 'gge_unknown';
        }

        return match (true) {
            stripos($schema, 'LocalEstimateBaseIndexMethod') !== false => 'gge_bim',
            stripos($schema, 'LocalEstimateResourceIndexMethod') !== false => 'gge_rim',
            stripos($schema, 'QuantityTakeoff') !== false => 'gge_vor',
            stripos($schema, 'MarketAnalysis') !== false => 'gge_market_analysis',
            stripos($schema, 'ObjectEstimate') !== false => 'gge_object_estimate',
            stripos($schema, 'SummaryEstimate') !== false => 'gge_summary_estimate',
            stripos($schema, 'CostsSummary') !== false => 'gge_costs_summary',
            stripos($schema, 'ExplanatoryNote') !== false => 'gge_explanatory_note',
            default => 'gge_unknown',
        };
    }

    public static function schemaVersion(?string $schema): ?string
    {
        if ($schema === null || $schema === '') {
            return null;
        }

        if (preg_match('/-(\d+(?:[_.-]\d+)*)(?:\.xsd)?$/i', $schema, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    public static function normalizeTagHomoglyphs(string $xml): string
    {
        $normalized = preg_replace_callback(
            '/<!\[CDATA\[.*?\]\]>|<!--.*?-->|<\?.*?\?>|<\/?[A-Za-zА-Яа-яЁё0-9_:-]+/su',
            static function (array $match): string {
                if (str_starts_with($match[0], '<![CDATA[')
                    || str_starts_with($match[0], '<!--')
                    || str_starts_with($match[0], '<?')) {
                    return $match[0];
                }

                return strtr($match[0], self::CYRILLIC_TAG_HOMOGLYPHS);
            },
            $xml,
        );

        return $normalized ?? $xml;
    }

    /** @return Generator<int, array{kind: string, ...}> */
    private function streamNodes(string $xmlFilePath): Generator
    {
        $realPath = $this->localFile($xmlFilePath);
        $this->assertSafeProlog($realPath);
        $preparedPath = $this->preprocessXmlToTempFile($realPath);

        $reader = new XMLReader;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            if (! $reader->open($preparedPath, 'UTF-8', self::XML_OPTIONS)) {
                throw new RuntimeException('Cannot open GGE XML.');
            }

            $section = ['index' => null, 'num' => null, 'name' => null];
            $sectionDepth = -1;
            $sectionCount = 0;
            $schemaFamily = 'gge_unknown';
            /** @var list<array{index: int, depth: int}> $summaryContainerStack */
            $summaryContainerStack = [];
            $summaryNodeSeq = 0;
            $hasNode = $reader->read();

            while ($hasNode) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new RuntimeException('DOCTYPE is forbidden in GGE XML.');
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($reader->localName === 'Section' && $reader->depth === $sectionDepth) {
                        $section = ['index' => null, 'num' => null, 'name' => null];
                        $sectionDepth = -1;
                    }
                    while ($summaryContainerStack !== [] && $summaryContainerStack[count($summaryContainerStack) - 1]['depth'] >= $reader->depth) {
                        array_pop($summaryContainerStack);
                    }
                    $hasNode = $reader->read();

                    continue;
                }

                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    $hasNode = $reader->read();

                    continue;
                }

                $name = $reader->localName;
                if ($name === 'Construction' || $name === 'ExplanatoryNote') {
                    $schema = $reader->getAttributeNs('noNamespaceSchemaLocation', 'http://www.w3.org/2001/XMLSchema-instance')
                        ?? $reader->getAttribute('xsi:noNamespaceSchemaLocation');
                    $schemaFamily = $name === 'ExplanatoryNote' && ($schema === null || $schema === '')
                        ? 'gge_explanatory_note'
                        : self::schemaFamily($schema);
                    if ($name === 'ExplanatoryNote' && $schemaFamily === 'gge_unknown') {
                        $schemaFamily = 'gge_explanatory_note';
                    }

                    yield [
                        'kind' => 'schema',
                        'schema_family' => $schemaFamily,
                        'schema_version' => self::schemaVersion($schema),
                    ];
                } elseif (($name === 'GUID' || $name === 'ID') && $sectionDepth === -1) {
                    $guidVal = trim($reader->readString());
                    if ($guidVal !== '') {
                        yield ['kind' => 'guid', 'guid' => $guidVal];
                    }
                } elseif ($schemaFamily !== 'gge_explanatory_note' && $name === 'ObjectName' && $sectionDepth === -1 && $reader->depth === 1) {
                    $objectNameVal = trim($reader->readString());
                    if ($objectNameVal !== '') {
                        yield ['kind' => 'object_name', 'object_name' => $objectNameVal];
                    }
                } elseif ($name === 'Section') {
                    $section = [
                        'index' => $sectionCount++,
                        'num' => $reader->getAttribute('Num'),
                        'name' => $reader->getAttribute('Name'),
                    ];
                    $sectionDepth = $reader->depth;
                    yield ['kind' => 'section', 'num' => $section['num'], 'name' => $section['name']];
                    if ($reader->isEmptyElement) {
                        $section = ['index' => null, 'num' => null, 'name' => null];
                        $sectionDepth = -1;
                    }
                } elseif (($name === 'Num' || $name === 'Name') && $reader->depth === $sectionDepth + 1) {
                    $key = strtolower($name);
                    $section[$key] = trim($reader->readString());
                    yield ['kind' => 'section_update', 'num' => $section['num'], 'name' => $section['name']];
                } elseif ($name === 'SectionPrice' && $reader->depth === $sectionDepth + 1) {
                    $element = $this->expandSimpleXml($reader);
                    yield [
                        'kind' => 'section_update',
                        'num' => $section['num'],
                        'name' => $section['name'],
                        'section_price' => $this->extractSectionPrice($element),
                    ];
                    $hasNode = $reader->next();

                    continue;
                } elseif ($name === 'Item' || $name === 'Work') {
                    $element = $this->expandSimpleXml($reader);
                    yield $name === 'Item' ? $this->item($element, $section) : $this->work($element, $section);
                    $hasNode = $reader->next();

                    continue;
                } elseif ($schemaFamily === 'gge_market_analysis' && in_array($name, ['ItemFSBC', 'Resource', 'Offer'], true)) {
                    $element = $this->expandSimpleXml($reader);
                    yield $this->marketEntry($element, $section);
                    $hasNode = $reader->next();

                    continue;
                } elseif (in_array($schemaFamily, ['gge_object_estimate', 'gge_summary_estimate', 'gge_costs_summary'], true)
                    && in_array($name, ['Estimate', 'ObjectEstimate', 'Cost', 'Chapter', 'Summary'], true)) {
                    $currentDepth = $reader->depth;
                    $isEmpty = $reader->isEmptyElement;
                    $element = $this->expandSimpleXml($reader);
                    $isContainer = in_array($name, ['Chapter', 'ObjectEstimate', 'Summary', 'Estimate'], true);
                    $row = $this->summaryOrObjectRow($element, $name, $section, allowCostFallback: ! $isContainer);
                    if (! $isContainer || $this->hasSummaryRowData($row)) {
                        $parentSeq = $summaryContainerStack !== []
                            ? $summaryContainerStack[count($summaryContainerStack) - 1]['index']
                            : null;
                        $nodeSeq = $summaryNodeSeq++;
                        $row['node_seq'] = $nodeSeq;
                        $row['parent_seq'] = $parentSeq;
                        $row['depth'] = $currentDepth;
                        yield $row;
                        if ($isContainer && ! $isEmpty) {
                            $summaryContainerStack[] = ['index' => $nodeSeq, 'depth' => $currentDepth];
                        }
                    }
                    $hasNode = $isContainer ? $reader->read() : $reader->next();

                    continue;
                } elseif ($schemaFamily === 'gge_explanatory_note'
                    && in_array($name, ['GeneralInfo', 'ObjectDescription', 'ProjectDocumentation', 'ProjectDocumentationContent', 'EstimateDocumentation', 'ExplanatoryNoteEstimate'], true)) {
                    $element = $this->expandSimpleXml($reader);
                    yield $this->explanatoryNoteBlock($element, $name);
                    $isContainer = in_array($name, ['ProjectDocumentation', 'ProjectDocumentationContent', 'EstimateDocumentation'], true);
                    $hasNode = $isContainer ? $reader->read() : $reader->next();

                    continue;
                }

                $hasNode = $reader->read();
            }

            if (libxml_get_errors() !== []) {
                throw new RuntimeException('Invalid GGE XML.');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            @unlink($preparedPath);
        }
    }

    private function expandSimpleXml(XMLReader $reader): SimpleXMLElement
    {
        $dom = new DOMDocument;
        $domNode = $reader->expand($dom);
        if ($domNode === false) {
            throw new RuntimeException('Invalid GGE item XML.');
        }

        $element = simplexml_import_dom($domNode);
        if (! $element instanceof SimpleXMLElement) {
            throw new RuntimeException('Invalid GGE item XML.');
        }

        return $element;
    }

    private function localFile(string $path): string
    {
        if (str_contains($path, '://') || ($realPath = realpath($path)) === false || ! is_file($realPath)) {
            throw new RuntimeException('GGE XML must be a local file.');
        }

        return $realPath;
    }

    private function assertSafeProlog(string $path): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read GGE XML.');
        }
        try {
            $prefix = fread($handle, 1024);
        } finally {
            fclose($handle);
        }
        if ($prefix === false || str_contains($prefix, "\x1B") || stripos($prefix, '+ADw-') !== false) {
            throw new RuntimeException('Unsafe GGE XML encoding.');
        }

        $encoding = $this->detectBomEncoding($prefix);
        if ($encoding !== 'UTF-8') {
            $prefix = mb_convert_encoding($prefix, 'UTF-8', $encoding);
            if (! is_string($prefix)) {
                throw new RuntimeException('Cannot decode GGE XML.');
            }
        }
        if (str_contains($prefix, "\x1B") || stripos($prefix, '+ADw-') !== false) {
            throw new RuntimeException('Unsafe GGE XML encoding.');
        }
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*<\?xml\b[^>]*\bencoding\s*=\s*(["\'])([^"\']+)\1/is', $prefix, $match) === 1
            && ! in_array(strtoupper($match[2]), ['UTF-8', 'UTF-16', 'UTF-16LE', 'UTF-16BE', 'WINDOWS-1251', 'CP1251'], true)) {
            throw new RuntimeException('Unsupported GGE XML encoding.');
        }
    }

    private function preprocessXmlToTempFile(string $realPath): string
    {
        $size = @filesize($realPath);
        if (! is_int($size) || $size > self::MAX_XML_BYTES) {
            throw new RuntimeException('GGE XML exceeds maximum allowed size.');
        }

        $raw = file_get_contents($realPath);
        if ($raw === false) {
            throw new RuntimeException('Cannot read GGE XML.');
        }

        if (stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<!ENTITY') !== false) {
            throw new RuntimeException('DOCTYPE is forbidden in GGE XML.');
        }

        $utf8 = $this->decodeToUtf8($raw);
        if (stripos($utf8, '<!DOCTYPE') !== false || stripos($utf8, '<!ENTITY') !== false) {
            throw new RuntimeException('DOCTYPE is forbidden in GGE XML.');
        }

        // Normalize encoding declaration to UTF-8 after converting Windows-1251/UTF-16 to UTF-8.
        $utf8 = (string) preg_replace(
            '/^(\s*(?:<\?xml\b[^>]*?)\bencoding\s*=\s*)(["\'])[^"\']+\2/i',
            '$1"UTF-8"',
            $utf8,
            limit: 1,
        );
        $utf8 = self::normalizeTagHomoglyphs($utf8);

        $tmp = PipelineTemporaryFile::create(prefix: 'gge_xml_', extension: 'xml');
        if (file_put_contents($tmp, $utf8) === false) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write preprocessed GGE XML.');
        }

        return $tmp;
    }

    private function decodeToUtf8(string $raw): string
    {
        $bomEncoding = $this->detectBomEncoding($raw);
        if ($bomEncoding === 'UTF-16LE') {
            $stripped = str_starts_with($raw, "\xFF\xFE") ? substr($raw, 2) : $raw;

            return mb_convert_encoding($stripped, 'UTF-8', 'UTF-16LE');
        }
        if ($bomEncoding === 'UTF-16BE') {
            $stripped = str_starts_with($raw, "\xFE\xFF") ? substr($raw, 2) : $raw;

            return mb_convert_encoding($stripped, 'UTF-8', 'UTF-16BE');
        }

        $utf8 = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        if (preg_match('/^\s*<\?xml\b[^>]*\bencoding\s*=\s*(["\'])([^"\']+)\1/is', $utf8, $match) === 1
            && in_array(strtoupper($match[2]), ['WINDOWS-1251', 'CP1251'], true)) {
            return mb_convert_encoding($utf8, 'UTF-8', 'Windows-1251');
        }

        if (! mb_check_encoding($utf8, 'UTF-8')) {
            return mb_convert_encoding($utf8, 'UTF-8', 'Windows-1251');
        }

        return $utf8;
    }

    private function detectBomEncoding(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "<\x00?\x00")) {
            return 'UTF-16LE';
        }
        if (str_starts_with($bytes, "\xFE\xFF") || str_starts_with($bytes, "\x00<\x00?")) {
            return 'UTF-16BE';
        }

        return 'UTF-8';
    }

    /**
     * @param  array{index: ?int, num: ?string, name: ?string}  $section
     * @return array{kind: 'item', ...}
     */
    private function item(SimpleXMLElement $node, array $section): array
    {
        $isDeductible = $this->boolField($node, ['isReturn', 'IsReturnMat', 'isReturnMat', 'IsDeductible', 'is_deductible', 'Cost/isReturn', 'Cost/IsReturnMat', 'Cost/IsDeductible']);
        $rawFields = $this->extractUnmappedXmlFields(
            node: $node,
            knownLeafPaths: self::ITEM_KNOWN_LEAF_PATHS,
            excludedBranchTags: ['Resources', 'Material', 'Machine', 'Equipment', 'Transport', 'Worker'],
        );

        $item = [
            'kind' => 'item',
            'section_index' => $section['index'],
            'section_num' => $section['num'],
            'section_name' => $section['name'],
            'num' => $this->nonEmptyField($node, 'Cost/Num') ?? $this->nonEmptyField($node, 'Num'),
            'prefix' => $this->nonEmptyField($node, 'Cost/Prefix') ?? $this->nonEmptyField($node, 'Prefix'),
            'code' => $this->nonEmptyField($node, 'Cost/Code') ?? $this->nonEmptyField($node, 'Code'),
            'name' => $this->nonEmptyField($node, 'Cost/Name') ?? $this->nonEmptyField($node, 'Name'),
            'unit' => $this->nonEmptyField($node, 'Cost/Unit') ?? $this->nonEmptyField($node, 'Unit'),
            'quantity' => $this->nonEmptyField($node, 'Cost/Quantity') ?? $this->nonEmptyField($node, 'Quantity'),
            'quantity_formula' => $this->nonEmptyField($node, 'Cost/QuantityFormula') ?? $this->nonEmptyField($node, 'QuantityFormula'),
            'quantity_total' => $this->nonEmptyField($node, 'Cost/QuantityTotal') ?? $this->nonEmptyField($node, 'QuantityTotal'),
            'price_cur' => $this->nonEmptyField($node, 'Cost/Totals/PriceCur') ?? $this->nonEmptyField($node, 'Totals/PriceCur'),
            'price_base' => $this->nonEmptyField($node, 'Cost/Totals/PriceBase') ?? $this->nonEmptyField($node, 'Totals/PriceBase'),
            'overheads_price_cur' => $this->nonEmptyField($node, 'Overheads/PriceCur'),
            'profits_price_cur' => $this->nonEmptyField($node, 'Profits/PriceCur'),
            'labor_costs' => $this->nonEmptyField($node, 'Natural/LaborCosts'),
            'machinist_labor_costs' => $this->nonEmptyField($node, 'Natural/MachinistLaborCosts'),
            'is_deductible' => $isDeductible,
            'resources' => $this->extractTypedResources($node),
        ];

        // В выгрузке ЛСР один нумерованный Material может сам занимать всю позицию.
        // Не дублируем его в ресурсах и не повышаем материалы внутри расценки.
        if (! isset($node->Cost) && isset($node->Material) && count($item['resources']) === 1
            && $item['num'] === null && $item['code'] === null && $item['name'] === null
            && $this->nonEmptyField($node, 'Material/Num') !== null
            && $this->nonEmptyField($node, 'Material/Name') !== null
            && $this->nonEmptyField($node, 'Material/PriceTotalCur') !== null) {
            $material = $item['resources'][0];
            // В паре PriceCur + PriceTotalCur первое поле относится к единице.
            // Для обычного вложенного ресурса соглашение о price_cur не меняется.
            foreach (['Cur' => 'cur', 'Base' => 'base'] as $suffix => $key) {
                $total = $this->nonEmptyField($node, 'Material/PriceTotal'.$suffix);
                if ($total !== null) {
                    $material['price_'.$key] = $total;
                    $material['price_per_unit_'.$key] ??= $this->nonEmptyField($node, 'Material/Price'.$suffix);
                }
            }
            foreach (['num', 'code', 'name', 'unit', 'quantity', 'quantity_formula', 'quantity_total',
                'price_cur', 'price_base', 'price_per_unit_cur', 'price_per_unit_base', 'transport_cost', 'zsr_cost'] as $field) {
                $item[$field] ??= $material[$field] ?? null;
            }
            $item['quantity'] ??= $this->nonEmptyField($node, 'Material/Consumption');
            $item['is_deductible'] = $isDeductible || ($material['is_deductible'] ?? false);
            $item['resources'] = [];
        }

        if ($rawFields !== []) {
            $item['raw_fields'] = $rawFields;
        }

        return $item;
    }

    /**
     * @param  array{index: ?int, num: ?string, name: ?string}  $section
     * @return array{kind: 'work', ...}
     */
    private function work(SimpleXMLElement $node, array $section): array
    {
        $rawFields = $this->extractUnmappedXmlFields(
            node: $node,
            knownLeafPaths: self::WORK_KNOWN_LEAF_PATHS,
            excludedBranchTags: ['Links', 'Resources', 'Material', 'Machine', 'Equipment', 'Transport', 'Worker'],
        );

        $work = [
            'kind' => 'work',
            'section_index' => $section['index'],
            'section_num' => $section['num'],
            'section_name' => $section['name'],
            'num' => $this->nonEmptyField($node, 'Num'),
            'work_type' => $this->nonEmptyField($node, 'Type'),
            'name' => $this->nonEmptyField($node, 'Name'),
            'unit' => $this->nonEmptyField($node, 'Unit'),
            'quantity' => $this->nonEmptyField($node, 'Quantity'),
            'quantity_formula' => $this->nonEmptyField($node, 'QuantityFormula'),
            'comment' => $this->nonEmptyField($node, 'Comment'),
            'links' => $this->children($node, 'Links/Link'),
            'resources' => $this->extractTypedResources($node),
        ];

        if ($rawFields !== []) {
            $work['raw_fields'] = $rawFields;
        }

        return $work;
    }

    /**
     * @param  array{index: ?int, num: ?string, name: ?string}  $section
     * @return array{kind: 'market_resource', ...}
     */
    private function marketEntry(SimpleXMLElement $node, array $section): array
    {
        $offers = $this->extractMarketOffers($node);
        $selectedOffer = null;
        $selectedOfferIndex = null;
        foreach ($offers as $idx => $offer) {
            if (($offer['winner'] ?? null) === true) {
                $selectedOffer = $offer;
                $selectedOfferIndex = $idx;
                break;
            }
        }
        if ($selectedOffer === null && $offers !== []) {
            $selectedOffer = $offers[0];
            $selectedOfferIndex = 0;
        }

        $isDirectOfferNode = $node->getName() === 'Offer';
        $estimateWithoutVat = $isDirectOfferNode
            ? ($selectedOffer['estimate_without_vat'] ?? null)
            : ($this->scalarNonEmptyField($node, 'Price/EstimateWithoutVAT')
                ?? $this->scalarNonEmptyField($node, 'EstimateWithoutVAT')
                ?? ($selectedOffer['estimate_without_vat'] ?? null));
        $offerWithoutVat = $isDirectOfferNode
            ? ($selectedOffer['offer_without_vat'] ?? null)
            : ($this->scalarNonEmptyField($node, 'Price/OfferWithoutVAT')
                ?? $this->scalarNonEmptyField($node, 'OfferWithoutVAT')
                ?? ($selectedOffer['offer_without_vat'] ?? null));
        $offerWithVat = $isDirectOfferNode
            ? ($selectedOffer['offer_with_vat'] ?? null)
            : ($this->scalarNonEmptyField($node, 'Price/OfferWithVAT')
                ?? $this->scalarNonEmptyField($node, 'OfferWithVAT')
                ?? ($selectedOffer['offer_with_vat'] ?? null));

        $priceCur = $isDirectOfferNode
            ? ($selectedOffer['price_cur'] ?? null)
            : ($this->scalarNonEmptyField($node, 'PriceCur')
                ?? $this->scalarNonEmptyField($node, 'Price')
                ?? $this->scalarNonEmptyField($node, 'Cost')
                ?? $estimateWithoutVat
                ?? $offerWithoutVat
                ?? $offerWithVat
                ?? ($selectedOffer['price_cur'] ?? null));

        $rawFields = $isDirectOfferNode
            ? []
            : $this->extractUnmappedXmlFields(
                node: $node,
                knownLeafPaths: self::MARKET_RESOURCE_KNOWN_LEAF_PATHS,
                excludedBranchTags: ['Offer', 'Offers'],
            );

        return [
            'kind' => 'market_resource',
            'section_index' => $section['index'],
            'section_num' => $section['num'],
            'section_name' => $section['name'],
            'num' => $isDirectOfferNode ? null : $this->scalarNonEmptyField($node, 'Num'),
            'code' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'Code') ?? $this->scalarNonEmptyField($node, 'FSBCCode')))
                ?? ($selectedOffer['code'] ?? null),
            'name' => ($isDirectOfferNode ? null : $this->scalarNonEmptyField($node, 'Name'))
                ?? ($selectedOffer['name'] ?? null),
            'unit' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'Unit') ?? $this->scalarNonEmptyField($node, 'Measure')))
                ?? ($selectedOffer['unit'] ?? null),
            'quantity' => $isDirectOfferNode ? null : $this->scalarNonEmptyField($node, 'Quantity'),
            'price_cur' => $priceCur,
            'price_base' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'PriceBase') ?? $this->scalarNonEmptyField($node, 'Price/PriceBase')))
                ?? ($selectedOffer['price_base'] ?? null),
            'estimate_without_vat' => $estimateWithoutVat,
            'offer_without_vat' => $offerWithoutVat,
            'offer_with_vat' => $offerWithVat,
            'transport_cost' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'Transport/PriceTotalCur')
                ?? $this->scalarNonEmptyField($node, 'Transport/PriceCur')
                ?? $this->scalarNonEmptyField($node, 'TransportCur')
                ?? $this->scalarNonEmptyField($node, 'Transport')))
                ?? ($selectedOffer['transport_cost'] ?? null),
            'zsr_cost' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'WarehouseCur')
                ?? $this->scalarNonEmptyField($node, 'ZsrCost')))
                ?? ($selectedOffer['zsr_cost'] ?? null),
            'supplier_name' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'SupplierName')
                ?? $this->scalarNonEmptyField($node, 'Supplier/Name')
                ?? $this->scalarNonEmptyField($node, 'Company/Name')
                ?? $this->scalarNonEmptyField($node, 'Organization/Name')))
                ?? ($selectedOffer['supplier_name'] ?? null),
            'inn' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'INN')
                ?? $this->scalarNonEmptyField($node, 'Supplier/INN')
                ?? $this->scalarNonEmptyField($node, 'Company/INN')
                ?? $this->scalarNonEmptyField($node, 'Organization/INN')))
                ?? ($selectedOffer['inn'] ?? null),
            'kpp' => ($isDirectOfferNode ? null : ($this->scalarNonEmptyField($node, 'KPP')
                ?? $this->scalarNonEmptyField($node, 'Supplier/KPP')
                ?? $this->scalarNonEmptyField($node, 'Company/KPP')
                ?? $this->scalarNonEmptyField($node, 'Organization/KPP')))
                ?? ($selectedOffer['kpp'] ?? null),
            'offer_date' => ($isDirectOfferNode ? null : $this->scalarNonEmptyField($node, 'OfferDate'))
                ?? ($selectedOffer['offer_date'] ?? null),
            'winner_offer_index' => $selectedOfferIndex,
            'offers' => $offers,
            'raw_fields' => $rawFields,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function extractMarketOffers(SimpleXMLElement $node): array
    {
        $offerNodes = [];
        if ($node->getName() === 'Offer') {
            $offerNodes[] = $node;
        } else {
            if (isset($node->Offers->Offer)) {
                foreach ($node->Offers->Offer as $offerNode) {
                    $offerNodes[] = $offerNode;
                }
            }
            if (isset($node->Offer)) {
                foreach ($node->Offer as $offerNode) {
                    $offerNodes[] = $offerNode;
                }
            }
        }

        $offers = [];
        foreach ($offerNodes as $offer) {
            $estimateWithoutVat = $this->scalarNonEmptyField($offer, 'Price/EstimateWithoutVAT')
                ?? $this->scalarNonEmptyField($offer, 'EstimateWithoutVAT');
            $offerWithoutVat = $this->scalarNonEmptyField($offer, 'Price/OfferWithoutVAT')
                ?? $this->scalarNonEmptyField($offer, 'OfferWithoutVAT');
            $offerWithVat = $this->scalarNonEmptyField($offer, 'Price/OfferWithVAT')
                ?? $this->scalarNonEmptyField($offer, 'OfferWithVAT');
            $priceCur = $this->scalarNonEmptyField($offer, 'PriceCur')
                ?? $this->scalarNonEmptyField($offer, 'Price')
                ?? $this->scalarNonEmptyField($offer, 'Cost')
                ?? $estimateWithoutVat
                ?? $offerWithoutVat
                ?? $offerWithVat;

            $offers[] = [
                'code' => $this->scalarNonEmptyField($offer, 'Code') ?? $this->scalarNonEmptyField($offer, 'FSBCCode'),
                'name' => $this->scalarNonEmptyField($offer, 'Name'),
                'unit' => $this->scalarNonEmptyField($offer, 'Unit') ?? $this->scalarNonEmptyField($offer, 'Measure'),
                'offer_date' => $this->scalarNonEmptyField($offer, 'OfferDate'),
                'supplier_name' => $this->scalarNonEmptyField($offer, 'SupplierName')
                    ?? $this->scalarNonEmptyField($offer, 'Supplier/Name')
                    ?? $this->scalarNonEmptyField($offer, 'Company/Name')
                    ?? $this->scalarNonEmptyField($offer, 'Organization/Name'),
                'inn' => $this->scalarNonEmptyField($offer, 'INN')
                    ?? $this->scalarNonEmptyField($offer, 'Supplier/INN')
                    ?? $this->scalarNonEmptyField($offer, 'Company/INN')
                    ?? $this->scalarNonEmptyField($offer, 'Organization/INN'),
                'kpp' => $this->scalarNonEmptyField($offer, 'KPP')
                    ?? $this->scalarNonEmptyField($offer, 'Supplier/KPP')
                    ?? $this->scalarNonEmptyField($offer, 'Company/KPP')
                    ?? $this->scalarNonEmptyField($offer, 'Organization/KPP'),
                'winner' => $this->nullableBoolField($offer, ['Winner', 'winner', 'IsWinner', 'isWinner']),
                'price_cur' => $priceCur,
                'price_base' => $this->scalarNonEmptyField($offer, 'PriceBase')
                    ?? $this->scalarNonEmptyField($offer, 'Price/PriceBase'),
                'estimate_without_vat' => $estimateWithoutVat,
                'offer_without_vat' => $offerWithoutVat,
                'offer_with_vat' => $offerWithVat,
                'transport_cost' => $this->scalarNonEmptyField($offer, 'Transport/PriceTotalCur')
                    ?? $this->scalarNonEmptyField($offer, 'Transport/PriceCur')
                    ?? $this->scalarNonEmptyField($offer, 'TransportCur')
                    ?? $this->scalarNonEmptyField($offer, 'Transport'),
                'zsr_cost' => $this->scalarNonEmptyField($offer, 'WarehouseCur') ?? $this->scalarNonEmptyField($offer, 'ZsrCost'),
                'raw_fields' => $this->extractUnmappedXmlFields($offer, self::MARKET_OFFER_KNOWN_LEAF_PATHS),
            ];
        }

        return $offers;
    }

    /**
     * @param  array{index: ?int, num: ?string, name: ?string}  $section
     * @return array{
     *     kind: string,
     *     section_index: ?int,
     *     section_num: ?string,
     *     section_name: ?string,
     *     num: ?string,
     *     code: ?string,
     *     name: ?string,
     *     price_cur: ?string,
     *     price_base: ?string
     * }
     */
    private function summaryOrObjectRow(SimpleXMLElement $node, string $tag, array $section, bool $allowCostFallback = true): array
    {
        $num = $this->nonEmptyField($node, 'Num') ?? $this->nonEmptyField($node, 'Number');
        $code = $this->nonEmptyField($node, 'Code');
        $name = $this->nonEmptyField($node, 'Name') ?? $this->nonEmptyField($node, 'Caption') ?? $this->nonEmptyField($node, 'Title');
        $priceCur = $this->nonEmptyField($node, 'PriceCur')
            ?? $this->nonEmptyField($node, 'Total')
            ?? $this->nonEmptyField($node, 'Totals/PriceCur')
            ?? $this->nonEmptyField($node, 'Totals/Total')
            ?? $this->nonEmptyField($node, 'EstimatePrice/Total')
            ?? $this->nonEmptyField($node, 'ObjectPrice/Total')
            ?? $this->nonEmptyField($node, 'SummaryPrice/Total')
            ?? $this->nonEmptyField($node, 'ChapterPrice/Total');
        $priceBase = $this->nonEmptyField($node, 'PriceBase')
            ?? $this->nonEmptyField($node, 'Totals/PriceBase');

        if ($allowCostFallback) {
            $num ??= $this->nonEmptyField($node, 'Cost/Num');
            $code ??= $this->nonEmptyField($node, 'Cost/Code');
            $name ??= $this->nonEmptyField($node, 'Cost/Name');
            $priceCur ??= $this->nonEmptyField($node, 'Cost/Totals/PriceCur') ?? $this->nonEmptyField($node, 'Cost/PriceCur');
            $priceBase ??= $this->nonEmptyField($node, 'Cost/Totals/PriceBase') ?? $this->nonEmptyField($node, 'Cost/PriceBase');
        }

        return [
            'kind' => strtolower($tag),
            'section_index' => $section['index'],
            'section_num' => $section['num'],
            'section_name' => $section['name'],
            'num' => $num,
            'code' => $code,
            'name' => $name,
            'price_cur' => $priceCur,
            'price_base' => $priceBase,
        ];
    }

    /**
     * @param  array{
     *     kind: string,
     *     section_index: ?int,
     *     section_num: ?string,
     *     section_name: ?string,
     *     num: ?string,
     *     code: ?string,
     *     name: ?string,
     *     price_cur: ?string,
     *     price_base: ?string
     * }  $row
     */
    private function hasSummaryRowData(array $row): bool
    {
        return $row['num'] !== null
            || $row['code'] !== null
            || $row['name'] !== null
            || $row['price_cur'] !== null
            || $row['price_base'] !== null;
    }

    /** @return array{kind: 'explanatory_note', ...} */
    private function explanatoryNoteBlock(SimpleXMLElement $node, string $tag): array
    {
        return [
            'kind' => 'explanatory_note',
            'block' => $tag,
            'name' => $this->nonEmptyField($node, 'Name')
                ?? $this->nonEmptyField($node, 'ObjectName')
                ?? $this->nonEmptyField($node, 'ConstructionName')
                ?? $this->nonEmptyField($node, 'ProjectName')
                ?? $this->nonEmptyField($node, 'DocName')
                ?? $this->nonEmptyField($node, 'Title')
                ?? $this->nonEmptyField($node, 'Description'),
            'code' => $this->nonEmptyField($node, 'Code')
                ?? $this->nonEmptyField($node, 'Cipher')
                ?? $this->nonEmptyField($node, 'DocNumber')
                ?? $this->nonEmptyField($node, 'ObjectID'),
            'price_cur' => $this->nonEmptyField($node, 'EstimatedCost')
                ?? $this->nonEmptyField($node, 'TotalCost')
                ?? $this->nonEmptyField($node, 'Cost')
                ?? $this->nonEmptyField($node, 'PriceCur'),
        ];
    }

    /** @return array<string, ?string> */
    private function extractSectionPrice(SimpleXMLElement $node): array
    {
        $fields = [
            'direct' => 'Direct',
            'workers_salary' => 'WorkersSalary',
            'machinist_salary' => 'MachinistSalary',
            'salary' => 'Salary',
            'machines' => 'Machines',
            'materials' => 'Materials',
            'equipment' => 'Equipment',
            'equipment_ext' => 'EquipmentExt',
            'equipment_transport' => 'EquipmentTransport',
            'overhead' => 'Overhead',
            'profit' => 'Profit',
            'building' => 'Building',
            'mounting' => 'Mounting',
            'restoration' => 'Restoration',
            'commissioning' => 'Commissioning',
            'transport' => 'Transport',
            'other' => 'Other',
            'total' => 'Total',
        ];

        $result = [];
        foreach ($fields as $key => $xmlTag) {
            $value = $this->field($node, $xmlTag);
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function extractTypedResources(SimpleXMLElement $node): array
    {
        $resourceTags = ['Resource', 'Material', 'Machine', 'Equipment', 'Transport', 'Worker'];
        $result = [];

        if (isset($node->Resources)) {
            foreach ($node->Resources->children() ?? [] as $child) {
                $tag = $child->getName();
                if (in_array($tag, $resourceTags, true)) {
                    $result[] = $this->mapResourceElement($child, strtolower($tag));
                }
            }
        }

        if (isset($node->Cost->Resources)) {
            foreach ($node->Cost->Resources->children() ?? [] as $child) {
                $tag = $child->getName();
                if (in_array($tag, $resourceTags, true)) {
                    $result[] = $this->mapResourceElement($child, strtolower($tag));
                }
            }
        }

        foreach ($node->children() ?? [] as $child) {
            $tag = $child->getName();
            if (in_array($tag, ['Material', 'Machine', 'Equipment', 'Transport', 'Worker'], true)) {
                $result[] = $this->mapResourceElement($child, strtolower($tag));
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function mapResourceElement(SimpleXMLElement $child, string $resourceType): array
    {
        $isDeductible = $this->boolField($child, ['isReturn', 'IsReturnMat', 'isReturnMat', 'IsDeductible', 'is_deductible']);

        return [
            'resource_type' => $resourceType,
            'num' => $this->nonEmptyField($child, 'Num'),
            'type' => $this->nonEmptyField($child, 'Type'),
            'code' => $this->nonEmptyField($child, 'Code'),
            'name' => $this->nonEmptyField($child, 'Name'),
            'unit' => $this->nonEmptyField($child, 'Unit'),
            'quantity' => $this->nonEmptyField($child, 'Quantity'),
            'quantity_formula' => $this->nonEmptyField($child, 'QuantityFormula'),
            'quantity_total' => $this->nonEmptyField($child, 'QuantityTotal'),
            'is_deductible' => $isDeductible,
            'price_cur' => $this->nonEmptyField($child, 'PriceCur') ?? $this->nonEmptyField($child, 'PriceTotalCur'),
            'price_base' => $this->nonEmptyField($child, 'PriceBase') ?? $this->nonEmptyField($child, 'PriceTotalBase'),
            'price_per_unit_cur' => $this->nonEmptyField($child, 'PricePerUnitCur'),
            'price_per_unit_base' => $this->nonEmptyField($child, 'PricePerUnitBase'),
            'transport_cost' => $this->nonEmptyField($child, 'Transport/PriceTotalCur')
                ?? $this->nonEmptyField($child, 'Transport/PriceCur')
                ?? $this->nonEmptyField($child, 'Transport/PriceTotalBase')
                ?? $this->nonEmptyField($child, 'Transport/PriceBase')
                ?? $this->nonEmptyField($child, 'TResourceExt/Transport/PriceTotalCur')
                ?? $this->nonEmptyField($child, 'TResourceExt/Transport/PriceCur')
                ?? $this->nonEmptyField($child, 'TResourceExt/Transport')
                ?? $this->nonEmptyField($child, 'TransportCur')
                ?? $this->nonEmptyField($child, 'Transport'),
            'zsr_cost' => $this->nonEmptyField($child, 'WarehouseCur') ?? $this->nonEmptyField($child, 'WarehouseBase') ?? $this->nonEmptyField($child, 'TResourceExt/WarehouseCur') ?? $this->nonEmptyField($child, 'ZsrCost'),
        ];
    }

    private function nonEmptyField(SimpleXMLElement $node, string $path): ?string
    {
        $value = $this->field($node, $path);

        return ($value !== null && $value !== '') ? $value : null;
    }

    private function field(SimpleXMLElement $node, string $path): ?string
    {
        foreach (explode('/', $path) as $part) {
            if (isset($node[$part])) {
                $attribute = $node[$part];

                return (string) $attribute;
            }
            if (! isset($node->{$part})) {
                return null;
            }
            $child = $node->{$part};
            if (! $child instanceof SimpleXMLElement) {
                return null;
            }
            $node = $child;
        }

        if (isset($node['Value'])) {
            $value = $node['Value'];

            return (string) $value;
        }

        $text = trim((string) $node);
        if ($text === '' && $node->count() > 0) {
            return null;
        }

        return $text;
    }

    /**
     * Reads a strictly scalar non-empty value, returning `null` if the target node is a container element with children.
     */
    private function scalarNonEmptyField(SimpleXMLElement $node, string $path): ?string
    {
        foreach (explode('/', $path) as $part) {
            if (isset($node[$part])) {
                $value = trim((string) $node[$part]);

                return $value !== '' ? $value : null;
            }
            if (! isset($node->{$part})) {
                return null;
            }
            $child = $node->{$part};
            if (! $child instanceof SimpleXMLElement) {
                return null;
            }
            $node = $child;
        }

        if (isset($node['Value'])) {
            $value = trim((string) $node['Value']);

            return $value !== '' ? $value : null;
        }

        if (($node->children()?->count() ?? 0) > 0) {
            return null;
        }

        $text = trim((string) $node);

        return $text !== '' ? $text : null;
    }

    /**
     * @param  list<string>  $knownLeafPaths
     * @param  list<string>  $excludedBranchTags
     * @return array<string, mixed>
     */
    private function extractUnmappedXmlFields(
        SimpleXMLElement $node,
        array $knownLeafPaths = [],
        array $excludedBranchTags = [],
        string $prefix = '',
    ): array {
        $result = [];

        foreach ($node->attributes() ?? [] as $attrName => $attrVal) {
            $attrText = trim((string) $attrVal);
            if ($attrText !== '') {
                $result['@'.(string) $attrName] = $attrText;
            }
        }

        $valuesByTag = [];

        foreach ($node->children() ?? [] as $child) {
            $tag = $child->getName();
            if ($prefix === '' && in_array($tag, $excludedBranchTags, true)) {
                continue;
            }

            $path = $prefix === '' ? $tag : $prefix.'/'.$tag;
            $hasChildren = ($child->children()?->count() ?? 0) > 0;
            $hasAttributes = ($child->attributes()?->count() ?? 0) > 0;

            if (! $hasChildren && ! $hasAttributes) {
                if (in_array($path, $knownLeafPaths, true)) {
                    continue;
                }
                $text = trim((string) $child);
                if ($text === '') {
                    continue;
                }
                $value = $text;
            } elseif ($hasChildren) {
                $nested = $this->extractUnmappedXmlFields($child, $knownLeafPaths, [], $path);
                $directText = trim((string) $child);
                if ($directText !== '' && ! in_array($path, $knownLeafPaths, true)) {
                    $nested['#text'] = $directText;
                }
                if ($nested === []) {
                    continue;
                }
                $value = $nested;
            } else {
                $attrMap = [];
                foreach ($child->attributes() as $aName => $aVal) {
                    $aText = trim((string) $aVal);
                    if ($aText !== '') {
                        $attrMap['@'.(string) $aName] = $aText;
                    }
                }
                $text = trim((string) $child);
                if ($text !== '' && ! in_array($path, $knownLeafPaths, true)) {
                    $attrMap['#text'] = $text;
                }
                if ($attrMap === []) {
                    continue;
                }
                $value = $attrMap;
            }

            $valuesByTag[$tag][] = $value;
        }

        foreach ($valuesByTag as $tag => $values) {
            $result[$tag] = count($values) === 1 ? $values[0] : $values;
        }

        return $result;
    }

    /** @param list<string> $paths */
    private function nullableBoolField(SimpleXMLElement $node, array $paths): ?bool
    {
        foreach ($paths as $path) {
            $val = $this->scalarNonEmptyField($node, $path);
            if ($val === null) {
                continue;
            }
            $normalized = mb_strtolower(trim($val), 'UTF-8');
            if (in_array($normalized, ['1', 'true', 'yes', 'да'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'нет'], true)) {
                return false;
            }
        }

        return null;
    }

    /** @param list<string> $paths */
    private function boolField(SimpleXMLElement $node, array $paths): bool
    {
        foreach ($paths as $path) {
            $val = $this->field($node, $path);
            if ($val !== null && $val !== '') {
                return in_array(mb_strtolower(trim($val), 'UTF-8'), ['1', 'true', 'yes', 'да'], true);
            }
        }

        return false;
    }

    /** @return list<array<string, ?string>> */
    private function children(SimpleXMLElement $node, string $path): array
    {
        $parts = explode('/', $path);
        $leaf = array_pop($parts);
        foreach ($parts as $part) {
            if (! isset($node->{$part})) {
                return [];
            }
            $node = $node->{$part};
        }
        $result = [];
        $children = $node->{$leaf} ?? null;
        if (! $children instanceof SimpleXMLElement) {
            return [];
        }
        foreach ($children as $child) {
            $result[] = [
                'num' => $this->nonEmptyField($child, 'Num'),
                'type' => $this->nonEmptyField($child, 'Type'),
                'code' => $this->nonEmptyField($child, 'Code'),
                'name' => $this->nonEmptyField($child, 'Name'),
                'unit' => $this->nonEmptyField($child, 'Unit'),
                'quantity' => $this->nonEmptyField($child, 'Quantity'),
                'price_cur' => $this->nonEmptyField($child, 'PriceCur'),
                'price_base' => $this->nonEmptyField($child, 'PriceBase'),
                'file_id' => $this->nonEmptyField($child, 'FileID') ?? $this->nonEmptyField($child, 'FileId'),
                'page_number' => $this->nonEmptyField($child, 'PageNumber'),
                'property_value' => $this->nonEmptyField($child, 'propertyValue') ?? $this->nonEmptyField($child, 'PropertyValue'),
            ];
        }

        return $result;
    }
}
