<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organization\Organizations\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class OrganizationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Реквизиты')->columnSpanFull()->columns(3)->schema([
                TextEntry::make('full_name')->label('Полное наименование')->columnSpanFull(),
                TextEntry::make('short_name')->label('Краткое наименование')->placeholder('—')->columnSpanFull(),
                TextEntry::make('inn')->label('ИНН')->placeholder('—'),
                TextEntry::make('kpp')->label('КПП')->placeholder('—'),
                TextEntry::make('ogrn')->label('ОГРН')->placeholder('—'),
                TextEntry::make('attributes_observed_at')->label('Актуальность сведений')
                    ->dateTime('d.m.Y H:i')->placeholder('—'),
            ]),
            Section::make('Контакты')->columnSpanFull()->columns(2)->schema([
                TextEntry::make('address_raw')->label('Адрес')->placeholder('—')->columnSpanFull(),
                TextEntry::make('region_code')->label('Код региона')->placeholder('—'),
                TextEntry::make('phone')->label('Телефон')->placeholder('—'),
                TextEntry::make('email')->label('Электронная почта')->placeholder('—'),
            ]),
        ]);
    }
}
