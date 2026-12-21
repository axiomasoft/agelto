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

        $noticeCustomerCode = $ikz !== null ? $ikz['ikz_customer_code'] : null;
        ['parties' => $parties, 'stats' => $partiesStats] = $this->extractParties($xpath, $noticeCustomerCode);
        ['documents' => $documents, 'stats' => $documentsStats] = $this->extractDocuments($xpath, $identity, $allowedDocumentHosts);
        $details = $this->extractExtensionDetails($xpath);
        $regionCode = null;
        foreach ($parties as $party) {
            if ($party->role === ProcurementPartyRole::Customer && $party->organization->regionCode !== null) {
                $regionCode = $party->organization->regionCode;
                break;
            }
        }
        $regionCode ??= PartiesParser::extractTaxIdsFromCustomerCode($noticeCustomerCode)['region_code'];
        $regionCode ??= PartiesParser::regionCodeFromLabel($this->firstText($xpath, [
            '//*[local-name()="commonInfo"]/*[local-name()="region"]',
            '//*[local-name()="region"]',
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
            items: [],
            initialPrice: $initialPrice,
            regionCode: $regionCode,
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
                $rawInn = $this->firstText($xpath, ['./*[local-name()="INN"]'], $node);
                $rawKpp = $this->firstText($xpath, ['./*[local-name()="KPP"]'], $node);
                // Keep explicit XML <INN> format validation compatible with existing fixtures (EisAlternativeSourcesTest);
                // strict INN-10 checksum validation is always enforced when deriving inn/kpp from IKZ customer_code.
                $inn = $rawInn !== null && preg_match('/^(?:\d{10}|\d{12})$/D', $rawInn) === 1 ? $rawInn : null;
                $kpp = PartiesParser::isValidKpp($rawKpp) ? $rawKpp : null;
                $localCustomerCode = null;
                $derivedRegionCode = null;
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
                    if ($inn === null) {
                        $inn = $derived['inn'];
                    }
                    if ($kpp === null) {
                        $kpp = $derived['kpp'];
                    }
                    $derivedRegionCode = $derived['region_code'];
                }
                $partyRegionCode = PartiesParser::regionCodeFromKpp($kpp) ?? $derivedRegionCode;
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
                        platformCode: EisDefinition::CODE,
                        type: 'organization_code',
                        value: $regNum,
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
}
