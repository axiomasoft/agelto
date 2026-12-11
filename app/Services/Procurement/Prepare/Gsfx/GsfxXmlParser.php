<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Gsfx;

use App\Dto\Procurement\Prepare\Gsfx\GsfxChapter;
use App\Dto\Procurement\Prepare\Gsfx\GsfxCoefficient;
use App\Dto\Procurement\Prepare\Gsfx\GsfxIndex;
use App\Dto\Procurement\Prepare\Gsfx\GsfxIndexCatalog;
use App\Dto\Procurement\Prepare\Gsfx\GsfxPosition;
use App\Dto\Procurement\Prepare\Gsfx\GsfxResource;
use App\Dto\Procurement\Prepare\Gsfx\GsfxTzm2022;
use App\Support\Numbers\DecimalNormalizer;
use SimpleXMLElement;

final readonly class GsfxXmlParser
{
    /**
     * @param  array<string, int>  $unmapped
     * @return list<GsfxChapter>
     */
    public function parseChapters(SimpleXMLElement $xml, array &$unmapped): array
    {
        $chapters = [];

        if (isset($xml->Chapters)) {
            $this->tallyUnreadAttributes($xml->Chapters, 'Chapters', [], $unmapped);
        }

        foreach ($xml->Chapters->Chapter ?? [] as $chapterNode) {
            $chapters[] = $this->parseChapter($chapterNode, $unmapped);
        }

        return $chapters;
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    private function parseChapter(SimpleXMLElement $chapterNode, array &$unmapped): GsfxChapter
    {
        $this->tallyUnreadAttributes($chapterNode, 'Chapter', ['Caption', 'SysID'], $unmapped);

        $positions = [];
        $subChapters = [];
        $chapterTotal = null;
        $chapterTotalParts = null;
        $summaryCaption = null;
        $summaryTotal = null;
        $summaryParts = null;

        foreach ($chapterNode->children() ?? [] as $child) {
            $name = $child->getName();

            if ($name === 'Position') {
                $positions[] = $this->parsePosition($child, $unmapped);

                continue;
            }
            if ($name === 'Chapter') {
                $subChapters[] = $this->parseChapter($child, $unmapped);

                continue;
            }
            if ($name === 'Chapters') {
                $this->tallyUnreadAttributes($child, 'Chapters', [], $unmapped);
                foreach ($child->Chapter ?? [] as $nested) {
                    $subChapters[] = $this->parseChapter($nested, $unmapped);
                }

                continue;
            }
            if ($name === 'Total') {
                [$chapterTotal, $chapterTotalParts] = $this->extractSummaryMoneyNode($child, 'Total', $unmapped);

                continue;
            }
            if ($name === 'Summary') {
                $summaryCaption = $this->attr($child, 'Caption');
                [$summaryTotal, $summaryParts] = $this->extractSummaryMoneyNode($child, 'Summary', $unmapped);

                continue;
            }

            $this->tally($unmapped, $name);
        }

        return new GsfxChapter(
            caption: (string) $chapterNode['Caption'],
            sys_id: $this->attr($chapterNode, 'SysID'),
            positions: $positions,
            chapters: $subChapters,
            total: $chapterTotal,
            total_parts: $chapterTotalParts,
            summary_caption: $summaryCaption,
            summary_total: $summaryTotal,
            summary_parts: $summaryParts,
        );
    }

    /**
     * @param  array<string, int>  $unmapped
     * @return list<GsfxCoefficient>
     */
    public function parseCoefficients(SimpleXMLElement $koefficientsNode, array &$unmapped): array
    {
        $this->tallyUnreadAttributes($koefficientsNode, 'Koefficients', [], $unmapped);

        $coefficients = [];

        foreach ($koefficientsNode->K ?? [] as $kNode) {
            $this->tallyUnreadAttributes(
                $kNode,
                'K',
                ['Caption', 'Code', 'Options', 'Value_OZ', 'Value_EM', 'Value_ZM', 'Value_MT', 'Level', 'AllVidRabs', 'VrGroupsLinks'],
                $unmapped,
            );

            $coefficients[] = new GsfxCoefficient(
                caption: (string) $kNode['Caption'],
                code: $this->attr($kNode, 'Code'),
                options: $this->attr($kNode, 'Options'),
                value_oz: $this->attr($kNode, 'Value_OZ'),
                value_em: $this->attr($kNode, 'Value_EM'),
                value_zm: $this->attr($kNode, 'Value_ZM'),
                value_mt: $this->attr($kNode, 'Value_MT'),
                level: $this->attr($kNode, 'Level'),
                all_vid_rabs: $this->attr($kNode, 'AllVidRabs'),
                vr_groups_links: $this->attr($kNode, 'VrGroupsLinks'),
            );
        }

        return $coefficients;
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    public function parseIndexCatalog(SimpleXMLElement $xml, array &$unmapped): ?GsfxIndexCatalog
    {
        if (! isset($xml->Indexes)) {
            return null;
        }

        $indexesNode = $xml->Indexes;
        $this->tallyUnreadAttributes($indexesNode, 'Indexes', [], $unmapped);

        return new GsfxIndexCatalog(
            positions: isset($indexesNode->IndexesPos)
                ? $this->parseIndexSubCatalog($indexesNode->IndexesPos, 'IndexesPos', $unmapped)
                : [],
            resources: isset($indexesNode->IndexesRes)
                ? $this->parseIndexSubCatalog($indexesNode->IndexesRes, 'IndexesRes', $unmapped)
                : [],
        );
    }

    /**
     * @param  list<string>  $read
     * @param  array<string, int>  $unmapped
     */
    public function tallyUnreadAttributes(SimpleXMLElement $node, string $tag, array $read, array &$unmapped): void
    {
        foreach ($node->attributes() ?? [] as $name => $value) {
            $name = (string) $name;

            if (! in_array($name, $read, true)) {
                $this->tally($unmapped, "{$tag}@{$name}");
            }
        }
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    public function tally(array &$unmapped, string $tag): void
    {
        $unmapped[$tag] = ($unmapped[$tag] ?? 0) + 1;
    }

    public function attr(SimpleXMLElement $node, string $name): ?string
    {
        return isset($node[$name]) ? (string) $node[$name] : null;
    }

    /**
     * @param  array<string, int>  $unmapped
     * @return array<string, GsfxIndex>
     */
    private function parseIndexSubCatalog(SimpleXMLElement $subCatalogNode, string $tag, array &$unmapped): array
    {
        $this->tallyUnreadAttributes($subCatalogNode, $tag, [], $unmapped);

        $entries = [];

        foreach ($subCatalogNode->Index ?? [] as $indexNode) {
            $this->tallyUnreadAttributes($indexNode, 'Index', ['Code', 'Caption', 'MT', 'EM'], $unmapped);

            $code = (string) $indexNode['Code'];

            if (isset($entries[$code])) {
                $this->tally($unmapped, 'Indexes@DuplicateCode');

                continue;
            }

            $entries[$code] = new GsfxIndex(
                code: $code,
                caption: (string) $indexNode['Caption'],
                mt: $this->attr($indexNode, 'MT'),
                em: $this->attr($indexNode, 'EM'),
            );
        }

        return $entries;
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    private function parsePosition(SimpleXMLElement $positionNode, array &$unmapped): GsfxPosition
    {
        $this->tallyUnreadAttributes(
            $positionNode,
            'Position',
            ['Caption', 'Number', 'Code', 'Obosn', 'Units', 'Quantity', 'IndexCode', 'Vr2001'],
            $unmapped,
        );

        $resources = [];
        $coefficients = [];
        $priceBase = null;
        $priceCurr = null;
        $priceBaseParts = null;
        $priceCurrParts = null;
        $totalCurr = null;
        $totalParts = null;
        $warnings = [];
        $quantity = $this->attr($positionNode, 'Quantity');

        foreach ($positionNode->children() ?? [] as $child) {
            $name = $child->getName();

            if ($name === 'Resources') {
                foreach ($this->parseResources($child, $unmapped) as $resource) {
                    $resources[] = $resource;
                }

                continue;
            }
            if ($name === 'Koefficients') {
                foreach ($this->parseCoefficients($child, $unmapped) as $coefficient) {
                    $coefficients[] = $coefficient;
                }

                continue;
            }

            if ($name === 'Quantity') {
                $quantity = $this->readQuantityResult($child, $quantity, $unmapped);
            } elseif ($name === 'PriceBase') {
                [$priceBase, $priceBaseParts] = $this->priceDetails($child, $unmapped, $warnings);
            } elseif ($name === 'PriceCurr') {
                [$priceCurr, $priceCurrParts] = $this->priceDetails($child, $unmapped, $warnings);
            } elseif ($name === 'Total') {
                [$totalCurr, $totalParts] = $this->extractSummaryMoneyNode($child, 'Total', $unmapped);
            } else {
                $this->tally($unmapped, $name);
            }
        }

        $indices = [];
        foreach ($resources as $resource) {
            if ($resource->index_code !== null && ! in_array($resource->index_code, $indices, true)) {
                $indices[] = $resource->index_code;
            }
        }

        $rawCode = $this->attr($positionNode, 'Code');
        $obosn = $this->attr($positionNode, 'Obosn');
        $effectiveCode = ($rawCode !== null && trim($rawCode) !== '') ? $rawCode : (($obosn !== null && trim($obosn) !== '') ? $obosn : null);

        return new GsfxPosition(
            name: (string) $positionNode['Caption'],
            number: $this->attr($positionNode, 'Number'),
            code: $effectiveCode,
            unit: $this->attr($positionNode, 'Units'),
            quantity: $quantity,
            index_code: $this->attr($positionNode, 'IndexCode'),
            work_type_id: $this->attr($positionNode, 'Vr2001'),
            price_base: $priceBase,
            price_curr: $priceCurr,
            indices: $indices,
            coefficients: $coefficients,
            resources: $resources,
            price_base_parts: $priceBaseParts,
            price_curr_parts: $priceCurrParts,
            warnings: array_values(array_unique($warnings)),
            total_curr: $totalCurr,
            total_parts: $totalParts,
        );
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    private function readQuantityResult(SimpleXMLElement $quantityNode, ?string $fallback, array &$unmapped): ?string
    {
        $this->tallyUnreadAttributes($quantityNode, 'Quantity', ['Result'], $unmapped);

        return $this->attr($quantityNode, 'Result') ?? $fallback;
    }

    /**
     * @param  array<string, int>  $unmapped
     * @return list<GsfxResource>
     */
    private function parseResources(SimpleXMLElement $resourcesNode, array &$unmapped): array
    {
        $this->tallyUnreadAttributes($resourcesNode, 'Resources', [], $unmapped);

        $resources = [];
        $knownTypes = ['Mat', 'Mch', 'Equipment', 'Work', 'Tzr', 'Tzm'];

        foreach ($resourcesNode->children() ?? [] as $child) {
            $name = $child->getName();

            if (! in_array($name, $knownTypes, true)) {
                $this->tally($unmapped, $name);

                continue;
            }

            $this->tallyUnreadAttributes(
                $child,
                $name,
                ['Caption', 'Code', 'Units', 'Quantity', 'IndexCode'],
                $unmapped,
            );

            $priceBase = null;
            $priceCurr = null;
            $tzm2022 = null;
            foreach ($child->children() ?? [] as $subNode) {
                match ($subNode->getName()) {
                    'PriceBase' => $priceBase = $this->priceValue($subNode, $unmapped),
                    'PriceCurr' => $priceCurr = $this->priceValue($subNode, $unmapped),
                    'Tzm2022' => $tzm2022 = $this->parseTzm2022($subNode, $unmapped),
                    default => $this->tally($unmapped, $subNode->getName()),
                };
            }

            $resources[] = new GsfxResource(
                resource_type: $name,
                name: (string) $child['Caption'],
                code: $this->attr($child, 'Code'),
                unit: $this->attr($child, 'Units'),
                quantity: $this->attr($child, 'Quantity'),
                price_base: $priceBase,
                price_curr: $priceCurr,
                index_code: $this->attr($child, 'IndexCode'),
                tzm2022: $tzm2022,
            );
        }

        return $resources;
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    private function parseTzm2022(SimpleXMLElement $node, array &$unmapped): GsfxTzm2022
    {
        $this->tallyUnreadAttributes($node, 'Tzm2022', ['WorkClass', 'Quantity', 'Price'], $unmapped);

        return new GsfxTzm2022(
            work_class: $this->attr($node, 'WorkClass'),
            quantity: $this->attr($node, 'Quantity'),
            price: $this->attr($node, 'Price'),
        );
    }

    /**
     * @param  array<string, int>  $unmapped
     * @param  list<string>  $warnings
     * @return array{0: ?string, 1: array<string, ?string>|null}
     */
    private function priceDetails(SimpleXMLElement $priceNode, array &$unmapped, array &$warnings): array
    {
        $value = $this->priceValue($priceNode, $unmapped, $warnings);
        $parts = [
            'pz' => $this->nonEmptyAttr($priceNode, 'PZ'),
            'oz' => $this->nonEmptyAttr($priceNode, 'OZ'),
            'em' => $this->nonEmptyAttr($priceNode, 'EM'),
            'zm' => $this->nonEmptyAttr($priceNode, 'ZM'),
            'mt' => $this->nonEmptyAttr($priceNode, 'MT'),
        ];

        $hasParts = array_filter($parts, static fn (?string $item): bool => $item !== null) !== [];

        return [$value, $hasParts ? $parts : null];
    }

    /**
     * @param  array<string, int>  $unmapped
     * @param  list<string>  $warnings
     */
    private function priceValue(SimpleXMLElement $priceNode, array &$unmapped, array &$warnings = []): ?string
    {
        $this->tallyUnreadAttributes($priceNode, $priceNode->getName(), ['Value', 'PZ', 'OZ', 'EM', 'ZM', 'MT'], $unmapped);

        $value = $this->nonEmptyAttr($priceNode, 'Value');
        if ($value !== null) {
            return $value;
        }

        $pz = $this->nonEmptyAttr($priceNode, 'PZ');
        if ($pz !== null) {
            return $pz;
        }

        $ozRaw = $this->nonEmptyAttr($priceNode, 'OZ');
        $emRaw = $this->nonEmptyAttr($priceNode, 'EM');
        $mtRaw = $this->nonEmptyAttr($priceNode, 'MT');

        if ($ozRaw !== null || $emRaw !== null) {
            $oz = $ozRaw === null ? '0' : DecimalNormalizer::normalize($ozRaw, allowLeadingDot: true);
            $em = $emRaw === null ? '0' : DecimalNormalizer::normalize($emRaw, allowLeadingDot: true);
            $mt = $mtRaw === null ? '0' : DecimalNormalizer::normalize($mtRaw, allowLeadingDot: true);

            if ($oz === null || $em === null || $mt === null) {
                $this->tally($unmapped, "{$priceNode->getName()}@UnparsableComponent");
                $warnings[] = "{$priceNode->getName()}:unparsable_cost_component";

                return null;
            }

            return bcround(bcadd(bcadd($oz, $em, 10), $mt, 10), 2);
        }

        if ($mtRaw !== null && DecimalNormalizer::normalize($mtRaw, allowLeadingDot: true) === null) {
            $this->tally($unmapped, "{$priceNode->getName()}@UnparsableComponent");
            $warnings[] = "{$priceNode->getName()}:unparsable_cost_component";

            return null;
        }

        return $mtRaw;
    }

    /**
     * Parses summary/consolidated GSFX `<Total .../>` and `<Summary .../>` nodes
     * (used in ССРСС `DocType=sdtConsCalc` / ОС `sdtObjCalc`).
     *
     * @param  array<string, int>  $unmapped
     * @return array{0: ?string, 1: ?array<string, ?string>}
     */
    private function extractSummaryMoneyNode(SimpleXMLElement $node, string $tag, array &$unmapped): array
    {
        $this->tallyUnreadAttributes(
            $node,
            $tag,
            ['Total', 'Caption', 'Sroy', 'Stroy', 'Mont', 'Equip', 'Other', 'Obor', 'Proch'],
            $unmapped,
        );

        $total = $this->nonEmptyAttr($node, 'Total');
        $parts = [
            'construction' => $this->nonEmptyAttr($node, 'Sroy') ?? $this->nonEmptyAttr($node, 'Stroy'),
            'installation' => $this->nonEmptyAttr($node, 'Mont'),
            'equipment' => $this->nonEmptyAttr($node, 'Equip') ?? $this->nonEmptyAttr($node, 'Obor'),
            'other' => $this->nonEmptyAttr($node, 'Other') ?? $this->nonEmptyAttr($node, 'Proch'),
        ];
        $hasParts = array_filter($parts, static fn (?string $v): bool => $v !== null) !== [];

        return [$total, $hasParts ? $parts : null];
    }

    private function nonEmptyAttr(SimpleXMLElement $node, string $name): ?string
    {
        if (! isset($node[$name])) {
            return null;
        }

        $value = trim((string) $node[$name]);

        return $value !== '' ? $value : null;
    }
}
