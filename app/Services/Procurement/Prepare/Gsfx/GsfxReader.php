<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Gsfx;

use App\Dto\Procurement\Prepare\Gsfx\GsfxAddZatr;
use App\Dto\Procurement\Prepare\Gsfx\GsfxAddZatrGlava;
use App\Dto\Procurement\Prepare\Gsfx\GsfxChapter;
use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Dto\Procurement\Prepare\Gsfx\GsfxPassport;
use App\Dto\Procurement\Prepare\Gsfx\GsfxWorkType;
use App\Dto\Procurement\Prepare\Gsfx\GsfxWorkTypeGroup;
use SimpleXMLElement;

/**
 * Разбор `Properties.txt` + `Data.xml` контейнера ГрандСметы в {@see GsfxDocument}.
 * Кодировка обеих частей — `windows-1251` явно объявленная, без автодетекции. XML небезопасен по
 * умолчанию (XXE): `DOCTYPE`/`ENTITY` отклоняются ДО парсинга явной проверкой байт, парсинг —
 * `LIBXML_NONET` без `LIBXML_NOENT`/`LIBXML_DTDLOAD` (внешние сущности не резолвятся).
 */
final readonly class GsfxReader
{
    public function __construct(
        private GsfxXmlParser $xmlParser = new GsfxXmlParser,
    ) {}

    /**
     * @throws GsfxUnreadableException Битый/небезопасный XML.
     */
    public function parse(string $propertiesRaw, string $dataXmlRaw): GsfxDocument
    {
        $this->guardAgainstXxe($dataXmlRaw);
        $decodedXml = $this->decode(raw: $dataXmlRaw, xml: true);
        $this->guardAgainstXxe($decodedXml);

        $xml = $this->loadXml($decodedXml);

        $unmapped = [];

        $this->xmlParser->tallyUnreadAttributes($xml, 'Document', [], $unmapped);

        $chapters = $this->xmlParser->parseChapters($xml, $unmapped);
        $sourcePositions = $xml->xpath('//*[local-name()="Position"]');
        if (! is_array($sourcePositions) || count($sourcePositions) !== $this->countPositions($chapters)) {
            throw new GsfxUnreadableException('Не все позиции XML попали в разделы сметы.');
        }
        $workTypeGroups = $this->parseWorkTypeGroups($xml, $unmapped);
        $addZatrGlavas = $this->parseAddZatrGlavas($xml, $unmapped);
        $indexCatalog = $this->xmlParser->parseIndexCatalog($xml, $unmapped);
        $coefficients = [];
        foreach ($xml->Koefficients ?? [] as $koefficientsNode) {
            foreach ($this->xmlParser->parseCoefficients($koefficientsNode, $unmapped) as $coefficient) {
                $coefficients[] = $coefficient;
            }
        }
        $this->tallyUnmappedTopLevel($xml, $unmapped);

        return new GsfxDocument(
            passport: $this->parsePassport($this->decode($propertiesRaw), $xml),
            chapters: $chapters,
            work_type_groups: $workTypeGroups,
            add_zatr_glavas: $addZatrGlavas,
            index_catalog: $indexCatalog,
            coefficients: $coefficients,
            unmapped: $unmapped,
        );
    }

    /** @param list<GsfxChapter> $chapters */
    private function countPositions(array $chapters): int
    {
        $count = 0;
        foreach ($chapters as $chapter) {
            $count += count($chapter->positions) + $this->countPositions($chapter->chapters);
        }

        return $count;
    }

    private function guardAgainstXxe(string $rawXml): void
    {
        if (stripos($rawXml, '<!DOCTYPE') !== false || stripos($rawXml, '<!ENTITY') !== false) {
            throw new GsfxUnreadableException('Data.xml несёт DOCTYPE/ENTITY — отклонено (XXE)');
        }
    }

    private function decode(string $raw, bool $xml = false): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            return $this->requireUtf8(substr($raw, 3));
        }
        if (str_starts_with($raw, "\xFF\xFE")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\xFE\xFF")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($raw, "<\x00?\x00")) {
            return mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\x00<\x00?")) {
            return mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE');
        }

        if ($xml && preg_match('/^\s*<\?xml\b[^>]*\bencoding\s*=\s*(["\'])([\w-]+)\1[^>]*\?>/i', $raw, $matches) === 1) {
            $encoding = strtolower($matches[2]);
            if (in_array($encoding, ['utf-8', 'utf8'], true)) {
                return $this->requireUtf8($raw);
            }
            if (in_array($encoding, ['windows-1251', 'cp1251'], true)) {
                return mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
            }
        }

        return mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
    }

    private function requireUtf8(string $raw): string
    {
        if (! mb_check_encoding($raw, 'UTF-8')) {
            throw new GsfxUnreadableException('Содержимое GSFX объявлено как UTF-8, но содержит недопустимые байты.');
        }

        return $raw;
    }

    private function loadXml(string $utf8Xml): SimpleXMLElement
    {
        $withoutProlog = (string) preg_replace('/^\s*(?:\xEF\xBB\xBF)?<\?xml[^>]*\?>/i', '', $utf8Xml, limit: 1);

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $xml = simplexml_load_string($withoutProlog, options: LIBXML_NONET);
            $errors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            $detail = $errors === [] ? 'неизвестная ошибка XML' : trim($errors[0]->message);
            throw new GsfxUnreadableException("Data.xml не парсится: {$detail}");
        }

        return $xml;
    }

    private function parsePassport(string $propertiesUtf8, SimpleXMLElement $xml): GsfxPassport
    {
        $pairs = [];
        $lines = preg_split('/\r\n|\r|\n/', $propertiesUtf8);

        if ($lines === false) {
            throw new GsfxUnreadableException('Properties.txt не разбивается на строки.');
        }

        foreach ($lines as $line) {
            if (! str_contains($line, '=')) {
                continue;
            }

            $parts = explode('=', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }

            [$key, $value] = $parts;
            $pairs[trim($key)] = trim($value);
        }

        // Standalone XML exports carry passport fields in attributes instead of Properties.txt.
        if (isset($xml['ProgramVersion'])) {
            $pairs['GSmetaVersion'] ??= (string) $xml['ProgramVersion'];
        }
        if (isset($xml->Properties['LocNum'])) {
            $pairs['Attribs.LocNum'] ??= (string) $xml->Properties['LocNum'];
        }
        if (isset($xml->Properties['Object'])) {
            $pairs['Attribs.ObjName'] ??= (string) $xml->Properties['Object'];
        }

        return new GsfxPassport(
            doc_type: $pairs['DocType'] ?? null,
            loc_num: $pairs['Attribs.LocNum'] ?? null,
            object_name: $pairs['Attribs.ObjName'] ?? null,
            total: $pairs['Total'] ?? null,
            calc_method: $pairs['TotalCalcMethod'] ?? null,
            normative_base: $pairs['RegionInfo.RegionName'] ?? null,
            program_version: $pairs['GSmetaVersion'] ?? null,
            modified_at: $pairs['ModifyDate'] ?? null,
        );
    }

    /**
     * @param  array<string, int>  $unmapped
     * @return list<GsfxWorkTypeGroup>
     */
    private function parseWorkTypeGroups(SimpleXMLElement $xml, array &$unmapped): array
    {
        $groups = [];

        if (isset($xml->VidRab_Catalog)) {
            $this->xmlParser->tallyUnreadAttributes($xml->VidRab_Catalog, 'VidRab_Catalog', [], $unmapped);
        }

        foreach ($xml->VidRab_Catalog->Vids_Rab ?? [] as $blockNode) {
            $this->xmlParser->tallyUnreadAttributes($blockNode, 'Vids_Rab', ['Type'], $unmapped);

            $catalogType = $this->xmlParser->attr($blockNode, 'Type');

            foreach ($blockNode->VidRab_Group ?? [] as $groupNode) {
                $this->xmlParser->tallyUnreadAttributes($groupNode, 'VidRab_Group', ['Caption', 'ID'], $unmapped);

                $workTypes = [];

                foreach ($groupNode->Vid_Rab ?? [] as $vidRabNode) {
                    $this->xmlParser->tallyUnreadAttributes(
                        $vidRabNode,
                        'Vid_Rab',
                        ['Caption', 'ID', 'Category', 'NrCode', 'SpCode', 'Nacl', 'NaclCurr', 'Plan', 'PlanCurr'],
                        $unmapped,
                    );

                    $workTypes[] = new GsfxWorkType(
                        caption: (string) $vidRabNode['Caption'],
                        id: $this->xmlParser->attr($vidRabNode, 'ID'),
                        category: $this->xmlParser->attr($vidRabNode, 'Category'),
                        nr_code: $this->xmlParser->attr($vidRabNode, 'NrCode'),
                        sp_code: $this->xmlParser->attr($vidRabNode, 'SpCode'),
                        nacl: $this->xmlParser->attr($vidRabNode, 'Nacl'),
                        nacl_curr: $this->xmlParser->attr($vidRabNode, 'NaclCurr'),
                        plan: $this->xmlParser->attr($vidRabNode, 'Plan'),
                        plan_curr: $this->xmlParser->attr($vidRabNode, 'PlanCurr'),
                    );
                }

                $groups[] = new GsfxWorkTypeGroup(
                    caption: (string) $groupNode['Caption'],
                    id: $this->xmlParser->attr($groupNode, 'ID'),
                    catalog_type: $catalogType,
                    work_types: $workTypes,
                );
            }
        }

        return $groups;
    }

    /**
     * @param  array<string, int>  $unmapped
     * @return list<GsfxAddZatrGlava>
     */
    private function parseAddZatrGlavas(SimpleXMLElement $xml, array &$unmapped): array
    {
        $glavas = [];

        if (isset($xml->AddZatrats)) {
            $this->xmlParser->tallyUnreadAttributes($xml->AddZatrats, 'AddZatrats', [], $unmapped);
        }

        foreach ($xml->AddZatrats->AddZatrGlava ?? [] as $glavaNode) {
            $this->xmlParser->tallyUnreadAttributes($glavaNode, 'AddZatrGlava', ['Glava'], $unmapped);

            $items = [];

            foreach ($glavaNode->AddZatr ?? [] as $addZatrNode) {
                $this->xmlParser->tallyUnreadAttributes(
                    $addZatrNode,
                    'AddZatr',
                    ['Caption', 'Value', 'Formula', 'Options'],
                    $unmapped,
                );

                $items[] = new GsfxAddZatr(
                    caption: (string) $addZatrNode['Caption'],
                    value: $this->xmlParser->attr($addZatrNode, 'Value'),
                    formula: $this->xmlParser->attr($addZatrNode, 'Formula'),
                    options: $this->xmlParser->attr($addZatrNode, 'Options'),
                );
            }

            $glavas[] = new GsfxAddZatrGlava(
                glava: $this->xmlParser->attr($glavaNode, 'Glava'),
                items: $items,
            );
        }

        return $glavas;
    }

    /**
     * @param  array<string, int>  $unmapped
     */
    private function tallyUnmappedTopLevel(SimpleXMLElement $xml, array &$unmapped): void
    {
        $handled = ['Properties', 'Attachments', 'VidRab_Catalog', 'AddZatrats', 'Chapters', 'Indexes', 'Koefficients'];

        foreach ($xml->children() ?? [] as $child) {
            $name = $child->getName();

            if (! in_array($name, $handled, true)) {
                $this->xmlParser->tally($unmapped, $name);
            }
        }
    }
}
