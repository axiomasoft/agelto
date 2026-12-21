<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Procurement\Details\CommonInfoData;
use App\Dto\Procurement\Details\CommonInfoSnapshot;
use App\Dto\Procurement\Details\FinancingRowData;
use App\Dto\Procurement\Details\PurchaseItemRowData;
use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Dto\Procurement\Parsing\Rules\DetailRuleSetDto;
use App\Enums\Procurement\DetailSnapshotStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Procurement\Platform\Contracts\DomExtractor;
use App\Services\Procurement\Platform\Contracts\DriftCollector;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Разбор вкладки `common-info` карточки закупки ЕИС в {@see CommonInfoData}.
 * Только HTML → DTO, без записи в БД (это
 * `CommonInfoProcessor`). Устойчив к отсутствию отдельных блоков вёрстки — блок отсутствует →
 * соответствующее поле/список остаётся `null`/пустым, парсер не падает.
 */
final readonly class CommonInfoParser
{
    private const int IKZ_LENGTH = 36;

    private const string TERM_IKZ = 'Идентификационный код закупки (ИКЗ)';

    private const string TERM_ETP_NAME = 'Наименование электронной площадки в информационно-телекоммуникационной сети «Интернет»';

    private const string TERM_ETP_URL = 'Адрес электронной площадки в информационно-телекоммуникационной сети «Интернет»';

    private const string TERM_CONTACT_NAME = 'Ответственное должностное лицо';

    private const string TERM_CONTACT_EMAIL = 'Адрес электронной почты';

    private const string TERM_FINANCING_TOTAL = 'Финансовое обеспечение закупки (всего)';

    public function __construct(
        private ?DetailRuleSetDto $rules = null,
        private ?DomExtractor $dom = null,
        private ?DriftCollector $drift = null,
    ) {}

    public function parse(string|Crawler $html, bool $strict = false): CommonInfoSnapshot
    {
        try {
            $rules = $this->rules ?? EisDefaultParsingRules::detail();
            $aliases = $rules->commonInfo !== null ? $rules->commonInfo->fieldAliases : [];
            $termIkz = $aliases['ikz'][0] ?? self::TERM_IKZ;
            $termEtpName = $aliases['etp_name'][0] ?? self::TERM_ETP_NAME;
            $termEtpUrl = $aliases['etp_url'][0] ?? self::TERM_ETP_URL;
            $termContactName = $aliases['contact_name'][0] ?? self::TERM_CONTACT_NAME;
            $termContactEmail = $aliases['contact_email'][0] ?? self::TERM_CONTACT_EMAIL;
            $financingTerms = array_values(array_unique(array_filter(
                [...($aliases['financing_total'] ?? []), self::TERM_FINANCING_TOTAL],
                static fn (string $term): bool => $term !== '',
            )));

            $crawler = $html instanceof Crawler ? $html : new Crawler($html);

            $ikz = CardDomHelper::parseIkz($crawler, $termIkz, self::IKZ_LENGTH);
            $etp = CardDomHelper::parseEtp($crawler, $termEtpName, $termEtpUrl);
            $contactPerson = CardDomHelper::parseContactPerson($crawler, $termContactName, $termContactEmail);
            $financingRows = $this->parseFinancingRows(crawler: $crawler, strict: $strict, financingTerms: $financingTerms);
            $items = $this->parseItems(crawler: $crawler, strict: $strict);

            $this->warnIfBlockInfoSuppressed($crawler, $ikz, $etp, $contactPerson, $financingRows, $items);

            $isComplete = CardDomHelper::hasCompleteCommonInfoContainer(
                crawler: $crawler,
                financingTerm: $financingTerms,
                parsedFinancingRows: count($financingRows),
                parsedItems: count($items),
            );
            if (! $isComplete) {
                $this->drift?->record(new DriftSignal('common_info_incomplete', StageCode::Detail, $financingTerms[0] ?? self::TERM_FINANCING_TOTAL));
            }
            $initialPrice = $this->parseInitialPrice($crawler);
            if ($initialPrice === null && $this->dom !== null && $rules->envelope?->priceSelectors !== null) {
                $ownerDocument = $crawler->getNode(0)?->ownerDocument;
                $xpath = $ownerDocument instanceof \DOMDocument
                    ? new \DOMXPath($ownerDocument)
                    : $this->dom->loadHtml(is_string($html) ? $html : $crawler->html());
                $initialPrice = CardDomHelper::normalizeMoney($this->dom->firstText($xpath, $rules->envelope->priceSelectors) ?? '');
            }
            $details = $this->parseExtensionDetails($crawler);
            $customerTax = PartiesParser::extractTaxIdsFromCustomerCode($ikz['ikz_customer_code'] ?? null);
            $regionCode = $customerTax['region_code']
                ?? PartiesParser::regionCodeFromLabel(CardDomHelper::readDefinitionValue($crawler, 'Регион'));

            return new CommonInfoSnapshot(
                status: $isComplete
                    ? DetailSnapshotStatus::Complete
                    : DetailSnapshotStatus::Incomplete,
                commonInfo: new CommonInfoData(
                    extension: new EisDetailExtension(
                        ikzYear: $ikz['ikz_year'] ?? null,
                        ikzCustomerCode: $ikz['ikz_customer_code'] ?? null,
                        ikzPlanNumber: $ikz['ikz_plan_number'] ?? null,
                        ikzPlangraphNumber: $ikz['ikz_plangraph_number'] ?? null,
                        ikzOkpdClass: $ikz['ikz_okpd_class'] ?? null,
                        ikzOkpdSubclass: $ikz['ikz_okpd_subclass'] ?? null,
                        ikzOkpdGroup: $ikz['ikz_okpd_group'] ?? null,
                        ikzKvr: $ikz['ikz_kvr'] ?? null,
                        etpName: $etp['name'] ?? null,
                        etpUrl: $etp['url'] ?? null,
                        contactPersonName: $contactPerson['name'] ?? null,
                        contactPersonEmail: $contactPerson['email'] ?? null,
                        ikz: $ikz['ikz'] ?? null,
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
                    contactPersonName: $contactPerson['name'] ?? null,
                    contactPersonEmail: $contactPerson['email'] ?? null,
                    financingRows: $financingRows,
                    items: $items,
                    initialPrice: $initialPrice,
                    regionCode: $regionCode,
                ),
            );
        } catch (\Throwable $exception) {
            if ($strict) {
                throw $exception;
            }
            CardDomHelper::logWarning('Разбор вкладки common-info провалился целиком; snapshot failed', [
                'exception' => $exception->getMessage(),
            ]);

            return new CommonInfoSnapshot(
                status: DetailSnapshotStatus::Failed,
                commonInfo: new CommonInfoData,
            );
        }
    }

    private function parseInitialPrice(Crawler $crawler): ?string
    {
        foreach (['Начальная (максимальная) цена контракта', 'Максимальное значение цены контракта',
            'Начальная сумма цен единиц товара, работы, услуги'] as $label) {
            $value = CardDomHelper::readDefinitionValue(crawler: $crawler, term: $label);
            $amount = CardDomHelper::normalizeMoney($value ?? '');
            if ($amount !== null) {
                return $amount;
            }
        }

        return null;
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
     *     advantages: list<string>|null,
     *     national_regime: list<string>|null,
     *     participant_requirements: list<string>|null,
     *     execution_starts_at: string|null,
     *     execution_ends_at: string|null,
     *     print_form_urls: list<string>|null,
     * }
     */
    private function parseExtensionDetails(Crawler $crawler): array
    {
        $planGraphTerms = ['Номер позиции плана-графика', 'Позиция плана-графика'];
        $planGraphPosition = $this->firstDefinitionValue($crawler, $planGraphTerms);
        $planGraphUrl = $this->firstDefinitionLink($crawler, [...$planGraphTerms, 'Ссылка на позицию плана-графика']);

        $bidSecurity = $this->parseSecurityBlock(
            crawler: $crawler,
            flagTerms: ['Требование обеспечения заявки', 'Обеспечение заявки на участие в закупке', 'Обеспечение заявки'],
            amountTerms: ['Размер обеспечения заявки', 'Размер обеспечения заявки на участие в закупке'],
            percentTerms: ['Размер обеспечения заявки (в процентах)', 'Процент обеспечения заявки'],
        );

        $performanceSecurity = $this->parseSecurityBlock(
            crawler: $crawler,
            flagTerms: ['Требование обеспечения исполнения контракта', 'Обеспечение исполнения контракта'],
            amountTerms: ['Размер обеспечения исполнения контракта'],
            percentTerms: ['Размер обеспечения исполнения контракта (в процентах)', 'Процент обеспечения исполнения контракта'],
        );

        $advantages = $this->collectSectionLists($crawler, ['Преимущества']);
        $nationalRegime = $this->collectSectionLists($crawler, [
            'Национальный режим',
            'Условия допуска товаров',
            'Ограничение допуска',
            'Запрет на допуск',
        ]);
        $participantRequirements = $this->collectSectionLists($crawler, [
            'Требования к участникам закупки',
            'Единые требования к участникам',
            'Дополнительные требования к участникам закупки',
        ]);

        return [
            'plan_graph_position' => $planGraphPosition,
            'plan_graph_url' => $planGraphUrl,
            'bid_security_required' => $bidSecurity['required'],
            'bid_security_percent' => $bidSecurity['percent'],
            'bid_security_amount' => $bidSecurity['amount'],
            'performance_security_required' => $performanceSecurity['required'],
            'performance_security_percent' => $performanceSecurity['percent'],
            'performance_security_amount' => $performanceSecurity['amount'],
            'is_smp_only' => $this->parseSmpOnly($crawler),
            'anti_dumping_applied' => CardDomHelper::parseBooleanFlag($this->firstDefinitionValue($crawler, ['Применение антидемпинговых мер', 'Антидемпинговые меры'])),
            'treasury_support' => CardDomHelper::parseBooleanFlag($this->firstDefinitionValue($crawler, ['Казначейское сопровождение'])),
            'advantages' => $advantages,
            'national_regime' => $nationalRegime,
            'participant_requirements' => $participantRequirements,
            'execution_starts_at' => $this->firstDefinitionValue($crawler, ['Дата начала исполнения контракта', 'Срок исполнения контракта (начало)']),
            'execution_ends_at' => $this->firstDefinitionValue($crawler, ['Дата окончания исполнения контракта', 'Срок исполнения контракта (окончание)', 'Срок исполнения контракта']),
            'print_form_urls' => $this->parsePrintFormUrls($crawler),
        ];
    }

    /**
     * @param  list<string>  $flagTerms
     * @param  list<string>  $amountTerms
     * @param  list<string>  $percentTerms
     * @return array{required: bool|null, percent: string|null, amount: string|null}
     */
    private function parseSecurityBlock(Crawler $crawler, array $flagTerms, array $amountTerms, array $percentTerms): array
    {
        $flagText = $this->firstDefinitionValue($crawler, $flagTerms);
        $amountText = $this->firstDefinitionValue($crawler, $amountTerms);
        $percentText = $this->firstDefinitionValue($crawler, $percentTerms);

        $required = CardDomHelper::parseBooleanFlag($flagText);
        $amount = CardDomHelper::normalizeMoney($amountText ?? '');
        $percent = CardDomHelper::parsePercent($percentText) ?? ($amountText !== null && str_contains($amountText, '%') ? CardDomHelper::parsePercent($amountText) : null);

        if ($required === null && ($amount !== null || $percent !== null)) {
            $required = true;
        }

        return [
            'required' => $required,
            'percent' => $percent,
            'amount' => $amount,
        ];
    }

    private function parseSmpOnly(Crawler $crawler): ?bool
    {
        $flagText = $this->firstDefinitionValue($crawler, [
            'Ограничение участия (СМП, СОНО)',
            'Ограничение для субъектов малого предпринимательства',
            'Закупка у СМП и СОНО',
            'Преимущество для субъектов малого предпринимательства',
        ]);
        $flag = CardDomHelper::parseBooleanFlag($flagText);
        if ($flag !== null) {
            return $flag;
        }
        $restrictionsText = $this->firstDefinitionValue($crawler, ['Ограничения участия в определении поставщика (подрядчика, исполнителя)']);
        if ($restrictionsText !== null) {
            $lower = mb_strtolower(CardDomHelper::normalizeWhitespace($restrictionsText));
            if (preg_match('/(?:субъект(?:ам|ов)\s+малого\s+предпринимательства|смп\s+и\s+соно)/u', $lower) === 1
                && preg_match('/\bне\s+установлен/u', $lower) !== 1) {
                return true;
            }
            if (CardDomHelper::parseBooleanFlag($lower) === false) {
                return false;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $terms
     */
    private function firstDefinitionValue(Crawler $crawler, array $terms): ?string
    {
        foreach ($terms as $term) {
            $value = CardDomHelper::readDefinitionValue($crawler, $term);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $terms
     */
    private function firstDefinitionLink(Crawler $crawler, array $terms): ?string
    {
        foreach ($terms as $term) {
            $link = CardDomHelper::readDefinitionLink($crawler, $term);
            if ($link !== null && trim($link) !== '') {
                return trim($link);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $terms
     * @return list<string>|null
     */
    private function collectSectionLists(Crawler $crawler, array $terms): ?array
    {
        $items = [];
        foreach ($terms as $term) {
            $found = CardDomHelper::parseSectionList($crawler, $term);
            if ($found !== null) {
                array_push($items, ...$found);
            }
        }

        return $items === [] ? null : array_values(array_unique($items));
    }

    /**
     * @return list<string>|null
     */
    private function parsePrintFormUrls(Crawler $crawler): ?array
    {
        $urls = [];
        foreach (['Ссылки на печатные формы', 'Печатная форма'] as $term) {
            $section = CardDomHelper::titleSection($crawler, $term);
            if ($section === null) {
                continue;
            }
            foreach ($section->filter('a[href]') as $anchor) {
                $href = trim((string) (new Crawler($anchor))->attr('href'));
                if ($href !== '') {
                    $urls[] = $href;
                }
            }
        }

        return $urls === [] ? null : array_values(array_unique($urls));
    }

    /**
     * @param  list<string>  $financingTerms
     * @return list<FinancingRowData>
     */
    private function parseFinancingRows(Crawler $crawler, bool $strict, array $financingTerms = [self::TERM_FINANCING_TOTAL]): array
    {
        try {
            $section = CardDomHelper::findSection($crawler, $financingTerms);

            if ($section === null) {
                return [];
            }

            $table = $section->filter('table.tableBlock')->first();

            if ($table->count() === 0) {
                return [];
            }

            $headers = CardDomHelper::financingHeaderTexts($table);
            $dataRows = $table->filter('tr')->reduce(static fn (Crawler $tr): bool => $tr->filter('th')->count() === 0 && $tr->filter('td')->count() > 0);

            if ($dataRows->count() === 0) {
                return [];
            }

            $rows = [];
            foreach ($dataRows as $rowNode) {
                $values = (new Crawler($rowNode))->filter('td')->each(static fn (Crawler $td): string => trim($td->text()));
                foreach ($headers as $index => $header) {
                    $year = CardDomHelper::parseFiscalYear($header);
                    if ($year === null) {
                        continue;
                    }
                    $rawCell = $values[$index] ?? '';
                    $amount = CardDomHelper::normalizeMoney($rawCell) ?? CardDomHelper::normalizeAmount($rawCell);
                    if ($amount === null) {
                        continue;
                    }
                    $rows[] = new FinancingRowData(fiscalYear: $year, amount: $amount);
                }
            }

            return $rows;
        } catch (\Throwable $exception) {
            if ($strict) {
                throw $exception;
            }

            return [];
        }
    }

    /**
     * @return list<PurchaseItemRowData>
     */
    private function parseItems(Crawler $crawler, bool $strict): array
    {
        try {
            $reservedPositions = [];
            $rows = $this->collectItemRows($crawler, $reservedPositions);
            if ($reservedPositions === [] && count($rows) > 1) {
                $this->sortUnpositionedItemRows($rows);
            }

            return $this->buildPurchaseItems($rows, $reservedPositions);
        } catch (\Throwable $exception) {
            if ($strict) {
                throw $exception;
            }

            return [];
        }
    }

    /**
     * @param  array<int, true>  $reservedPositions
     * @return list<array{
     *     explicitPosition: int|null,
     *     name: string,
     *     characteristics: list<array{
     *         code: string|null,
     *         name: string,
     *         value_type: string|null,
     *         values: list<string>,
     *         min: string|null,
     *         min_inclusive: bool|null,
     *         max: string|null,
     *         max_inclusive: bool|null,
     *         unit: string|null,
     *         mandatory: bool|null,
     *         filling_instruction: string|null,
     *     }>,
     *     scheme: string,
     *     okpd2: string|null,
     *     ktru: string|null,
     *     unit: string|null,
     *     quantity: string|null,
     *     unitPrice: string|null,
     *     totalCost: string|null,
     * }>
     */
    private function collectItemRows(Crawler $crawler, array &$reservedPositions): array
    {
        $rows = [];
        foreach (CardDomHelper::itemTables($crawler) as $node) {
            $table = new Crawler($node);
            $itemRows = CardDomHelper::itemRows($table);
            if ($itemRows->count() === 0) {
                continue;
            }
            $headerCount = $table->children('thead')->children('tr')->first()->children()->count();
            $expectedColumns = match ($headerCount) {
                5 => 5,
                6 => 6,
                default => 7,
            };

            $allBodyRows = [];
            foreach ($table->children('tbody')->children('tr') as $trNode) {
                if ($trNode instanceof \DOMElement) {
                    $allBodyRows[] = $trNode;
                }
            }

            $totalBodyRows = count($allBodyRows);
            for ($i = 0; $i < $totalBodyRows; $i++) {
                $trCrawler = new Crawler($allBodyRows[$i]);
                if (! CardDomHelper::isItemRow($trCrawler)) {
                    continue;
                }

                $detailRows = [];
                $j = $i + 1;
                while ($j < $totalBodyRows && ! CardDomHelper::isItemRow(new Crawler($allBodyRows[$j]))) {
                    $detailRows[] = $allBodyRows[$j];
                    $j++;
                }

                $row = $this->parseItemRow($trCrawler, $expectedColumns, $reservedPositions, $detailRows);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, true>  $reservedPositions
     * @param  list<\DOMElement>  $detailRows
     * @return array{
     *     explicitPosition: int|null,
     *     name: string,
     *     characteristics: list<array{
     *         code: string|null,
     *         name: string,
     *         value_type: string|null,
     *         values: list<string>,
     *         min: string|null,
     *         min_inclusive: bool|null,
     *         max: string|null,
     *         max_inclusive: bool|null,
     *         unit: string|null,
     *         mandatory: bool|null,
     *         filling_instruction: string|null,
     *     }>,
     *     scheme: string,
     *     okpd2: string|null,
     *     ktru: string|null,
     *     unit: string|null,
     *     quantity: string|null,
     *     unitPrice: string|null,
     *     totalCost: string|null,
     * }|null
     */
    private function parseItemRow(Crawler $tr, int $expectedColumns, array &$reservedPositions, array $detailRows = []): ?array
    {
        $cells = $tr->children('td');
        if ($cells->count() < $expectedColumns) {
            return null;
        }

        $positionNumber = trim($cells->eq(0)->text());
        $explicitPosition = $positionNumber !== '' && ctype_digit($positionNumber) ? (int) $positionNumber : null;
        if ($explicitPosition !== null) {
            if ($explicitPosition < 1 || $explicitPosition > 2_147_483_647 || isset($reservedPositions[$explicitPosition])) {
                $explicitPosition = null;
            } else {
                $reservedPositions[$explicitPosition] = true;
            }
        }
        [$okpd2Code, $ktruCode] = CardDomHelper::splitClassifierCode(trim($cells->eq(1)->text()));

        return [
            'explicitPosition' => $explicitPosition,
            'name' => trim($cells->eq(2)->text()),
            'characteristics' => CardDomHelper::extractHtmlKtruCharacteristics($detailRows),
            'scheme' => CardDomHelper::classifierScheme(okpd2Code: $okpd2Code, ktruCode: $ktruCode),
            'okpd2' => $okpd2Code,
            'ktru' => $ktruCode,
            'unit' => $expectedColumns === 5 ? null : (trim($cells->eq(3)->text()) ?: null),
            'quantity' => match ($expectedColumns) {
                5 => CardDomHelper::normalizeAmount(trim($cells->eq(3)->text())),
                6 => null,
                default => CardDomHelper::normalizeAmount(trim($cells->eq(4)->text())),
            },
            'unitPrice' => match ($expectedColumns) {
                5 => null,
                6 => CardDomHelper::normalizeAmount(trim($cells->eq(4)->text())),
                default => CardDomHelper::normalizeAmount(trim($cells->eq(5)->text())),
            },
            'totalCost' => CardDomHelper::normalizeAmount(trim($cells->eq($expectedColumns - 1)->text())),
        ];
    }

    /**
     * @param  list<array{
     *     explicitPosition: int|null,
     *     name: string,
     *     characteristics: list<array{
     *         code: string|null,
     *         name: string,
     *         value_type: string|null,
     *         values: list<string>,
     *         min: string|null,
     *         min_inclusive: bool|null,
     *         max: string|null,
     *         max_inclusive: bool|null,
     *         unit: string|null,
     *         mandatory: bool|null,
     *         filling_instruction: string|null,
     *     }>,
     *     scheme: string,
     *     okpd2: string|null,
     *     ktru: string|null,
     *     unit: string|null,
     *     quantity: string|null,
     *     unitPrice: string|null,
     *     totalCost: string|null,
     * }>  $rows
     */
    private function sortUnpositionedItemRows(array &$rows): void
    {
        usort($rows, static fn (array $a, array $b): int => [
            $a['ktru'] ?? '',
            $a['okpd2'] ?? '',
            $a['name'],
            $a['totalCost'] ?? '',
            $a['unitPrice'] ?? '',
            $a['quantity'] ?? '',
        ] <=> [
            $b['ktru'] ?? '',
            $b['okpd2'] ?? '',
            $b['name'],
            $b['totalCost'] ?? '',
            $b['unitPrice'] ?? '',
            $b['quantity'] ?? '',
        ]);
    }

    /**
     * @param  list<array{
     *     explicitPosition: int|null,
     *     name: string,
     *     characteristics: list<array{
     *         code: string|null,
     *         name: string,
     *         value_type: string|null,
     *         values: list<string>,
     *         min: string|null,
     *         min_inclusive: bool|null,
     *         max: string|null,
     *         max_inclusive: bool|null,
     *         unit: string|null,
     *         mandatory: bool|null,
     *         filling_instruction: string|null,
     *     }>,
     *     scheme: string,
     *     okpd2: string|null,
     *     ktru: string|null,
     *     unit: string|null,
     *     quantity: string|null,
     *     unitPrice: string|null,
     *     totalCost: string|null,
     * }>  $rows
     * @param  array<int, true>  $reservedPositions
     * @return list<PurchaseItemRowData>
     */
    private function buildPurchaseItems(array $rows, array $reservedPositions): array
    {
        $items = [];
        foreach ($rows as $index => $row) {
            $position = $row['explicitPosition'];
            if ($position === null) {
                $position = $index + 1;
                while (isset($reservedPositions[$position])) {
                    $position++;
                }
                $reservedPositions[$position] = true;
            }
            $items[] = new PurchaseItemRowData(
                positionNumber: $position,
                name: $row['name'],
                characteristics: CardDomHelper::encodeKtruCharacteristics($row['characteristics']),
                classifierScheme: $row['scheme'],
                classifierCodeOkpd2: $row['okpd2'],
                classifierCodeKtru: $row['ktru'],
                unit: $row['unit'],
                quantity: $row['quantity'],
                unitPrice: $row['unitPrice'],
                totalCost: $row['totalCost'],
            );
        }

        return $items;
    }

    /**
     * @param  array<string, int|string>  $ikz
     * @param  array<string, string>  $etp
     * @param  array<string, string>  $contactPerson
     * @param  list<FinancingRowData>  $financingRows
     * @param  list<PurchaseItemRowData>  $items
     */
    private function warnIfBlockInfoSuppressed(Crawler $crawler, array $ikz, array $etp, array $contactPerson, array $financingRows, array $items): void
    {
        if ($ikz !== [] || $etp !== [] || $contactPerson !== [] || $financingRows !== [] || $items !== []) {
            return;
        }

        CardDomHelper::warnIfBlockInfoSuppressed($crawler, 'На вкладке common-info есть блоки blockInfo, но не распознано ни одного поля');
    }
}
