<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Organization\OrganizationIdentifierData;
use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Details\CommonInfoData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Services\Platforms\Eis\EisXmlLoader;

/**
 * Разбор официальной XML-печатной формы извещения 44-ФЗ ЕИС
 * (`https://zakupki.gov.ru/epz/order/notice/printForm/viewXml.html?regNumber=...`).
 *
 * Поддерживает как современные схемы `<epNotification*>`, так и более ранние `<fcsNotification*>`.
 * Работает строго в памяти без сетевых XXE-обращений (`LIBXML_NONET`).
 *
 * @phpstan-type ParsedNotice array{
 *     regNumber: string,
 *     title: string,
 *     stage: string,
 *     stageConfirmed: bool,
 *     commonInfo: CommonInfoData,
 *     parties: list<PartyData>,
 *     documents: list<DocumentReference>,
 *     complete: bool,
 *     itemsComplete: bool,
 *     financingComplete: bool,
 *     partiesComplete: bool,
 *     documentsComplete: bool,
 *     partiesStats: array{containerPresent: bool, raw: int, accepted: int, skipped: int, duplicates: int, conflicting: int},
 *     documentsStats: array{containerPresent: bool, raw: int, accepted: int, skipped: int, excludedByPolicy: int, duplicates: int, conflicting: int},
 * }
 */
