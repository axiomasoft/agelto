<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Enums\Platforms\Eis\EisProcedureType;
use App\Enums\Procurement\Platform\CardTab;
use App\Services\Procurement\Platform\Contracts\DocumentRefererResolver;

/** Pure adapter route catalog, shared by bootstrap and deterministic reference seeds. */
final readonly class EisCardCatalog implements DocumentRefererResolver
{
    public function routes(): EisCardRoutes
    {
        return new EisCardRoutes($this->cardUrlTemplates(), $this->procedureUrlTypes());
    }

    /** @return array<string, string> */
    public function procedureUrlTypes(): array
    {
        return [
            'Электронный аукцион' => 'ea20',
            'Электронный аукцион на проведение работ по строительству, реконструкции, кап. ремонту, '
            .'сносу объекта кап. строительства в соответствии с п. 8 ч. 1 ст. 33 Закона № 44-ФЗ' => 'ea20',
            'Запрос котировок в электронной форме' => 'zk20',
            'Запрос котировок в электронной форме на проведение работ по строительству, реконструкции, '
            .'кап. ремонту, сносу объекта кап. строительства в соответствии с п. 8 ч. 1 ст. 33 Закона '
            .'№ 44-ФЗ' => 'zk20',
            'Открытый конкурс в электронной форме' => 'ok20',
            'Открытый конкурс в электронной форме на проведение работ по строительству, реконструкции, '
            .'кап. ремонту, сносу объекта кап. строительства в соответствии с п. 8 ч. 1 ст. 33 Закона '
            .'№ 44-ФЗ' => 'ok20',
            'Закупка, осуществляемая в соответствии с частью 12 статьи 93 Закона № 44-ФЗ' => 'ezt20',
            'Электронный аукцион на оказание услуг или выполнение работ по капитальному ремонту общего '
            .'имущества в многоквартирном доме' => 'ea615',
            'Предварительный отбор квалифицированных подрядных организаций' => 'po615',
        ];
    }

    /**
     * Шаблоны URL детальной карточки по сегменту типа + вкладке — `{regNumber}` резолвит
     * `EisCardUrlBuilder::buildUrl()`. `supplier-results` у `ea615`/`po615` — явный маркер
     * `null`: вкладка не применима к обоим типам процедур и отвечает 404,
     * а не «справочник не заполнен» — `EisCardUrlBuilder` отличает эти два случая по
     * `array_key_exists`.
     *
     * @return array<string, array<string, ?string>>
     */
    public function cardUrlTemplates(): array
    {
        $tabs = [CardTab::CommonInfo->value, CardTab::Documents->value, CardTab::EventJournal->value, CardTab::SupplierResults->value];
        $withoutSupplierResults = [CardTab::CommonInfo->value, CardTab::Documents->value, CardTab::EventJournal->value];

        $templates = [];

        foreach (['ea20', 'zk20', 'ok20', 'ezt20'] as $type) {
            foreach ($tabs as $tab) {
                $templates[$type][$tab] = $this->cardUrl(type: $type, tab: $tab);
            }
        }

        foreach (['ea615', 'po615'] as $type) {
            foreach ($withoutSupplierResults as $tab) {
                $templates[$type][$tab] = $this->cardUrl(type: $type, tab: $tab);
            }

            $templates[$type][CardTab::SupplierResults->value] = null;
        }

        return $templates;
    }

    public function canonicalCardUrl(string $regNumber, ?string $procedureType = null, ?string $procedureTypeRaw = null, string $tab = CardTab::CommonInfo->value): string
    {
        $encoded = rawurlencode($regNumber);
        $procedureKey = null;
        if ($procedureTypeRaw !== null && $procedureTypeRaw !== '') {
            $procedureKey = $this->procedureUrlTypes()[$procedureTypeRaw] ?? null;
        }
        if ($procedureKey === null && $procedureType !== null && $procedureType !== '') {
            $procedureKey = match (EisProcedureType::tryFrom($procedureType)) {
                EisProcedureType::ElectronicAuction => 'ea20',
                EisProcedureType::OpenCompetition,
                EisProcedureType::LimitedParticipationCompetition,
                EisProcedureType::TwoStageCompetition => 'ok20',
                EisProcedureType::QuotationRequest,
                EisProcedureType::ProposalRequest => 'zk20',
                EisProcedureType::CapitalRepairAuction => 'ea615',
                EisProcedureType::Part12Article93Purchase => 'ezt20',
                EisProcedureType::PreliminarySelection => 'po615',
                default => null,
            };
        }

        $template = $procedureKey === null ? null : ($this->cardUrlTemplates()[$procedureKey][$tab] ?? null);
        if ($template !== null) {
            return str_replace('{regNumber}', $encoded, $template);
        }

        return 'https://zakupki.gov.ru/epz/order/extendedsearch/results.html?searchString='.$encoded;
    }

    public function defaultRefererUrl(): string
    {
        return 'https://zakupki.gov.ru/';
    }

    private function cardUrl(string $type, string $tab): string
    {
        return "https://zakupki.gov.ru/epz/order/notice/{$type}/view/{$tab}.html?regNumber={regNumber}";
    }
}
