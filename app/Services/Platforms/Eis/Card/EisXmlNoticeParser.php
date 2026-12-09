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

/**
 * Разбор официальной XML-печатной формы извещения 44-ФЗ ЕИС
 * (`https://zakupki.gov.ru/epz/order/notice/printForm/viewXml.html?regNumber=...`).
 *
 * Поддерживает как современные схемы `<epNotification*>`, так и более ранние `<fcsNotification*>`.
 * Работает строго в памяти без сетевых XXE-обращений (`LIBXML_NONET`).
 */
final readonly class EisXmlNoticeParser
{
    private const int IKZ_LENGTH = 36;

    /**
     * @param  list<string>  $allowedDocumentHosts
     * @return array{
     *     regNumber: string,
     *     title: string,
     *     stage: string,
     *     commonInfo: CommonInfoData,
     *     parties: list<PartyData>,
     *     documents: list<DocumentReference>,
     *     complete: bool,
     *     partiesComplete: bool,
     *     documentsComplete: bool,
     * }|null
     */
    public function parse(string $xml, SourceIdentity $identity, array $allowedDocumentHosts = ['zakupki.gov.ru', 'filestore.zakupki.gov.ru']): ?array
    {
        $trimmed = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '' || ! str_starts_with($trimmed, '<')) {
            return null;
        }

        $doc = new \DOMDocument;
        $loaded = @$doc->loadXML($trimmed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        if (! $loaded || ! $doc->documentElement instanceof \DOMElement) {
            return null;
        }

        $xpath = new \DOMXPath($doc);

        $regNumber = $this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="purchaseNumber"]',
            '//*[local-name()="purchaseNumber"]',
        ]);
        if ($regNumber === null || preg_replace('/\D+/', '', $regNumber) !== $identity->value->value) {
            return null;
        }

        $title = $this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="purchaseObjectInfo"]',
            '//*[local-name()="purchaseObjectInfo"]',
        ]) ?? '';

        $stage = $this->firstText($xpath, [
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

        $parties = $this->extractParties($xpath);
        $documents = $this->extractDocuments($xpath, $identity, $allowedDocumentHosts);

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

        return [
            'regNumber' => $identity->value->value,
            'title' => $title,
            'stage' => $stage,
            'commonInfo' => $commonInfo,
            'parties' => $parties,
            'documents' => $documents,
            'complete' => $complete,
            'partiesComplete' => $parties !== [],
            'documentsComplete' => $documents !== [],
        ];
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

    /** @return list<PartyData> */
    private function extractParties(\DOMXPath $xpath): array
    {
        $parties = [];
        $seen = [];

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
                $fullName = $this->firstText($xpath, ['./*[local-name()="fullName"]', './*[local-name()="shortName"]'], $node);
                if ($fullName === null) {
                    continue;
                }
                $inn = $this->firstText($xpath, ['./*[local-name()="INN"]'], $node);
                $kpp = $this->firstText($xpath, ['./*[local-name()="KPP"]'], $node);
                $ogrn = $this->firstText($xpath, ['./*[local-name()="OGRN"]'], $node);
                $regNum = $this->firstText($xpath, ['./*[local-name()="regNum"]'], $node);
                $dedupKey = $candidate['role']->value.'|'.($inn ?? '').'|'.($regNum ?? '').'|'.$fullName;
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = true;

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
            }
        }

        return $parties;
    }

    /**
     * @param  list<string>  $allowedDocumentHosts
     * @return list<DocumentReference>
     */
    private function extractDocuments(\DOMXPath $xpath, SourceIdentity $identity, array $allowedDocumentHosts): array
    {
        $nodes = $xpath->query('//*[local-name()="attachmentsInfo"]/*[local-name()="attachmentInfo"] | //*[local-name()="attachments"]/*[local-name()="attachment"]');
        if ($nodes === false) {
            return [];
        }

        $documents = [];
        $seen = [];
        $allowedLower = array_map('strtolower', $allowedDocumentHosts);

        foreach ($nodes as $node) {
            if (! $node instanceof \DOMNode) {
                continue;
            }
            $urlRaw = $this->firstText($xpath, ['./*[local-name()="url"]'], $node);
            $title = $this->firstText($xpath, ['./*[local-name()="fileName"]', './*[local-name()="docDescription"]'], $node);
            if ($urlRaw === null || $title === null) {
                continue;
            }
            $parsed = parse_url($urlRaw);
            $scheme = is_array($parsed) ? strtolower((string) ($parsed['scheme'] ?? '')) : '';
            $host = is_array($parsed) ? strtolower((string) ($parsed['host'] ?? '')) : '';
            if ($scheme !== 'https' || ! in_array($host, $allowedLower, true)) {
                continue;
            }

            $externalId = $this->extractDocumentExternalId($xpath, $node, $urlRaw);
            if ($externalId === null || isset($seen[$externalId])) {
                continue;
            }
            $seen[$externalId] = true;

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
        }

        return $documents;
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