final readonly class EisXmlNoticeParser
{
    private const int IKZ_LENGTH = 36;

    /**
     * @param  list<string>  $allowedDocumentHosts
     * @return ParsedNotice|null
     */
    public function parse(string $xml, SourceIdentity $identity, array $allowedDocumentHosts = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru']): ?array
    {
        $parsed = $this->parseOrFailure($xml, $identity, $allowedDocumentHosts);

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * Как {@see parse()}, но вместо `null` сообщает типизированную причину отказа,
     * чтобы вызывающий код отличал сбой источника от реального изменения схемы.
     *
     * @param  list<string>  $allowedDocumentHosts
     * @return ParsedNotice|EisXmlParseFailure
     */
    public function parseOrFailure(string $xml, SourceIdentity $identity, array $allowedDocumentHosts = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru']): array|EisXmlParseFailure
    {
        $doc = EisXmlLoader::load($xml);
        if ($doc instanceof EisXmlParseFailure) {
            return $doc;
        }

        $xpath = new \DOMXPath($doc);

        $regNumber = $this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="purchaseNumber"]',
            '//*[local-name()="purchaseNumber"]',
        ]);
        if ($regNumber === null) {
            return EisXmlParseFailure::UnexpectedSchema;
        }
        if (preg_replace('/\D+/', '', $regNumber) !== $identity->value->value) {
            return EisXmlParseFailure::IdentityMismatch;
        }

        $title = $this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="purchaseObjectInfo"]',
            '//*[local-name()="purchaseObjectInfo"]',
        ]) ?? '';

        $confirmedStage = $this->confirmedStage($xpath);
        $stageConfirmed = $confirmedStage !== null;
        $stage = $confirmedStage ?? $this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="docType"]',
            '//*[local-name()="placingWay"]/*[local-name()="name"]',
        ]) ?? 'Размещение';

        // Предпочитаем точную НМЦК лота/извещения; избегаем подмены суммарным лимитом рамочного контракта при наличии maxPrice.
        $initialPriceRaw = $this->firstText($xpath, [
            '//*[local-name()="notificationInfo"]//*[local-name()="contractConditionsInfo"]/*[local-name()="maxPriceInfo"]/*[local-name()="maxPrice"]',
            '//*[local-name()="lot"]/*[local-name()="maxPrice"]',
            '//*[local-name()="maxPriceInfo"]/*[local-name()="maxPrice"]',
            '//*[local-name()="maxPriceInfo"]/*[local-name()="initialSum"]',
            '//*[local-name()="maxPrice"]',
        ]);
        $initialPrice = $initialPriceRaw !== null ? CardDomHelper::normalizeMoney($initialPriceRaw) : null;

        $ikzRaw = $this->firstText($xpath, [
            '//*[local-name()="IKZInfo"]/*[local-name()="purchaseCode"]',
            '//*[local-name()="purchaseCode"]',
        ]);
        $ikz = $this->splitIkz($ikzRaw);

        $etpName = $this->firstText($xpath, ['//*[local-name()="ETP"]/*[local-name()="name"]']);
        $etpUrl = $this->firstText($xpath, ['//*[local-name()="ETP"]/*[local-name()="url"]']);

        $contactLast = $this->firstText($xpath, ['//*[local-name()="contactPersonInfo"]/*[local-name()="lastName"]', '//*[local-name()="contactPerson"]/*[local-name()="lastName"]']);
        $contactFirst = $this->firstText($xpath, ['//*[local-name()="contactPersonInfo"]/*[local-name()="firstName"]', '//*[local-name()="contactPerson"]/*[local-name()="firstName"]']);
        $contactMiddle = $this->firstText($xpath, ['//*[local-name()="contactPersonInfo"]/*[local-name()="middleName"]', '//*[local-name()="contactPerson"]/*[local-name()="middleName"]']);
        $contactParts = array_values(array_filter([$contactLast, $contactFirst, $contactMiddle], static fn (?string $s): bool => $s !== null && $s !== ''));
        $contactName = $contactParts !== [] ? implode(' ', $contactParts) : null;
        $contactEmail = $this->firstText($xpath, [
            '//*[local-name()="purchaseResponsibleInfo"]/*[local-name()="contactEMail"]',
            '//*[local-name()="purchaseResponsible"]/*[local-name()="contactEMail"]',
            '//*[local-name()="contactEMail"]',
        ]);

        ['parties' => $parties, 'stats' => $partiesStats] = $this->extractParties($xpath);
        ['documents' => $documents, 'stats' => $documentsStats] = $this->extractDocuments($xpath, $identity, $allowedDocumentHosts);

        $commonInfo = new CommonInfoData(
            extension: new EisDetailExtension(
                ikzYear: $ikz !== null ? $ikz['ikz_year'] : null,
                ikzCustomerCode: $ikz !== null ? $ikz['ikz_customer_code'] : null,
                ikzPlanNumber: $ikz !== null ? $ikz['ikz_plan_number'] : null,
                ikzPlangraphNumber: $ikz !== null ? $ikz['ikz_plangraph_number'] : null,
                ikzOkpdClass: $ikz !== null ? $ikz['ikz_okpd_class'] : null,
                ikzOkpdSubclass: $ikz !== null ? $ikz['ikz_okpd_subclass'] : null,
                ikzOkpdGroup: $ikz !== null ? $ikz['ikz_okpd_group'] : null,
                ikzKvr: $ikz !== null ? $ikz['ikz_kvr'] : null,
                etpName: $etpName,
                etpUrl: $etpUrl,
                contactPersonName: $contactName,
                contactPersonEmail: $contactEmail,
                hasCommonInfo: true,
            ),
            contactPersonName: $contactName,
            contactPersonEmail: $contactEmail,
            financingRows: [],
            items: [],
            initialPrice: $initialPrice,
        );

        $complete = $title !== '' && ($initialPrice !== null || $ikz !== null);
        $partiesComplete = $partiesStats['containerPresent']
            && $partiesStats['accepted'] > 0
            && $partiesStats['skipped'] === 0
            && $partiesStats['conflicting'] === 0;
        $documentsComplete = $documentsStats['containerPresent']
            && ($documentsStats['raw'] === 0 || $documentsStats['accepted'] > 0)
            && $documentsStats['skipped'] === 0
            && $documentsStats['conflicting'] === 0;

        return [
            'regNumber' => $identity->value->value,
            'title' => $title,
            'stage' => $stage,
            'stageConfirmed' => $stageConfirmed,
            'commonInfo' => $commonInfo,
            'parties' => $parties,
            'documents' => $documents,
            'complete' => $complete,
            'itemsComplete' => false,
            'financingComplete' => false,
            'partiesComplete' => $partiesComplete,
            'documentsComplete' => $documentsComplete,
            'partiesStats' => $partiesStats,
            'documentsStats' => $documentsStats,
        ];
    }

    private function confirmedStage(\DOMXPath $xpath): ?string
    {
        $nodes = $xpath->query('//*[local-name()="commonInfo"]/*[
            local-name()="stage" or local-name()="purchaseStage" or local-name()="purchaseStatus" or local-name()="status"
        ]');
        if ($nodes === false) {
            return null;
        }
        $stage = null;
        foreach ($nodes as $node) {
            if (! $node instanceof \DOMElement || $node->childElementCount > 0) {
                return null;
            }
            $value = trim($node->textContent);
            if ($value === '') {
                continue;
            }
            if ($stage !== null && $value !== $stage) {
                return null;
            }
            $stage = $value;
        }

        return $stage;
    }

    /**
     * @param  list<string>  $expressions
     */
    private function firstText(\DOMXPath $xpath, array $expressions, ?\DOMNode $context = null): ?string
    {
        foreach ($expressions as $expr) {
            $nodes = $xpath->query($expr, $context);
            if ($nodes === false || $nodes->length === 0) {
                continue;
            }
            $first = $nodes->item(0);
            if (! $first instanceof \DOMNode) {
                continue;
            }
            $value = trim((string) $first->textContent);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     ikz_year: int,
     *     ikz_customer_code: string,
     *     ikz_plan_number: string,
     *     ikz_plangraph_number: string,
     *     ikz_okpd_class: string,
     *     ikz_okpd_subclass: string,
     *     ikz_okpd_group: string,
     *     ikz_kvr: string
     * }|null
     */
    private function splitIkz(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) !== self::IKZ_LENGTH) {
            return null;
        }

        return [
            'ikz_year' => 2000 + (int) substr($digits, 0, 2),
            'ikz_customer_code' => substr($digits, 2, 19),
            'ikz_plan_number' => substr($digits, 21, 4),
            'ikz_plangraph_number' => substr($digits, 25, 4),
            'ikz_okpd_class' => substr($digits, 29, 2),
            'ikz_okpd_subclass' => substr($digits, 31, 1),
            'ikz_okpd_group' => substr($digits, 32, 1),
            'ikz_kvr' => substr($digits, 33, 3),
        ];
    }

    /**
     * @return array{
     *     parties: list<PartyData>,
     *     stats: array{containerPresent: bool, raw: int, accepted: int, skipped: int, duplicates: int, conflicting: int}
     * }
     */
    private function extractParties(\DOMXPath $xpath): array
    {
        $containers = $xpath->query(
            '//*[local-name()="customerRequirementsInfo"] | //*[local-name()="customerRequirements"] | //*[local-name()="purchaseResponsibleInfo"] | //*[local-name()="purchaseResponsible"]'
        );
        $containerPresent = $containers !== false && $containers->length > 0;
        $stats = [
            'containerPresent' => $containerPresent,
            'raw' => 0,
            'accepted' => 0,
            'skipped' => 0,
            'duplicates' => 0,
            'conflicting' => 0,
        ];

        $parties = [];
        $seenExact = [];
        $seenByIdentity = [];

        $candidates = [
            ['expr' => '//*[local-name()="customerRequirementsInfo"]//*[local-name()="customer"]', 'role' => ProcurementPartyRole::Customer],
            ['expr' => '//*[local-name()="customerRequirements"]//*[local-name()="customer"]', 'role' => ProcurementPartyRole::Customer],
            ['expr' => '//*[local-name()="purchaseResponsibleInfo"]/*[local-name()="responsibleOrgInfo"]', 'role' => ProcurementPartyRole::Placer],
            ['expr' => '//*[local-name()="purchaseResponsible"]/*[local-name()="responsibleOrg"]', 'role' => ProcurementPartyRole::Placer],
        ];

        foreach ($candidates as $candidate) {
            $nodes = $xpath->query($candidate['expr']);
            if ($nodes === false) {
                continue;
            }
            foreach ($nodes as $node) {
                if (! $node instanceof \DOMNode) {
                    continue;
                }
                $stats['raw']++;
                $fullName = $this->firstText($xpath, ['./*[local-name()="fullName"]', './*[local-name()="shortName"]'], $node);
                if ($fullName === null) {
                    $stats['skipped']++;

                    continue;
                }
                $inn = $this->firstText($xpath, ['./*[local-name()="INN"]'], $node);
                $kpp = $this->firstText($xpath, ['./*[local-name()="KPP"]'], $node);
                $ogrn = $this->firstText($xpath, ['./*[local-name()="OGRN"]'], $node);
                $regNum = $this->firstText($xpath, ['./*[local-name()="regNum"]'], $node);
                $exactKey = $candidate['role']->value.'|'.($inn ?? '').'|'.($kpp ?? '').'|'.($ogrn ?? '').'|'.($regNum ?? '').'|'.$fullName;
                if (isset($seenExact[$exactKey])) {
                    $stats['duplicates']++;

                    continue;
                }
                $identityKeys = [];
                if ($inn !== null) {
                    $identityKeys[] = $candidate['role']->value.'|inn:'.$inn;
                }
                if ($regNum !== null) {
                    $identityKeys[] = $candidate['role']->value.'|reg:'.$regNum;
                }
                $conflict = false;
                foreach ($identityKeys as $idKey) {
                    if (isset($seenByIdentity[$idKey]) && $seenByIdentity[$idKey] !== $exactKey) {
                        $conflict = true;
                        break;
                    }
                }
                if ($conflict) {
                    $stats['conflicting']++;

                    continue;
                }
                $seenExact[$exactKey] = true;
                foreach ($identityKeys as $idKey) {
                    $seenByIdentity[$idKey] = $exactKey;
                }

                $identifiers = [];
                if ($regNum !== null) {
                    $identifiers[] = new OrganizationIdentifierData(
                        platformCode: 'eis',
                        type: 'organization_code',
                        value: $regNum,
                    );
                }

                $parties[] = new PartyData(
                    role: $candidate['role'],
                    organization: new OrganizationData(
                        fullName: $fullName,
                        inn: $inn,
                        kpp: $kpp,
                        ogrn: $ogrn,
                        identifiers: $identifiers,
                    ),
                );
                $stats['accepted']++;
            }
        }

        return ['parties' => $parties, 'stats' => $stats];
    }

    /**
     * @param  list<string>  $allowedDocumentHosts
     * @return array{
     *     documents: list<DocumentReference>,
     *     stats: array{containerPresent: bool, raw: int, accepted: int, skipped: int, excludedByPolicy: int, duplicates: int, conflicting: int}
     * }
     */
    private function extractDocuments(\DOMXPath $xpath, SourceIdentity $identity, array $allowedDocumentHosts): array
    {
        $containers = $xpath->query('//*[local-name()="attachmentsInfo"] | //*[local-name()="attachments"]');
        $containerPresent = $containers !== false && $containers->length > 0;
        $stats = [
            'containerPresent' => $containerPresent,
            'raw' => 0,
            'accepted' => 0,
            'skipped' => 0,
            'excludedByPolicy' => 0,
            'duplicates' => 0,
            'conflicting' => 0,
        ];
        if (! $containerPresent) {
            return ['documents' => [], 'stats' => $stats];
        }

        $documents = [];
        $seen = [];
        $allowedLower = array_map('strtolower', $allowedDocumentHosts);

        foreach ($containers as $container) {
            if (! $container instanceof \DOMNode) {
                continue;
            }
            // A nil or textual placeholder does not prove that attachments were removed.
            if ($container instanceof \DOMElement
                && in_array($container->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'), ['true', '1'], true)) {
                $stats['skipped']++;

                continue;
            }
            foreach ($container->childNodes as $child) {
                if ($child instanceof \DOMText && trim($child->textContent) !== '') {
                    $stats['skipped']++;
                }
            }
            $children = $xpath->query('./*', $container);
            if ($children === false) {
                $stats['skipped']++;

                continue;
            }
            foreach ($children as $node) {
                if (! $node instanceof \DOMElement) {
                    continue;
                }
                $stats['raw']++;
                if (! in_array($node->localName, ['attachmentInfo', 'attachment'], true)) {
                    $stats['skipped']++;

                    continue;
                }
                $urlRaw = $this->firstText($xpath, ['./*[local-name()="url"]'], $node);
                $title = $this->firstText($xpath, ['./*[local-name()="fileName"]', './*[local-name()="docDescription"]'], $node);
                if ($urlRaw === null || $title === null) {
                    $stats['skipped']++;

                    continue;
                }
                $parsed = parse_url($urlRaw);
                $scheme = is_array($parsed) ? strtolower((string) ($parsed['scheme'] ?? '')) : '';
                $host = is_array($parsed) ? strtolower((string) ($parsed['host'] ?? '')) : '';
                if ($scheme === '' || $host === '') {
                    $stats['skipped']++;

                    continue;
                }
                if ($scheme !== 'https' || ! in_array($host, $allowedLower, true)) {
                    $stats['excludedByPolicy']++;

                    continue;
                }

                $externalId = $this->extractDocumentExternalId($xpath, $node, $urlRaw);
                if ($externalId === null) {
                    $stats['skipped']++;

                    continue;
                }
                $signature = $title.'|'.$urlRaw;
                if (isset($seen[$externalId])) {
                    if ($seen[$externalId] === $signature) {
                        $stats['duplicates']++;
                    } else {
                        $stats['conflicting']++;
                    }

                    continue;
                }
                $seen[$externalId] = $signature;

                $documents[] = new DocumentReference(
                    procurement: $identity,
                    externalId: $externalId,
                    title: $title,
                    url: new SafeUrl($urlRaw),
                    sourceKey: new SourceDocumentKey(
                        json_encode(['attachment', $identity->type->value, $identity->value->value, $externalId], JSON_THROW_ON_ERROR),
                        1,
                    ),
                );
                $stats['accepted']++;
            }
        }

        return ['documents' => $documents, 'stats' => $stats];
    }

    private function extractDocumentExternalId(\DOMXPath $xpath, \DOMNode $node, string $url): ?string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (is_string($query)) {
            parse_str($query, $params);
            foreach (['uid', 'id'] as $key) {
                $val = $params[$key] ?? null;
                if (is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            }
        }

        return $this->firstText($xpath, ['./*[local-name()="publishedContentId"]'], $node);
    }
}
