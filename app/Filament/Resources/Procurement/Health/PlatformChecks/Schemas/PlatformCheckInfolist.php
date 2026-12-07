<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Health\PlatformChecks\Schemas;

use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Enums\Procurement\Health\PlatformCheckVerdict;
use App\Filament\Support\AdminPresentation;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PlatformCheckInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Результат проверки')->schema([
                TextEntry::make('platform.name')->label('Площадка'),
                TextEntry::make('check_kind')->label('Вид')->formatStateUsing(AdminPresentation::formatter(PlatformCheckKind::class))->badge(),
                TextEntry::make('verdict')->label('Результат')->formatStateUsing(AdminPresentation::formatter(PlatformCheckVerdict::class))->badge()
                    ->color(static fn (PlatformCheckVerdict $state): string => $state->color()),
                TextEntry::make('sample_size')->label('Проверено записей')->numeric(),
                TextEntry::make('requests_used')->label('Отправлено запросов')->numeric(),
                TextEntry::make('window_from')->label('Начало периода')->dateTime()->placeholder('—'),
                TextEntry::make('window_to')->label('Конец периода')->dateTime()->placeholder('—'),
                TextEntry::make('checked_at')->label('Проверено')->dateTime(),
            ])->columns(3),
            Section::make('Показатели проверки')->schema([
                KeyValueEntry::make('measured')->label('Показатели')->columnSpanFull(),
            ]),
            Section::make('Служебные сведения')->collapsible()->collapsed()->schema([
                TextEntry::make('message')->label('Сообщение')->columnSpanFull(),
                TextEntry::make('baseline_sha256')->label('SHA-256 эталона')->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }
}
