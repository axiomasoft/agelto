<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Organization\OrganizationIdentifierData;
use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Details\CommonInfoData;
use App\Dto\Procurement\Details\LotData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Details\PurchaseItemRowData;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Enums\Procurement\ProcurementStatus;
use App\Services\Platforms\Eis\EisDefinition;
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
        // A joint notice has one IKZ per customer. A scalar field cannot identify them all.
        $joint = $xpath->evaluate('count(//*[local-name()="customerRequirementsInfo" or local-name()="customerRequirements"]//*[local-name()="customer"])') > 1;
        $ikz = $joint ? null : $this->splitIkz($ikzRaw);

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

        $noticeCustomerCode = $ikz !== null ? $ikz['ikz_customer_code'] : null;
        ['parties' => $parties, 'stats' => $partiesStats] = $this->extractParties($xpath, $noticeCustomerCode);
        ['documents' => $documents, 'stats' => $documentsStats] = $this->extractDocuments($xpath, $identity, $allowedDocumentHosts);
        $lots = $this->extractExplicitLots($xpath);
        ['items' => $items, 'complete' => $itemsComplete] = $this->extractPurchaseItems($xpath, $lots);
        $details = $this->extractExtensionDetails($xpath);
        $regionCode = null;
        foreach ($parties as $party) {
            if (! $joint && $party->role === ProcurementPartyRole::Customer && $party->organization->regionCode !== null) {
                $regionCode = $party->organization->regionCode;
                break;
            }
        }
        $regionCode ??= PartiesParser::extractTaxIdsFromCustomerCode($noticeCustomerCode)['region_code'];
        $regionCode ??= PartiesParser::regionCodeFromLabel($this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="region"]',
            ...($joint ? [] : ['//*[local-name()="region"]']),
        ]));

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
                ikz: $ikz !== null ? $ikz['ikz'] : null,
                hasCommonInfo: true,
                planGraphPosition: $details['plan_graph_position'],
                planGraphUrl: $details['plan_graph_url'],
                bidSecurityRequired: $details['bid_security_required'],
                bidSecurityPercent: $details['bid_security_percent'],
                bidSecurityAmount: $details['bid_security_amount'],
                performanceSecurityRequired: $details['performance_security_required'],
                performanceSecurityPercent: $details['performance_security_percent'],
                performanceSecurityAmount: $details['performance_security_amount'],
                isSmpOnly: $details['is_smp_only'],
                antiDumpingApplied: $details['anti_dumping_applied'],
                treasurySupport: $details['treasury_support'],
                advantages: $details['advantages'],
                nationalRegime: $details['national_regime'],
                participantRequirements: $details['participant_requirements'],
                executionStartsAt: $details['execution_starts_at'],
                executionEndsAt: $details['execution_ends_at'],
                printFormUrls: $details['print_form_urls'],
            ),
            contactPersonName: $contactName,
            contactPersonEmail: $contactEmail,
            financingRows: [],
            items: $items,
            initialPrice: $initialPrice,
            regionCode: $regionCode,
            lots: $lots,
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
            'itemsComplete' => $itemsComplete,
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
     *     ikz: string,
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
        return EisIkzParser::parseLoose($raw);
    }

    /**
     * @return array{
     *     plan_graph_position: string|null,
     *     plan_graph_url: string|null,
     *     bid_security_required: bool|null,
     *     bid_security_percent: string|null,
     *     bid_security_amount: string|null,
     *     performance_security_required: bool|null,
     *     performance_security_percent: string|null,
     *     performance_security_amount: string|null,
     *     is_smp_only: bool|null,
     *     anti_dumping_applied: bool|null,
     *     treasury_support: bool|null,
     *     advantages: list<array<string, string>>|null,
     *     national_regime: list<array<string, string>>|null,
     *     participant_requirements: list<array<string, string>>|null,
     *     execution_starts_at: string|null,
     *     execution_ends_at: string|null,
     *     print_form_urls: list<string>|null,
     * }
     */
    private function extractExtensionDetails(\DOMXPath $xpath): array
    {
        $bidSecurity = $this->extractSecurityBlock($xpath, '//*[local-name()="applicationGuarantee"]');
        $performanceSecurity = $this->extractSecurityBlock($xpath, '//*[local-name()="contractGuarantee"]');

        $advantages = $this->extractStructuredEntries($xpath, [
            '//*[local-name()="preferenseRequirementInfo"]',
            '//*[local-name()="preferensesInfo"]/*[local-name()="preferenseInfo"]',
            '//*[local-name()="advantagesInfo"]/*[local-name()="advantageInfo"]',
        ]);
        $nationalRegime = $this->extractStructuredEntries($xpath, [
            '//*[local-name()="nationalRegimeInfo"]/*',
            '//*[local-name()="restrictionsInfo"]/*[local-name()="restrictionInfo"]',
            '//*[local-name()="restrictionsSt14Info"]/*',
            '//*[local-name()="impositionRestrictionsInfo"]/*',
        ]);
        $participantRequirements = $this->extractStructuredEntries($xpath, [
            '//*[local-name()="requirementsInfo"]/*[local-name()="requirementInfo"]',
            '//*[local-name()="participantRequirementsInfo"]/*',
        ]);

        return [
            'plan_graph_position' => $this->firstText($xpath, [
                '//*[local-name()="tenderPlan2020Info"]/*[local-name()="positionNumber"]',
                '//*[local-name()="tenderPlanInfo"]/*[local-name()="positionNumber"]',
                '//*[local-name()="planInfo"]/*[local-name()="positionNumber"]',
            ]),
            'plan_graph_url' => $this->firstText($xpath, [
                '//*[local-name()="tenderPlan2020Info"]/*[local-name()="url"]',
                '//*[local-name()="tenderPlanInfo"]/*[local-name()="url"]',
                '//*[local-name()="planInfo"]/*[local-name()="url"]',
            ]),
            'bid_security_required' => $bidSecurity['required'],
            'bid_security_percent' => $bidSecurity['percent'],
            'bid_security_amount' => $bidSecurity['amount'],
            'performance_security_required' => $performanceSecurity['required'],
            'performance_security_percent' => $performanceSecurity['percent'],
            'performance_security_amount' => $performanceSecurity['amount'],
            'is_smp_only' => $this->extractSmpOnly($xpath),
            'anti_dumping_applied' => CardDomHelper::parseBooleanFlag($this->firstText($xpath, [
                '//*[local-name()="antiDumpingInfo"]/*[local-name()="applied"]',
                '//*[local-name()="antiDumpingApplied"]',
                '//*[local-name()="isAntiDumping"]',
            ])),
            'treasury_support' => CardDomHelper::parseBooleanFlag($this->firstText($xpath, [
                '//*[local-name()="treasurySupportInfo"]/*[local-name()="isRequired"]',
                '//*[local-name()="treasurySupport"]',
                '//*[local-name()="isTreasurySupport"]',
            ])),
            'advantages' => $advantages,
            'national_regime' => $nationalRegime,
            'participant_requirements' => $participantRequirements,
            'execution_starts_at' => $this->firstText($xpath, [
                '//*[local-name()="executionDate"]/*[local-name()="startDate"]',
                '//*[local-name()="contractExecutionTerms"]/*[local-name()="startDate"]',
                '//*[local-name()="contractExecutionTerms"]/*[local-name()="executionStart"]',
                '//*[local-name()="executionStartDate"]',
                '//*[local-name()="startExecutionTerm"]',
            ]),
            'execution_ends_at' => $this->firstText($xpath, [
                '//*[local-name()="executionDate"]/*[local-name()="endDate"]',
                '//*[local-name()="contractExecutionTerms"]/*[local-name()="endDate"]',
                '//*[local-name()="contractExecutionTerms"]/*[local-name()="executionEnd"]',
                '//*[local-name()="executionEndDate"]',
                '//*[local-name()="endExecutionTerm"]',
            ]),
            'print_form_urls' => $this->extractPrintFormUrls($xpath),
        ];
    }

    /**
     * @return array{required: bool|null, percent: string|null, amount: string|null}
     */
    private function extractSecurityBlock(\DOMXPath $xpath, string $blockExpr): array
    {
        $nodes = $xpath->query($blockExpr);
        if ($nodes === false || $nodes->length === 0) {
            return ['required' => null, 'percent' => null, 'amount' => null];
        }
        $block = $nodes->item(0);
        if (! $block instanceof \DOMNode) {
            return ['required' => null, 'percent' => null, 'amount' => null];
        }

        $notEstablished = CardDomHelper::parseBooleanFlag($this->firstText($xpath, [
            './*[local-name()="notEstablished"]',
            './*[local-name()="isNotEstablished"]',
        ], $block));
        $requiredFlag = CardDomHelper::parseBooleanFlag($this->firstText($xpath, [
            './*[local-name()="isRequired"]',
            './*[local-name()="required"]',
        ], $block));
        $amountRaw = $this->firstText($xpath, ['./*[local-name()="amount"]'], $block);
        $percentRaw = $this->firstText($xpath, ['./*[local-name()="part"]', './*[local-name()="percent"]'], $block);

        $amount = $amountRaw !== null ? CardDomHelper::normalizeMoney($amountRaw) : null;
        $percent = CardDomHelper::parsePercent($percentRaw);

        $required = match (true) {
            $notEstablished === true => false,
            $requiredFlag !== null => $requiredFlag,
            $amount !== null || $percent !== null => true,
            default => null,
        };

        return [
            'required' => $required,
            'percent' => $percent,
            'amount' => $amount,
        ];
    }

    private function extractSmpOnly(\DOMXPath $xpath): ?bool
    {
        $explicit = CardDomHelper::parseBooleanFlag($this->firstText($xpath, [
            '//*[local-name()="isSMPOnly"]',
            '//*[local-name()="onlySMP"]',
        ]));
        if ($explicit !== null) {
            return $explicit;
        }
        $restrictionNodes = $xpath->query(
            '//*[local-name()="restrictionsInfo"]/*[local-name()="restrictionInfo"] | //*[local-name()="restrictionsInfo"]/*[local-name()="restrictionSt30"]'
        );
        if ($restrictionNodes === false || $restrictionNodes->length === 0) {
            return null;
        }
        foreach ($restrictionNodes as $node) {
            if (! $node instanceof \DOMNode) {
                continue;
            }
            $shortName = mb_strtoupper($this->firstText($xpath, ['./*[local-name()="shortName"]'], $node) ?? '');
            $name = mb_strtolower($this->firstText($xpath, ['./*[local-name()="name"]'], $node) ?? '');
            if ($node->localName === 'restrictionSt30'
                || str_contains($shortName, 'SMP')
                || str_contains($name, 'субъектам малого предпринимательства')
                || str_contains($name, 'смп и соно')) {
                return true;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $expressions
     * @return list<array<string, string>>|null
     */
    private function extractStructuredEntries(\DOMXPath $xpath, array $expressions): ?array
    {
        $entries = [];
        $seen = [];
        foreach ($expressions as $expr) {
            $nodes = $xpath->query($expr);
            if ($nodes === false) {
                continue;
            }
            foreach ($nodes as $node) {
                if (! $node instanceof \DOMElement) {
                    continue;
                }
                $entry = array_filter([
                    'code' => $this->firstText($xpath, ['./*[local-name()="shortName"]', './*[local-name()="code"]'], $node),
                    'name' => $this->firstText($xpath, ['./*[local-name()="name"]'], $node),
                    'content' => $this->firstText($xpath, ['./*[local-name()="content"]'], $node),
                    'value' => $this->firstText($xpath, ['./*[local-name()="prefValue"]'], $node),
                ], static fn (?string $v): bool => $v !== null && $v !== '');
                if ($entry === []) {
                    continue;
                }
                $entry['type'] = (string) $node->localName;
                $signature = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (isset($seen[$signature])) {
                    continue;
                }
                $seen[$signature] = true;
                $entries[] = $entry;
            }
        }

        return $entries === [] ? null : $entries;
    }

    /**
     * @return list<string>|null
     */
    private function extractPrintFormUrls(\DOMXPath $xpath): ?array
    {
        $urls = [];
        foreach ([
            '//*[local-name()="printFormInfo"]/*[local-name()="url"]',
            '//*[local-name()="printForm"]/*[local-name()="url"]',
            '//*[local-name()="printFormFieldsInfo"]/*[local-name()="url"]',
        ] as $expr) {
            $nodes = $xpath->query($expr);
            if ($nodes === false) {
                continue;
            }
            foreach ($nodes as $node) {
                if (! $node instanceof \DOMNode) {
                    continue;
                }
                $url = trim((string) $node->textContent);
                if ($url !== '') {
                    $urls[] = $url;
                }
            }
        }

        return $urls === [] ? null : array_values(array_unique($urls));
    }

    /**
     * @return array{
     *     parties: list<PartyData>,
     *     stats: array{containerPresent: bool, raw: int, accepted: int, skipped: int, duplicates: int, conflicting: int}
     * }
     */
    private function extractParties(\DOMXPath $xpath, ?string $noticeCustomerCode = null): array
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

        $responsibleRoleCode = mb_strtoupper($this->firstText($xpath, [
            '//*[local-name()="purchaseResponsibleInfo"]/*[local-name()="responsibleRole"]',
            '//*[local-name()="purchaseResponsible"]/*[local-name()="responsibleRole"]',
        ]) ?? '');
        $organizerExtraRole = match ($responsibleRoleCode) {
            'OA', 'RA', 'RO', 'OAJ' => ProcurementPartyRole::AuthorizedBody,
            'AI', 'AIJ' => ProcurementPartyRole::AuthorizedInstitution,
            'SO' => ProcurementPartyRole::SpecializedOrganization,
            default => null,
        };

        $candidates = [
            ['expr' => '//*[local-name()="customerRequirementsInfo"]//*[local-name()="customer"]', 'role' => ProcurementPartyRole::Customer],
            ['expr' => '//*[local-name()="customerRequirements"]//*[local-name()="customer"]', 'role' => ProcurementPartyRole::Customer],
            ['expr' => '//*[local-name()="purchaseResponsibleInfo"]/*[local-name()="responsibleOrgInfo"]', 'role' => ProcurementPartyRole::Placer],
            ['expr' => '//*[local-name()="purchaseResponsible"]/*[local-name()="responsibleOrg"]', 'role' => ProcurementPartyRole::Placer],
        ];
        if ($organizerExtraRole !== null) {
            $candidates[] = ['expr' => '//*[local-name()="purchaseResponsibleInfo"]/*[local-name()="responsibleOrgInfo"]', 'role' => $organizerExtraRole];
            $candidates[] = ['expr' => '//*[local-name()="purchaseResponsible"]/*[local-name()="responsibleOrg"]', 'role' => $organizerExtraRole];
        }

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
                $rawInn = $this->firstText($xpath, ['./*[local-name()="INN"]'], $node);
                $rawKpp = $this->firstText($xpath, ['./*[local-name()="KPP"]'], $node);
                // Keep explicit XML <INN> format validation compatible with existing fixtures (EisAlternativeSourcesTest);
                // strict INN-10 checksum validation is always enforced when deriving inn/kpp from IKZ customer_code.
                $inn = $rawInn !== null && preg_match('/^(?:\d{10}|\d{12})$/D', $rawInn) === 1 && substr($rawInn, 0, 2) !== '00' ? $rawInn : null;
                $kpp = PartiesParser::isValidKpp($rawKpp) ? $rawKpp : null;
                $localCustomerCode = null;
                $derivedRegionCode = null;
                $partyAttributes = null;
                if ($candidate['role'] === ProcurementPartyRole::Customer) {
                    $localIkzRaw = $this->firstText($xpath, [
                        './ancestor::*[local-name()="customerRequirementInfo" or local-name()="customerRequirement"][1]//*[local-name()="IKZInfo"]/*[local-name()="purchaseCode"]',
                        './ancestor::*[local-name()="customerRequirementInfo" or local-name()="customerRequirement"][1]//*[local-name()="purchaseCode"]',
                    ], $node);
                    $localIkz = EisIkzParser::parseLoose($localIkzRaw);
                    $localCustomerCode = $localIkzRaw !== null
                        ? ($localIkz !== null ? $localIkz['ikz_customer_code'] : null)
                        : $noticeCustomerCode;
                    $derived = PartiesParser::extractTaxIdsFromCustomerCode($localCustomerCode);
                    if (($inn !== null && $derived['inn'] !== null && $inn !== $derived['inn'])
                        || ($kpp !== null && $derived['kpp'] !== null && $kpp !== $derived['kpp'])) {
                        $stats['conflicting']++;

                        continue;
                    }
                    if ($inn === null) {
                        $inn = $derived['inn'];
                    }
                    if ($kpp === null) {
                        $kpp = $derived['kpp'];
                    }
                    $derivedRegionCode = $derived['region_code'];
                    $shareRaw = $this->firstText($xpath, [
                        './ancestor::*[local-name()="customerRequirementInfo" or local-name()="customerRequirement"][1]//*[local-name()="contractConditionsInfo"]/*[local-name()="maxPriceInfo"]/*[local-name()="maxPrice"]',
                        './ancestor::*[local-name()="customerRequirementInfo" or local-name()="customerRequirement"][1]/*[local-name()="maxPrice"]',
                    ], $node);
                    $sharePrice = $shareRaw !== null ? CardDomHelper::normalizeMoney($shareRaw) : null;
                    $attrs = array_filter([
                        'ikz' => $localIkz['ikz'] ?? null,
                        'customer_share_price' => $sharePrice,
                    ], static fn (?string $v): bool => $v !== null);
                    $partyAttributes = $attrs !== [] ? $attrs : null;
                }
                $partyRegionCode = PartiesParser::regionCodeFromKpp($kpp) ?? $derivedRegionCode;
                $ogrn = $this->firstText($xpath, ['./*[local-name()="OGRN"]'], $node);
                $regNum = $this->firstText($xpath, ['./*[local-name()="regNum"]'], $node);
                $consRegistryNum = $this->firstText($xpath, ['./*[local-name()="consRegistryNum"]'], $node);
                if (($inn === null && $ogrn === null && $regNum === null && $consRegistryNum === null)
                    || ($ogrn !== null && preg_match('/^(?:\d{13}|\d{15})$/D', $ogrn) !== 1)
                    || mb_strlen($regNum ?? '') > 255 || mb_strlen($consRegistryNum ?? '') > 255) {
                    $stats['skipped']++;

                    continue;
                }
                $exactKey = json_encode([$candidate['role']->value, $inn, $kpp, $ogrn, $regNum, $consRegistryNum, $fullName, $partyAttributes], JSON_THROW_ON_ERROR);
                if (isset($seenExact[$exactKey])) {
                    $stats['duplicates']++;

                    continue;
                }
                $identityKeys = [];
                if ($inn !== null) {
                    $identityKeys[] = $candidate['role']->value.'|inn:'.$inn.'|kpp:'.($kpp ?? '');
                }
                if ($regNum !== null) {
                    $identityKeys[] = $candidate['role']->value.'|reg:'.$regNum;
                }
                if ($consRegistryNum !== null) {
                    $identityKeys[] = $candidate['role']->value.'|cons:'.$consRegistryNum;
                }
                if ($ogrn !== null) {
                    $identityKeys[] = $candidate['role']->value.'|ogrn:'.$ogrn.'|kpp:'.($kpp ?? '');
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
                        platformCode: EisDefinition::CODE,
                        type: 'organization_code',
                        value: $regNum,
                    );
                }
                if ($consRegistryNum !== null) {
                    $identifiers[] = new OrganizationIdentifierData(
                        platformCode: EisDefinition::CODE,
                        type: 'cons_registry_num',
                        value: $consRegistryNum,
                    );
                }
                if ($localCustomerCode !== null && $derivedRegionCode !== null) {
                    $identifiers[] = new OrganizationIdentifierData(
                        platformCode: EisDefinition::CODE,
                        type: 'customer_code',
                        value: $localCustomerCode,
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
                        regionCode: $partyRegionCode,
                    ),
                    attributes: $partyAttributes,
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
                $docDescriptionRaw = $this->firstText($xpath, ['./*[local-name()="docDescription"]'], $node);
                $docDescription = $docDescriptionRaw !== null ? CardDomHelper::normalizeWhitespace($docDescriptionRaw) : null;
                $kind = $docDescription !== null && $docDescription !== '' ? $docDescription : null;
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
                $signature = $title.'|'.$urlRaw.'|'.($kind ?? '');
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
                    kind: $kind,
                );
                $stats['accepted']++;
            }
        }

        return ['documents' => $documents, 'stats' => $stats];
    }

    private function extractDocumentExternalId(\DOMXPath $xpath, \DOMNode $node, string $url): ?string
    {
        $canonical = EisDocumentIdExtractor::fromUrl($url);
        if ($canonical !== null) {
            return $canonical;
        }

        $query = parse_url($url, PHP_URL_QUERY);
        if (is_string($query)) {
            parse_str($query, $params);
            $id = $params['id'] ?? null;
            if (is_string($id) && trim($id) !== '') {
                return trim($id);
            }
        }

        return $this->firstText($xpath, ['./*[local-name()="publishedContentId"]'], $node);
    }

    /**
     * Извлекает явные лоты из XML (`<lots>/<lot>` или `<lotInfo>`).
     * Для однолотовой закупки 44-ФЗ без явных лотов возвращает пустой список (без фиктивных лотов).
     *
     * @return list<LotData>
     */
    private function extractExplicitLots(\DOMXPath $xpath): array
    {
        $lotNodes = $xpath->query('//*[local-name()="lots"]/*[local-name()="lot" or local-name()="lotInfo"]');
        if ($lotNodes === false || $lotNodes->length === 0) {
            return [];
        }

        $lots = [];
        $fallbackNumber = 0;
        foreach ($lotNodes as $lotNode) {
            if (! $lotNode instanceof \DOMElement) {
                continue;
            }
            $lotGuid = $this->firstText($xpath, [
                './*[local-name()="guid"]',
                './*[local-name()="lotGuid"]',
            ], $lotNode);
            $lotNumRaw = $this->firstText($xpath, [
                './*[local-name()="ordinalNumber"]',
                './*[local-name()="lotNumber"]',
                './*[local-name()="number"]',
            ], $lotNode);
            // Одиночный обёрточный `<lot>` без номера и GUID не является явным лотом.
            if ($lotNodes->length === 1 && $lotGuid === null && $lotNumRaw === null) {
                return [];
            }

            $fallbackNumber++;
            $lotNumber = $lotNumRaw !== null && ctype_digit($lotNumRaw) && (int) $lotNumRaw >= 1
                ? (int) $lotNumRaw
                : $fallbackNumber;
            $subject = $this->firstText($xpath, [
                './*[local-name()="lotObjectInfo"]',
                './*[local-name()="subject"]',
                './*[local-name()="name"]',
                './*[local-name()="lotData"]/*[local-name()="subject"]',
            ], $lotNode);
            if ($subject === null) {
                continue;
            }
            $priceRaw = $this->firstText($xpath, [
                './*[local-name()="maxPrice"]',
                './*[local-name()="initialSum"]',
                './*[local-name()="lotData"]/*[local-name()="initialSum"]',
                './/*[local-name()="maxPriceInfo"]/*[local-name()="maxPrice"]',
            ], $lotNode);
            $initialPrice = $priceRaw !== null ? CardDomHelper::normalizeMoney($priceRaw) : null;
            $currency = $this->firstText($xpath, [
                './*[local-name()="currency"]/*[local-name()="code"]',
                './*[local-name()="lotData"]/*[local-name()="currency"]/*[local-name()="code"]',
            ], $lotNode);
            $currency = $currency !== null && strlen($currency) === 3 ? strtoupper($currency) : null;
            $okpd2Code = $this->firstText($xpath, [
                './/*[local-name()="OKPD2"]/*[local-name()="OKPDCode"]',
                './/*[local-name()="OKPD2"]/*[local-name()="code"]',
            ], $lotNode);
            $okvedCode = $this->firstText($xpath, [
                './/*[local-name()="OKVED2"]/*[local-name()="code"]',
                './/*[local-name()="OKVED"]/*[local-name()="code"]',
            ], $lotNode);
            $isCentralized = CardDomHelper::parseBooleanFlag($this->firstText($xpath, [
                './*[local-name()="centralized"]',
                './*[local-name()="isCentralized"]',
            ], $lotNode)) ?? false;

            $lots[] = new LotData(
                lotNumber: $lotNumber,
                subject: CardDomHelper::normalizeWhitespace($subject),
                status: ProcurementStatus::Unknown->value,
                lotGuid: $lotGuid,
                isCentralized: $isCentralized,
                initialPrice: $initialPrice,
                currency: $currency,
                okpd2Code: $okpd2Code,
                okvedCode: $okvedCode,
                attributes: ['source' => 'xml_notice'],
            );
        }

        return $lots;
    }

    /** @return array<string, list<string>> */
    private function classifierFields(\DOMXPath $xpath, \DOMElement $objectNode): array
    {
        $fields = [];
        foreach (['OKPD2.OKPDCode', 'OKPD2.code', 'KTRU.code', 'OKEI.code', 'OKEI.nationalCode'] as $path) {
            [$group, $element] = explode('.', $path);
            $nodes = $xpath->query('./*[local-name()="'.$group.'"]/*[local-name()="'.$element.'"]', $objectNode);
            $values = [];
            if ($nodes !== false) {
                foreach ($nodes as $node) {
                    if ($node instanceof \DOMElement) {
                        $values[] = $node->textContent;
                    }
                }
            }
            $fields['xml.'.$path] = $values;
        }

        return $fields;
    }

    /** @param  list<string>  ...$groups */
    private function joinedCodes(array ...$groups): ?string
    {
        $codes = [];
        foreach (array_merge(...$groups) as $raw) {
            $code = CardDomHelper::normalizeWhitespace($raw);
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return $codes === [] ? null : implode(' ', $codes);
    }

    /**
     * @param  list<LotData>  $explicitLots
     * @return array{items: list<PurchaseItemRowData>, complete: bool}
     */
    private function extractPurchaseItems(\DOMXPath $xpath, array $explicitLots = []): array
    {
        $containers = $xpath->query(
            '//*[local-name()="purchaseObjectsInfo"] | //*[local-name()="purchaseObjects"] | //*[local-name()="notDrugPurchaseObjectsInfo"][not(ancestor::*[local-name()="purchaseObjectsInfo"])]'
        );
        if ($containers === false || $containers->length === 0) {
            return ['items' => [], 'complete' => false];
        }

        $hasDefect = false;
        foreach ($containers as $container) {
            if ($container instanceof \DOMElement
                && in_array($container->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'), ['true', '1'], true)) {
                $hasDefect = true;
            }
        }

        $objectNodes = $xpath->query('//*[local-name()="purchaseObject"] | //*[local-name()="drugPurchaseObjectInfo"]');
        if ($objectNodes === false || $objectNodes->length === 0) {
            return ['items' => [], 'complete' => false];
        }

        $reservedPositionsByLot = [];
        $rawItems = [];
        $skipped = 0;
        $hasExplicitLots = $explicitLots !== [];

        foreach ($objectNodes as $objectNode) {
            if (! $objectNode instanceof \DOMElement) {
                continue;
            }

            $itemLotNumber = null;
            $itemLotGuid = null;
            if ($hasExplicitLots) {
                $ancestorLots = $xpath->query('./ancestor::*[local-name()="lot" or local-name()="lotInfo"][1]', $objectNode);
                $ancestorLot = $ancestorLots !== false && $ancestorLots->length > 0 ? $ancestorLots->item(0) : null;
                if ($ancestorLot instanceof \DOMElement) {
                    $itemLotGuid = $this->firstText($xpath, ['./*[local-name()="guid"]', './*[local-name()="lotGuid"]'], $ancestorLot);
                    $lotNumRaw = $this->firstText($xpath, ['./*[local-name()="ordinalNumber"]', './*[local-name()="lotNumber"]', './*[local-name()="number"]'], $ancestorLot);
                    if ($lotNumRaw !== null && ctype_digit($lotNumRaw) && (int) $lotNumRaw >= 1) {
                        $itemLotNumber = (int) $lotNumRaw;
                    }
                }
            }
            $lotScopeKey = ($itemLotGuid ?? '').'|'.($itemLotNumber ?? '');

            $nameRaw = $this->firstText($xpath, [
                './*[local-name()="name"]',
                './*[local-name()="KTRU"]/*[local-name()="name"]',
                './*[local-name()="OKPD2"]/*[local-name()="OKPDName"]',
                './*[local-name()="OKPD2"]/*[local-name()="name"]',
                './/*[local-name()="MNNName"]',
            ], $objectNode);
            $name = $nameRaw !== null ? CardDomHelper::normalizeWhitespace($nameRaw) : '';
            if ($name === '') {
                $skipped++;

                continue;
            }

            $posRaw = $this->firstText($xpath, [
                './*[local-name()="positionNumber"]',
                './*[local-name()="ordinalNumber"]',
                './*[local-name()="number"]',
            ], $objectNode);
            $explicitPosition = $posRaw !== null && ctype_digit($posRaw) ? (int) $posRaw : null;
            if ($explicitPosition !== null) {
                if ($explicitPosition < 1 || $explicitPosition > 2_147_483_647 || isset($reservedPositionsByLot[$lotScopeKey][$explicitPosition])) {
                    $explicitPosition = null;
                } else {
                    $reservedPositionsByLot[$lotScopeKey][$explicitPosition] = true;
                }
            }

            $fields = $this->classifierFields($xpath, $objectNode);
            $okpd2Code = $this->joinedCodes($fields['xml.OKPD2.OKPDCode'] ?? [], $fields['xml.OKPD2.code'] ?? []);
            $ktruCode = $this->joinedCodes($fields['xml.KTRU.code'] ?? []);
            if ($ktruCode === null && $okpd2Code !== null) {
                [$okpd2Code, $ktruCode] = CardDomHelper::splitClassifierCode($okpd2Code);
            } elseif ($okpd2Code === null && $ktruCode !== null) {
                [$prefix, $classified] = CardDomHelper::splitClassifierCode($ktruCode);
                $okpd2Code = $classified !== null ? $prefix : null;
            }

            $unit = $this->firstText($xpath, [
                './*[local-name()="OKEI"]/*[local-name()="name"]',
                './*[local-name()="OKEI"]/*[local-name()="nationalCode"]',
                './*[local-name()="OKEI"]/*[local-name()="code"]',
                './*[local-name()="unit"]',
            ], $objectNode);
            $quantityRaw = $this->firstText($xpath, [
                './*[local-name()="quantity"]/*[local-name()="value"]',
                './*[local-name()="quantity"]',
            ], $objectNode);
            $priceRaw = $this->firstText($xpath, ['./*[local-name()="price"]'], $objectNode);
            $sumRaw = $this->firstText($xpath, ['./*[local-name()="sum"]'], $objectNode);

            $rawItems[] = [
                'lotScopeKey' => $lotScopeKey,
                'lotNumber' => $itemLotNumber,
                'lotGuid' => $itemLotGuid,
                'explicitPosition' => $explicitPosition,
                'name' => $name,
                'characteristics' => $this->extractItemCharacteristics($xpath, $objectNode),
                'scheme' => CardDomHelper::classifierScheme(okpd2Code: $okpd2Code, ktruCode: $ktruCode),
                'okpd2' => $okpd2Code,
                'ktru' => $ktruCode,
                'classifierFields' => $fields,
                'unit' => $unit !== null ? CardDomHelper::normalizeWhitespace($unit) : null,
                'quantity' => $quantityRaw !== null ? CardDomHelper::normalizeAmount($quantityRaw) : null,
                'unitPrice' => $priceRaw !== null ? CardDomHelper::normalizeMoney($priceRaw) : null,
                'totalCost' => $sumRaw !== null ? CardDomHelper::normalizeMoney($sumRaw) : null,
            ];
        }

        $items = [];
        $lotPositionCounters = [];
        foreach ($rawItems as $row) {
            $scopeKey = $row['lotScopeKey'];
            $position = $row['explicitPosition'];
            if ($position === null) {
                $position = ($lotPositionCounters[$scopeKey] ?? 0) + 1;
                while (isset($reservedPositionsByLot[$scopeKey][$position])) {
                    $position++;
                }
                $reservedPositionsByLot[$scopeKey][$position] = true;
                $lotPositionCounters[$scopeKey] = $position;
            }

            $items[] = new PurchaseItemRowData(
                positionNumber: $position,
                name: $row['name'],
                characteristics: CardDomHelper::encodeKtruCharacteristics($row['characteristics']),
                classifierScheme: $row['scheme'],
                classifierCodeOkpd2: $row['okpd2'],
                classifierCodeKtru: $row['ktru'],
                classifierFields: $row['classifierFields'],
                unit: $row['unit'],
                quantity: $row['quantity'],
                unitPrice: $row['unitPrice'],
                totalCost: $row['totalCost'],
                lotNumber: $row['lotNumber'],
                lotGuid: $row['lotGuid'],
            );
        }

        return [
            'items' => $items,
            'complete' => ! $hasDefect && $items !== [] && $skipped === 0,
        ];
    }

    /**
     * @return list<array{
     *     code: string|null,
     *     name: string,
     *     value_type: string|null,
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     *     unit: string|null,
     *     mandatory: bool|null,
     *     filling_instruction: string|null,
     * }>
     */
    private function extractItemCharacteristics(\DOMXPath $xpath, \DOMElement $objectNode): array
    {
        $charNodes = $xpath->query(
            './/*[local-name()="characteristicsUsingReferenceInfo"
                or local-name()="characteristicsUsingTextForm"
                or local-name()="characteristic"
                or local-name()="characteristicInfo"
                or local-name()="additionalCharacteristic"]',
            $objectNode,
        );
        if ($charNodes === false || $charNodes->length === 0) {
            return [];
        }

        $characteristics = [];
        foreach ($charNodes as $charNode) {
            if (! $charNode instanceof \DOMElement) {
                continue;
            }
            $nameRaw = $this->firstText($xpath, ['./*[local-name()="name"]'], $charNode);
            $name = $nameRaw !== null ? CardDomHelper::normalizeWhitespace($nameRaw) : '';
            if ($name === '') {
                continue;
            }

            $code = $this->firstText($xpath, ['./*[local-name()="code"]'], $charNode);
            $valueType = CardDomHelper::parseCharacteristicValueType(
                $this->firstText($xpath, ['./*[local-name()="type"]', './*[local-name()="valueType"]'], $charNode),
            );

            $mandatory = CardDomHelper::parseCharacteristicMandatory(
                $this->firstText($xpath, [
                    './*[local-name()="isRequired"]',
                    './*[local-name()="mandatory"]',
                    './*[local-name()="required"]',
                    './*[local-name()="kind"]',
                ], $charNode),
            );

            $fillingInstruction = $this->extractFillingInstruction($xpath, $charNode);

            $unit = $this->firstText($xpath, [
                './*[local-name()="OKEI"]/*[local-name()="name"]',
                './*[local-name()="OKEI"]/*[local-name()="nationalCode"]',
                './*[local-name()="OKEI"]/*[local-name()="code"]',
                './*[local-name()="unit"]',
                './*[local-name()="values"]/*[local-name()="value"]/*[local-name()="OKEI"]/*[local-name()="name"]',
                './*[local-name()="values"]/*[local-name()="value"]/*[local-name()="OKEI"]/*[local-name()="nationalCode"]',
                './*[local-name()="values"]/*[local-name()="value"]/*[local-name()="OKEI"]/*[local-name()="code"]',
                './*[local-name()="values"]/*[local-name()="value"]/*[local-name()="unit"]',
            ], $charNode);

            $bounds = [
                'values' => [],
                'min' => null,
                'min_inclusive' => null,
                'max' => null,
                'max_inclusive' => null,
            ];

            $valueNodes = $xpath->query('./*[local-name()="values"]/*[local-name()="value"]', $charNode);
            $containers = [];
            if ($valueNodes !== false && $valueNodes->length > 0) {
                foreach ($valueNodes as $vNode) {
                    if ($vNode instanceof \DOMElement) {
                        $containers[] = $vNode;
                    }
                }
            } else {
                $containers[] = $charNode;
            }

            foreach ($containers as $container) {
                $bounds = $this->collectCharacteristicValueContainer($xpath, $container, $bounds);
            }

            $characteristics[] = [
                'code' => $code,
                'name' => $name,
                'value_type' => $valueType,
                'values' => $bounds['values'],
                'min' => $bounds['min'],
                'min_inclusive' => $bounds['min_inclusive'],
                'max' => $bounds['max'],
                'max_inclusive' => $bounds['max_inclusive'],
                'unit' => $unit,
                'mandatory' => $mandatory,
                'filling_instruction' => $fillingInstruction,
            ];
        }

        return $characteristics;
    }

    private function extractFillingInstruction(\DOMXPath $xpath, \DOMElement $charNode): ?string
    {
        $named = $this->firstText($xpath, [
            './*[local-name()="characteristicsFillingInstruction"]/*[local-name()="name"]',
            './*[local-name()="fillingInstruction"]/*[local-name()="name"]',
        ], $charNode);
        if ($named !== null) {
            return CardDomHelper::normalizeWhitespace($named);
        }

        $nodes = $xpath->query(
            './*[local-name()="characteristicsFillingInstruction"] | ./*[local-name()="fillingInstruction"]',
            $charNode,
        );
        if ($nodes === false) {
            return null;
        }
        foreach ($nodes as $node) {
            if (! $node instanceof \DOMElement || $node->childElementCount > 0) {
                continue;
            }
            $text = CardDomHelper::normalizeWhitespace($node->textContent);
            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    /**
     * @param  array{
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     * }  $bounds
     * @return array{
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     * }
     */
    private function collectCharacteristicValueContainer(\DOMXPath $xpath, \DOMElement $container, array $bounds): array
    {
        $matchedStructured = false;

        $qualityNodes = $xpath->query('./*[local-name()="qualityDescription"]', $container);
        if ($qualityNodes !== false && $qualityNodes->length > 0) {
            $matchedStructured = true;
            foreach ($qualityNodes as $node) {
                if (! $node instanceof \DOMNode) {
                    continue;
                }
                $text = CardDomHelper::normalizeWhitespace((string) $node->textContent);
                if ($text !== '') {
                    $bounds['values'][] = $text;
                }
            }
        }

        $concreteNodes = $xpath->query(
            './*[local-name()="valueSet"]/*[local-name()="concreteValue"] | ./*[local-name()="concreteValue"]',
            $container,
        );
        if ($concreteNodes !== false && $concreteNodes->length > 0) {
            $matchedStructured = true;
            foreach ($concreteNodes as $node) {
                if (! $node instanceof \DOMNode) {
                    continue;
                }
                $text = CardDomHelper::normalizeWhitespace((string) $node->textContent);
                if ($text !== '') {
                    $bounds['values'][] = $text;
                }
            }
        }

        $rangeNodes = $xpath->query(
            './*[local-name()="rangeSet"]/*[local-name()="valueRange"] | ./*[local-name()="valueRange"] | ./*[local-name()="rangeMinMax"]',
            $container,
        );
        if ($rangeNodes !== false && $rangeNodes->length > 0) {
            $matchedStructured = true;
            foreach ($rangeNodes as $rangeNode) {
                if (! $rangeNode instanceof \DOMElement) {
                    continue;
                }
                $min = CardDomHelper::normalizeCharacteristicNumber(
                    $this->firstText($xpath, ['./*[local-name()="min"]', './*[local-name()="minValue"]'], $rangeNode),
                );
                $minInc = CardDomHelper::parseCharacteristicMathInclusivity(
                    $this->firstText($xpath, ['./*[local-name()="minMathNotation"]', './*[local-name()="minInclusive"]'], $rangeNode),
                );
                $max = CardDomHelper::normalizeCharacteristicNumber(
                    $this->firstText($xpath, ['./*[local-name()="max"]', './*[local-name()="maxValue"]'], $rangeNode),
                );
                $maxInc = CardDomHelper::parseCharacteristicMathInclusivity(
                    $this->firstText($xpath, ['./*[local-name()="maxMathNotation"]', './*[local-name()="maxInclusive"]'], $rangeNode),
                );
                $bounds = CardDomHelper::mergeCharacteristicBounds($bounds, $min, $minInc, $max, $maxInc);
            }
        }

        // Direct <min>/<max> children directly under <value> or characteristic node
        $directMin = CardDomHelper::normalizeCharacteristicNumber(
            $this->firstText($xpath, ['./*[local-name()="min"]', './*[local-name()="minValue"]'], $container),
        );
        $directMax = CardDomHelper::normalizeCharacteristicNumber(
            $this->firstText($xpath, ['./*[local-name()="max"]', './*[local-name()="maxValue"]'], $container),
        );
        if ($directMin !== null || $directMax !== null) {
            $matchedStructured = true;
            $directMinInc = CardDomHelper::parseCharacteristicMathInclusivity(
                $this->firstText($xpath, ['./*[local-name()="minMathNotation"]', './*[local-name()="minInclusive"]'], $container),
            );
            $directMaxInc = CardDomHelper::parseCharacteristicMathInclusivity(
                $this->firstText($xpath, ['./*[local-name()="maxMathNotation"]', './*[local-name()="maxInclusive"]'], $container),
            );
            $bounds = CardDomHelper::mergeCharacteristicBounds($bounds, $directMin, $directMinInc, $directMax, $directMaxInc);
        }

        if (! $matchedStructured && $container->localName === 'value' && $container->childElementCount === 0) {
            $expr = CardDomHelper::parseCharacteristicValueExpression($container->textContent);
            $bounds = CardDomHelper::mergeCharacteristicBounds(
                $bounds,
                $expr['min'],
                $expr['min_inclusive'],
                $expr['max'],
                $expr['max_inclusive'],
            );
            array_push($bounds['values'], ...$expr['values']);
        }

        return $bounds;
    }
}
