<?php

declare(strict_types=1);

namespace App\Filament\Platforms\Eis;

use App\Contracts\Procurement\Platform\PlatformUiExtension;
use App\Contracts\Procurement\Platform\ResolvesExternalCardUrl;
use App\Contracts\Procurement\Platform\ResolvesProfileSearchUrl;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Enums\Platforms\Eis\EisProcedureType;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Procurement;
use App\Repositories\Platforms\Eis\EisCatalogRepository;
use App\Repositories\Procurement\Platform\Okpd2NodeReadRepository;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use InvalidArgumentException;

final readonly class EisUiExtension implements PlatformUiExtension, ResolvesExternalCardUrl, ResolvesProfileSearchUrl
{
    public function searchUrl(Crawler $profile): ?string
    {
        $filter = $profile->filter;
        $registry = $profile->registry;
        if (! $filter instanceof EisSearchFilter || ! $filter->hasScope() || $registry?->code !== 'fz44') {
            return null;
        }
        $ids = app(Okpd2NodeReadRepository::class)->externalIds($registry->platform_id, $filter->okpd2Codes);
        if (array_diff($filter->okpd2Codes, array_keys($ids)) !== []) {
            return null;
        }
        $listing = $filter->listingFilter(array_values($ids));
        $query = $listing->query() + [
            'fz44' => 'on', 'sortBy' => $listing->sortBy, 'sortDirection' => $listing->sortAscending ? 'true' : 'false',
            'priceFromGeneral' => $filter->priceFrom, 'priceToGeneral' => $filter->priceTo,
            'publishDateFrom' => $filter->publishedFrom?->format('d.m.Y'), 'publishDateTo' => $filter->publishedTo?->format('d.m.Y'),
        ];

        return 'https://zakupki.gov.ru/epz/order/extendedsearch/results.html?'.http_build_query($query);
    }

    public function profileFormSchema(): array
    {
        return [Fieldset::make('ЕИС')->schema(static function (Get $get): array {
            $id = $get('registry_id');
            $registry = is_numeric($id) ? app(EisCatalogRepository::class)->registry((int) $id) : null;

            return $registry === null ? [] : app(EisCrawlerPlatformForm::class)->components($registry);
        })];
    }

    public function procurementProcedureLabel(Procurement $procurement): ?string
    {
        return match (EisProcedureType::tryFrom($procurement->procedure_type ?? '')) {
            EisProcedureType::ElectronicAuction => 'Электронный аукцион',
            EisProcedureType::OpenCompetition => 'Открытый конкурс в электронной форме',
            EisProcedureType::LimitedParticipationCompetition => 'Конкурс с ограниченным участием',
            EisProcedureType::TwoStageCompetition => 'Двухэтапный конкурс',
            EisProcedureType::QuotationRequest => 'Запрос котировок',
            EisProcedureType::ProposalRequest => 'Запрос предложений',
            EisProcedureType::SingleSupplier => 'Закупка у единственного поставщика',
            EisProcedureType::Part12Article93Purchase => 'Закупка по ч. 12 ст. 93 закона № 44-ФЗ',
            EisProcedureType::CapitalRepairAuction => 'Электронный аукцион на капитальный ремонт',
            EisProcedureType::PreliminarySelection => 'Предварительный отбор подрядчиков',
            null => null,
        };
    }

    public function procurementExternalCardUrl(Procurement $procurement): ?string
    {
        $identity = $procurement->source_identity_value;
        if ($identity === '') {
            return null;
        }

        $settings = $procurement->registry?->settings;
        if (is_array($settings)) {
            $procedureKey = self::resolveProcedureKey($procurement, $settings);
            $cardTemplates = $settings['card_url_templates'] ?? null;
            $procedureTemplates = $procedureKey !== null && is_array($cardTemplates)
                ? ($cardTemplates[$procedureKey] ?? null)
                : null;
            $template = is_array($procedureTemplates) ? ($procedureTemplates['common-info'] ?? null) : null;

            if (is_string($template) && str_contains($template, '{regNumber}')) {
                $candidate = str_replace('{regNumber}', rawurlencode($identity), $template);

                try {
                    new SafeUrl($candidate);

                    return $candidate;
                } catch (InvalidArgumentException) {
                    return null;
                }
            }
        }

        return 'https://zakupki.gov.ru/epz/order/extendedsearch/results.html?searchString='.rawurlencode($identity);
    }

    /** @param array<string, mixed> $settings */
    private static function resolveProcedureKey(Procurement $record, array $settings): ?string
    {
        $urlTypes = $settings['procedure_url_types'] ?? null;
        if (is_array($urlTypes) && is_string($record->procedure_type_raw) && $record->procedure_type_raw !== '') {
            $mapped = $urlTypes[$record->procedure_type_raw] ?? null;
            if (is_string($mapped) && $mapped !== '') {
                return $mapped;
            }
        }

        return match (EisProcedureType::tryFrom($record->procedure_type ?? '')) {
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

    public function procurementInfolistSections(Procurement $procurement): array
    {
        $details = app(EisCatalogRepository::class)->details($procurement->id);
        $hasDetails = $details !== null && (
            filled($details->getAttribute('ikz'))
            || filled($details->getAttribute('etp_number'))
            || filled($details->getAttribute('registry_guid'))
        );

        return [Section::make('Номера в ЕИС и на площадке')->columns(2)->collapsible()->collapsed(! $hasDetails)->schema([
            TextEntry::make('eis.ikz')->label('Код закупки (ИКЗ)')->hintIcon('heroicon-m-information-circle', 'Идентификационный код закупки в Единой информационной системе')->state($details?->getAttribute('ikz'))->placeholder('—'),
            TextEntry::make('eis.etp_number')->label('Номер на электронной площадке')->state($details?->getAttribute('etp_number'))->placeholder('—'),
            TextEntry::make('eis.registry_guid')->label('Идентификатор записи в ЕИС')->columnSpanFull()->state($details?->getAttribute('registry_guid'))->placeholder('—'),
        ])];
    }
}
