<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Organization\OrganizationIdentifierData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Dto\Procurement\Parsing\Rules\DetailRuleSetDto;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Procurement\Platform\Contracts\DriftCollector;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Разбор организаций и их ролей на вкладке `common-info` карточки закупки ЕИС
 * в список {@see PartyData}. Только HTML → DTO, без
 * записи в БД (это `OrganizationPartiesProcessor`) и без entity resolution (это
 * `OrganizationResolver`) — здесь организация ровно как упомянута в источнике.
 */
final readonly class PartiesParser
{
    /**
     * @var array<string, ProcurementPartyRole>
     */
    private const array ROLE_MAP = EisDefaultParsingRules::PARTY_ROLE_MAP;

    /**
     * Упорядоченный словарь сопоставления названий субъектов РФ (нормализованный нижний регистр,
     * `ё` → `е`) к двузначному коду региона КПП/ФНС. Более специфичные подстроки идут раньше.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const array REGION_PATTERNS = [
        ['ямало-ненецк', '89'],
        ['ханты-манс', '86'],
        ['югра', '86'],
        ['ненецк', '83'],
        ['чукотск', '87'],
        ['еврейск', '79'],
        ['алтайск', '22'],
        ['республика алтай', '04'],
        ['алтай респ', '04'],
        ['московск', '50'],
        ['москв', '77'],
        ['ленинградск', '47'],
        ['санкт-петербург', '78'],
        ['севастопол', '92'],
        ['нижегород', '52'],
        ['новгород', '53'],
        ['башкортостан', '02'],
        ['адыге', '01'],
        ['буряти', '03'],
        ['дагестан', '05'],
        ['ингушети', '06'],
        ['кабардино-балкар', '07'],
        ['калмыки', '08'],
        ['карачаево-черкес', '09'],
        ['карели', '10'],
        ['коми', '11'],
        ['марий эл', '12'],
        ['мордови', '13'],
        ['якути', '14'],
        ['саха', '14'],
        ['осети', '15'],
        ['татарстан', '16'],
        ['тыва', '17'],
        ['удмурт', '18'],
        ['хакаси', '19'],
        ['чечен', '20'],
        ['чуваш', '21'],
        ['краснодар', '23'],
        ['краснояр', '24'],
        ['приморск', '25'],
        ['ставропол', '26'],
        ['хабаровск', '27'],
        ['амурск', '28'],
        ['архангельск', '29'],
        ['астрахан', '30'],
        ['белгород', '31'],
        ['брянск', '32'],
        ['владимирск', '33'],
        ['волгоград', '34'],
        ['вологодск', '35'],
        ['воронеж', '36'],
        ['ивановск', '37'],
        ['иркутск', '38'],
        ['калининград', '39'],
        ['калужск', '40'],
        ['камчат', '41'],
        ['кемеров', '42'],
        ['кузбасс', '42'],
        ['кировск', '43'],
        ['костром', '44'],
        ['курган', '45'],
        ['курск', '46'],
        ['липецк', '48'],
        ['магадан', '49'],
        ['мурман', '51'],
        ['новосибир', '54'],
        ['омск', '55'],
        ['оренбург', '56'],
        ['орлов', '57'],
        ['пензен', '58'],
        ['пермск', '59'],
        ['псковск', '60'],
        ['ростовск', '61'],
        ['рязанск', '62'],
        ['самарск', '63'],
        ['саратов', '64'],
        ['сахалин', '65'],
        ['свердлов', '66'],
        ['смоленск', '67'],
        ['тамбовск', '68'],
        ['тверск', '69'],
        ['томск', '70'],
        ['тульск', '71'],
        ['тюменск', '72'],
        ['ульянов', '73'],
        ['челябинск', '74'],
        ['забайкал', '75'],
        ['ярослав', '76'],
        ['запорож', '90'],
        ['крым', '91'],
        ['донецк', '93'],
        ['днр', '93'],
        ['луганск', '94'],
        ['лнр', '94'],
        ['херсон', '95'],
        ['байконур', '99'],
    ];

    public static function isValidInn(?string $inn): bool
    {
        if ($inn === null) {
            return false;
        }
        if (substr($inn, 0, 2) === '00') {
            return false;
        }
        $length = strlen($inn);
        if ($length === 10 && ctype_digit($inn)) {
            $weights = [2, 4, 10, 3, 5, 9, 4, 6, 8];
            $sum = 0;
            for ($i = 0; $i < 9; $i++) {
                $sum += ((int) $inn[$i]) * $weights[$i];
            }

            return ($sum % 11) % 10 === (int) $inn[9];
        }
        if ($length === 12 && ctype_digit($inn)) {
            $w1 = [7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
            $w2 = [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
            $s1 = 0;
            for ($i = 0; $i < 10; $i++) {
                $s1 += ((int) $inn[$i]) * $w1[$i];
            }
            $s2 = 0;
            for ($i = 0; $i < 11; $i++) {
                $s2 += ((int) $inn[$i]) * $w2[$i];
            }

            return ($s1 % 11) % 10 === (int) $inn[10] && ($s2 % 11) % 10 === (int) $inn[11];
        }

        return false;
    }

    public static function isValidKpp(?string $kpp): bool
    {
        if ($kpp === null || preg_match('/^\d{4}[\dA-Z]{2}\d{3}$/D', $kpp) !== 1) {
            return false;
        }

        return substr($kpp, 0, 2) !== '00';
    }

    public static function regionCodeFromKpp(?string $kpp): ?string
    {
        return self::isValidKpp($kpp) ? substr((string) $kpp, 0, 2) : null;
    }

    public static function regionCodeFromLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }
        $trimmed = trim(CardDomHelper::normalizeWhitespace($label));
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d{2}$/D', $trimmed) === 1 && $trimmed !== '00') {
            return $trimmed;
        }
        $normalized = str_replace('ё', 'е', mb_strtolower($trimmed));
        foreach (self::REGION_PATTERNS as [$needle, $code]) {
            if (str_contains($normalized, $needle)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Извлекает ИНН-10 и КПП-9 из 20-значного `customer_code` ИКЗ (Приказ Минфина РФ № 55н):
     * 1 цифра (префикс уровня) + 10 цифр ИНН + 9 знаков КПП.
     * При невалидной контрольной сумме ИНН возвращает все `null`, не фабрикуя реквизиты.
     *
     * @return array{inn: ?string, kpp: ?string, region_code: ?string}
     */
    public static function extractTaxIdsFromCustomerCode(?string $customerCode): array
    {
        $empty = ['inn' => null, 'kpp' => null, 'region_code' => null];
        if ($customerCode === null || strlen($customerCode) !== 20 || preg_match('/^\d{20}$/D', $customerCode) !== 1) {
            return $empty;
        }
        if ($customerCode === str_repeat('0', 20)) {
            return $empty;
        }
        $inn = substr($customerCode, 1, 10);
        if (! self::isValidInn($inn)) {
            return $empty;
        }
        $kpp = substr($customerCode, 11, 9);
        if (! self::isValidKpp($kpp)) {
            return ['inn' => $inn, 'kpp' => null, 'region_code' => null];
        }

        return [
            'inn' => $inn,
            'kpp' => $kpp,
            'region_code' => substr($kpp, 0, 2),
        ];
    }

    public function __construct(
        private ?DetailRuleSetDto $rules = null,
        private ?DriftCollector $drift = null,
    ) {}

    /** @return list<PartyData> */
    public function parse(string|Crawler $html, bool $strict = false): array
    {
        return $this->parseWithReconciliation($html, $strict)['parties'];
    }

    /** @return array{parties: list<PartyData>, complete: bool} */
    public function parseWithReconciliation(string|Crawler $html, bool $strict = false): array
    {
        try {
            $snapshot = $this->snapshot($html);
            if (! $snapshot['complete']) {
                $this->drift?->record(new DriftSignal('parties_incomplete', StageCode::Detail, 'section.organizations-block'));
                CardDomHelper::logWarning('Вкладка common-info не содержит подтверждённый полный набор сторон.');
            }

            return $snapshot;
        } catch (\UnexpectedValueException $exception) {
            CardDomHelper::logWarning($exception->getMessage());

            return ['parties' => [], 'complete' => false];
        } catch (\Throwable $exception) {
            if ($strict) {
                throw $exception;
            }

            return ['parties' => [], 'complete' => false];
        }
    }

    /** @param list<PartyData> $parties */
    public function authorizesReconciliation(string|Crawler $html, array $parties, bool $strict = false): bool
    {
        try {
            $snapshot = $this->snapshot($html);

            return $snapshot['complete'] && $snapshot['parties'] == $parties;
        } catch (\UnexpectedValueException) {
            return false;
        } catch (\Throwable $exception) {
            if ($strict) {
                throw $exception;
            }
            CardDomHelper::logWarning('Вкладка common-info не содержит подтверждённый полный набор сторон.');

            return false;
        }
    }

    /** @return array{parties: list<PartyData>, complete: bool} */
    private function snapshot(string|Crawler $html): array
    {
        $rules = $this->rules ?? EisDefaultParsingRules::detail();
        $crawler = $html instanceof Crawler ? $html : new Crawler($html);
        $table = CardDomHelper::firstMatching($crawler, $rules->parties?->customerSectionSelectors, 'section.organizations-block table.parties-table');

        // The lot layout contains its own tables for goods and purchasing requirements.
        if ($table->matches('.lots-block')) {
            return $this->parseReal($crawler);
        }

        if ($table->count() > 0 && ($table->nodeName() === 'table' || $table->filter('tbody tr')->count() > 0)) {
            $rows = $table->filter('tbody tr');
            $parties = array_values(array_filter($rows->each(fn (Crawler $row): ?PartyData => $this->parseRow($row))));

            return ['parties' => $parties, 'complete' => count($parties) === $rows->count()];
        }

        return $this->parseReal($crawler);
    }

    /** @return array{parties: list<PartyData>, complete: bool} */
    private function parseReal(Crawler $crawler): array
    {
        $placement = $crawler->filter('section.blockInfo__section, p.blockInfo__section')->reduce(function (Crawler $section): bool {
            return ($this->definition($section, 'Размещение осуществляет') !== null
                || $section->filter('.section__title')->reduce(fn (Crawler $label): bool => $this->normalize($label->text()) === 'Размещение осуществляет')->count() === 1)
                && $section->filter('a[href*="/epz/organization/view/info.html?"]')->count() > 0;
        });
        if ($placement->count() === 0) {
            return $this->customerWithoutOrganizationLink($crawler);
        }

        ['name' => $name, 'roleText' => $roleText, 'role' => $role, 'code' => $code] = $this->parsePlacementSection($crawler, $placement);
        $complete = $role !== null;
        $customers = $this->collectLotCustomers($crawler, $complete);

        $allCodes = $this->customerCodes($crawler);
        $unlinkedCustomerPlan = $role === ProcurementPartyRole::Customer
            && $allCodes === []
            && $customers === []
            && $this->definition($crawler, 'Сведения о связи с позицией плана-графика') === 'Связь с позицией плана-графика не установлена';
        $this->requireComplete($allCodes !== [] || $unlinkedCustomerPlan);

        if ($role === ProcurementPartyRole::Customer && ! $unlinkedCustomerPlan) {
            if (count($allCodes) === 1) {
                $customerCode = $allCodes[0];
                $this->requireComplete($customers === [] || $customers === [$customerCode => $name]);
                $customers[$customerCode] = $name;
            } else {
                // Совместная закупка, где организатором выступает один из заказчиков:
                // каждый заказчик из `.lots-block` должен иметь собственный ИКЗ/customer_code.
                $this->requireComplete($customers !== [] && count($customers) === count($allCodes));
            }
        }

        $customerCodes = array_map('strval', array_keys($customers));
        sort($customerCodes);
        sort($allCodes);
        $complete = $complete && $customerCodes === $allCodes;

        $this->verifyTruInfoCustomers($crawler, $unlinkedCustomerPlan ? [$name] : $customers, $complete);
        $contact = $this->parseContactBlock($crawler, $name, $roleText);

        return [
            'parties' => $this->buildRealParties($name, $code, $role, $allCodes, $customers, $contact),
            'complete' => $complete,
        ];
    }

    /** @return array{name: string, roleText: string, role: ?ProcurementPartyRole, code: string} */
    private function parsePlacementSection(Crawler $crawler, Crawler $placement): array
    {
        $link = $placement->filter('a[href*="/epz/organization/view/info.html?"]');
        $this->requireComplete($link->count() === 1);
        $name = $this->normalize($link->text()) ?: $this->placementName($crawler) ?? '';
        $roleText = $this->normalize(str_replace($name, '', $this->definition($placement, 'Размещение осуществляет')
            ?? $this->definition($crawler, 'Размещение осуществляет') ?? ''));
        $role = $this->resolveRole($roleText);
        $this->requireComplete($name !== '');
        parse_str(parse_url($link->attr('href') ?? '', PHP_URL_QUERY) ?: '', $query);
        $code = $query['organizationCode'] ?? null;
        $this->requireComplete(is_string($code) && preg_match('/^\d+$/D', $code) === 1);

        return ['name' => $name, 'roleText' => $roleText, 'role' => $role, 'code' => $code];
    }

    /** @return array<int|string, string> */
    private function collectLotCustomers(Crawler $crawler, bool &$complete): array
    {
        $customers = [];
        $crawler->filter('.lots-block')->each(function (Crawler $block) use (&$customers, &$complete): void {
            $title = $block->filter('.lots-block-title .collapse__title_text');
            $this->requireComplete($title->count() === 1);
            $text = $this->normalize($title->text());
            if (preg_match('/^Требования заказчика\s*(?:«(.+)»|"(.+)"|“(.+)”)$/uD', $text, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                $complete = false;

                return;
            }
            $codes = $this->customerCodes($block);
            $this->requireComplete(count($codes) === 1);
            $customerCode = $codes[0];
            $customerName = trim($match[1] ?? $match[2] ?? $match[3] ?? '');
            $this->requireComplete($customerName !== '' && (! isset($customers[$customerCode]) || $customers[$customerCode] === $customerName));
            $customers[$customerCode] = $customerName;
        });

        return $customers;
    }

    /** @param array<int|string, string> $allowedCustomerNames */
    private function verifyTruInfoCustomers(Crawler $crawler, array $allowedCustomerNames, bool &$complete): void
    {
        // truInfo is only a cross-check. Its names are not global organization identities.
        $crawler->filter('tr[class*="truInfo_"] > td.tableBlock__col_header')->each(function (Crawler $cell) use ($allowedCustomerNames, &$complete): void {
            $complete = $complete && in_array($this->normalize($cell->text()), $allowedCustomerNames, true);
        });
    }

    private function parseContactBlock(Crawler $crawler, string $name, string $roleText): Crawler
    {
        $contactBlocks = $crawler->filter('.row.blockInfo')->reduce(fn (Crawler $block): bool => $block->filter('h2.blockInfo__title')->count() === 1
            && $this->normalize($block->filter('h2.blockInfo__title')->text()) === 'Контактная информация'
        );
        $this->requireComplete($contactBlocks->count() === 1);
        $contact = $contactBlocks->first();
        $this->requireComplete($this->definition($contact, 'Организация, осуществляющая размещение') === $name);
        $this->requireComplete($this->definition($contact, 'Размещение осуществляет') === $roleText);

        return $contact;
    }

    /**
     * @param  list<string>  $allCodes
     * @param  array<int|string, string>  $customers
     * @return list<PartyData>
     */
    private function buildRealParties(
        string $name,
        string $code,
        ?ProcurementPartyRole $role,
        array $allCodes,
        array $customers,
        Crawler $contact,
    ): array {
        $contactRegion = self::regionCodeFromLabel($this->definition($contact, 'Регион'));
        $isSelfSingleCustomer = $role === ProcurementPartyRole::Customer && count($allCodes) === 1;
        $selfTax = $isSelfSingleCustomer
            ? self::extractTaxIdsFromCustomerCode($allCodes[0])
            : ['inn' => null, 'kpp' => null, 'region_code' => null];
        $organization = new OrganizationData(
            fullName: $name,
            inn: $selfTax['inn'],
            kpp: $selfTax['kpp'],
            addressRaw: $this->definition($contact, 'Место нахождения'),
            phone: $this->definition($contact, 'Номер контактного телефона'),
            email: $this->definition($contact, 'Адрес электронной почты'),
            identifiers: $isSelfSingleCustomer
                ? [new OrganizationIdentifierData(platformCode: EisDefinition::CODE, type: 'organization_code', value: $code),
                    new OrganizationIdentifierData(platformCode: EisDefinition::CODE, type: 'customer_code', value: $allCodes[0])]
                : [new OrganizationIdentifierData(platformCode: EisDefinition::CODE, type: 'organization_code', value: $code)],
            regionCode: $selfTax['region_code'] ?? $contactRegion,
        );
        $person = $this->definition($contact, 'Ответственное должностное лицо');
        $parties = [new PartyData(role: ProcurementPartyRole::Placer, organization: $organization, contactPersonName: $person)];
        if ($role !== null && $role !== ProcurementPartyRole::Placer && ($role !== ProcurementPartyRole::Customer || $isSelfSingleCustomer || $allCodes === [])) {
            $parties[] = new PartyData(role: $role, organization: $organization, contactPersonName: $person);
        }

        if (! $isSelfSingleCustomer) {
            foreach ($customers as $customerCode => $customerName) {
                $customerCodeStr = (string) $customerCode;
                $customerTax = self::extractTaxIdsFromCustomerCode($customerCodeStr);
                $parties[] = new PartyData(
                    role: ProcurementPartyRole::Customer,
                    organization: new OrganizationData(
                        fullName: $customerName,
                        inn: $customerTax['inn'],
                        kpp: $customerTax['kpp'],
                        identifiers: [
                            new OrganizationIdentifierData(platformCode: EisDefinition::CODE, type: 'customer_code', value: $customerCodeStr),
                        ],
                        regionCode: $customerTax['region_code'],
                    ),
                );
            }
        }

        return $parties;
    }

    /** @return array{parties: list<PartyData>, complete: bool} */
    private function customerWithoutOrganizationLink(Crawler $crawler): array
    {
        $notice223 = $this->parseNotice223Organization($crawler);
        if ($notice223 !== null) {
            return $notice223;
        }

        $name = $this->placementName($crawler);
        $codes = $this->customerCodes($crawler);
        if ($name === null || count($codes) !== 1 || $this->definition($crawler, 'Размещение осуществляет') !== 'Заказчик') {
            return ['parties' => [], 'complete' => false];
        }

        $customerTax = self::extractTaxIdsFromCustomerCode($codes[0]);
        $organization = new OrganizationData(
            fullName: $name,
            inn: $customerTax['inn'],
            kpp: $customerTax['kpp'],
            identifiers: [
                new OrganizationIdentifierData(platformCode: EisDefinition::CODE, type: 'customer_code', value: $codes[0]),
            ],
            regionCode: $customerTax['region_code'] ?? self::regionCodeFromLabel($this->definition($crawler, 'Регион')),
        );

        return ['parties' => [
            new PartyData(role: ProcurementPartyRole::Placer, organization: $organization),
            new PartyData(role: ProcurementPartyRole::Customer, organization: $organization),
        ], 'complete' => true];
    }

    /**
     * Разбирает организацию из карточки 223-ФЗ (`notice223/common-info.html`) по матрице H0.
     *
     * @return array{parties: list<PartyData>, complete: bool}|null
     */
    private function parseNotice223Organization(Crawler $crawler): ?array
    {
        $node = $crawler->getNode(0);
        if (! $node instanceof \DOMNode || ! $node->ownerDocument instanceof \DOMDocument) {
            return null;
        }

        $xpath = new \DOMXPath($node->ownerDocument);
        $name = $this->commonTextValue($xpath, 'Наименование организации');
        if ($name === null) {
            return null;
        }

        $readDivField = static function (string $label) use ($xpath): ?string {
            $raw = $xpath->evaluate("string(//div[normalize-space(.)=\"{$label}\"]/following-sibling::div[1])");
            $val = is_string($raw) ? CardDomHelper::normalizeWhitespace($raw) : '';

            return $val !== '' ? $val : null;
        };

        $rawInn = $readDivField('ИНН');
        $rawKpp = $readDivField('КПП');
        $rawOgrn = $readDivField('ОГРН');
        $inn = self::isValidInn($rawInn) ? $rawInn : null;
        $kpp = self::isValidKpp($rawKpp) ? $rawKpp : null;
        $ogrn = $rawOgrn !== null && preg_match('/^(?:\d{13}|\d{15})$/D', $rawOgrn) === 1 ? $rawOgrn : null;

        $address = $this->commonTextValue($xpath, 'Место нахождения');
        $contactName = $this->commonTextValue($xpath, 'Контактное лицо');
        $email = $this->commonTextValue($xpath, 'Адрес электронной почты');
        $phone = $this->commonTextValue($xpath, 'Контактный телефон');
        $regionCode = self::regionCodeFromKpp($kpp) ?? self::regionCodeFromLabel($address);

        $organization = new OrganizationData(
            fullName: $name,
            inn: $inn,
            kpp: $kpp,
            ogrn: $ogrn,
            addressRaw: $address,
            phone: $phone,
            email: $email,
            regionCode: $regionCode,
        );

        return [
            'parties' => [
                new PartyData(role: ProcurementPartyRole::Placer, organization: $organization, contactPersonName: $contactName),
                new PartyData(role: ProcurementPartyRole::Customer, organization: $organization, contactPersonName: $contactName),
            ],
            'complete' => $inn !== null || $ogrn !== null,
        ];
    }

    private function commonTextValue(\DOMXPath $xpath, string $title): ?string
    {
        $nodes = $xpath->query('//div[@class="common-text__title"]');
        if ($nodes === false) {
            return null;
        }
        foreach ($nodes as $node) {
            if (! $node instanceof \DOMElement) {
                continue;
            }
            if ($this->normalize($node->textContent) !== $title) {
                continue;
            }
            $rawValue = $xpath->evaluate('string(./following-sibling::div[1])', $node);
            $value = is_string($rawValue) ? $this->normalize($rawValue) : '';
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function resolveRole(string $roleText): ?ProcurementPartyRole
    {
        if (isset(self::ROLE_MAP[$roleText])) {
            return self::ROLE_MAP[$roleText];
        }

        $lower = mb_strtolower($this->normalize($roleText));
        if (str_contains($lower, 'организатор совместн') || $lower === 'организатор торгов' || $lower === 'организатор закупки') {
            return ProcurementPartyRole::AuthorizedBody;
        }

        return null;
    }

    private function placementName(Crawler $crawler): ?string
    {
        return $this->definition($crawler, 'Организация, осуществляющая размещение')
            ?? CardDomHelper::readDefinitionValue(crawler: $crawler, term: 'Наименование заказчика')
            ?? CardDomHelper::readDefinitionValue(crawler: $crawler, term: 'Заказчик');
    }

    /** @return list<string> */
    private function customerCodes(Crawler $crawler): array
    {
        $codes = [];
        $crawler->filter('section.blockInfo__section')->each(function (Crawler $section) use (&$codes): void {
            $ikz = $this->definition($section, 'Идентификационный код закупки (ИКЗ)');

            if ($ikz === null) {
                return;
            }

            $this->requireComplete(preg_match('/^\d{36}$/D', $ikz) === 1);
            $code = substr($ikz, 2, 20);
            $this->requireComplete($code !== str_repeat('0', 20));
            $codes[] = $code;
        });

        return array_values(array_unique($codes));
    }

    private function definition(Crawler $crawler, string $title): ?string
    {
        $sections = $crawler->filter('section.blockInfo__section, p.blockInfo__section');

        // filter() searches descendants; include a section passed as the root itself.
        if ($crawler->count() === 1 && in_array($crawler->nodeName(), ['section', 'p'], true)) {
            $sections = $crawler;
        }

        $values = [];
        $sections->each(function (Crawler $section) use ($title, &$values): void {
            $label = $section->filter('.section__title');
            $value = $section->filter('.section__info');

            if ($label->count() === 1 && $this->normalize($label->text()) === $title && $value->count() === 1) {
                $values[] = $this->normalize($value->text());
            }
        });

        $unique = array_values(array_unique($values));

        return count($unique) === 1 && $unique[0] !== '' ? $unique[0] : null;
    }

    private function normalize(string $value): string
    {
        return CardDomHelper::normalizeWhitespace($value);
    }

    /** @phpstan-assert true $condition */
    private function requireComplete(bool $condition): void
    {
        if (! $condition) {
            throw new \UnexpectedValueException('Неполная или противоречивая проекция сторон common-info.');
        }
    }

    private function parseRow(Crawler $tr): ?PartyData
    {
        $cells = $tr->filter('td');

        if ($cells->count() < 5) {
            return null;
        }

        $roleText = trim($cells->eq(0)->text());
        $role = $this->resolveRole($roleText);

        if ($role === null) {
            CardDomHelper::logWarning('Неизвестная роль организации на вкладке common-info пропущена', ['role' => $roleText]);

            return null;
        }

        $name = $this->normalize($cells->eq(1)->text());
        $inn = CardDomHelper::extractInn($cells->eq(2)->text());
        $ogrn = $this->nullableCell($cells, 4);
        if ($name === '' || ($inn === null && $ogrn === null)) {
            return null;
        }

        return new PartyData(
            role: $role,
            organization: new OrganizationData(
                fullName: $name,
                inn: $inn,
                kpp: $this->nullableCell($cells, 3),
                ogrn: $ogrn,
            ),
            contactPersonName: $cells->count() > 5 ? $this->nullableCell($cells, 5) : null,
            contactPersonPosition: $cells->count() > 6 ? $this->nullableCell($cells, 6) : null,
        );
    }

    private function nullableCell(Crawler $cells, int $index): ?string
    {
        $value = trim($cells->eq($index)->text());

        return $value !== '' ? $value : null;
    }
}
