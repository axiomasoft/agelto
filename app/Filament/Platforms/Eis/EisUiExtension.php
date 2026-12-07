<?php

declare(strict_types=1);

namespace App\Filament\Platforms\Eis;

use App\Contracts\Procurement\Platform\PlatformUiExtension;
use App\Enums\Platforms\Eis\EisProcedureType;
use App\Models\Platforms\Eis\EisDetails;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

final readonly class EisUiExtension implements PlatformUiExtension
{
    public function profileFormSchema(): array
    {
        return [Fieldset::make('ЕИС')->schema(static function (Get $get): array {
            $id = $get('registry_id');
            $registry = is_numeric($id) ? Registry::query()->find((int) $id) : null;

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

    public function procurementInfolistSections(Procurement $procurement): array
    {
        $details = EisDetails::query()->find($procurement->id);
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
