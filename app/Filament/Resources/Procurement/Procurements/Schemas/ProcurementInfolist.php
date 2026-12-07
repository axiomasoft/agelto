<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Schemas;

use App\Contracts\Procurement\Platform\PlatformUiExtension;
use App\Dto\Procurement\History\ProcurementDurations;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Procurement;
use App\Services\Procurement\History\ProcurementTimelineBuilder;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Platform\PlatformUiResolver;
use Carbon\CarbonInterval;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use WeakMap;

class ProcurementInfolist
{
    private static function platformUi(Procurement $record): ?PlatformUiExtension
    {
        $code = $record->registry?->platform?->getAttribute('code');
        if (! is_string($code)) {
            return null;
        }
        $registry = app(PlatformRegistry::class);
        foreach ($registry->all() as $definition) {
            if ($definition->code->value === $code) {
                return app(PlatformUiResolver::class)->resolve($definition->code);
            }
        }

        return null;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components(function (Procurement $record): array {
                $platformUi = self::platformUi($record);

                return [
                    Section::make('Основные сведения')
                        ->columns(3)
                        ->columnSpanFull()
                        ->schema([
                            TextEntry::make('status')->label('Статус закупки')->badge(),
                            TextEntry::make('initial_price')->label('Начальная цена')
                                ->money(fn (Procurement $record): ?string => $record->currency)->placeholder('—'),
                            TextEntry::make('published_at')->label('Опубликована')->date('d.m.Y'),
                            TextEntry::make('customer.full_name')
                                ->label('Заказчик')
                                ->state(function (Procurement $record): ?string {
                                    $customerName = $record->customer?->full_name;
                                    if (is_string($customerName) && $customerName !== '') {
                                        return $customerName;
                                    }

                                    $attrName = $record->attributes?->get('customer_name');

                                    return is_string($attrName) && $attrName !== '' ? $attrName : null;
                                })
                                ->placeholder('—'),
                            TextEntry::make('procedure_type')->label('Способ закупки')
                                ->state(fn (Procurement $record): ?string => $platformUi?->procurementProcedureLabel($record)
                                    ?? ($record->procedure_type_raw ?: $record->procedure_type))
                                ->tooltip(fn (Procurement $record, ?string $state): ?string => $state === $record->procedure_type_raw
                                    ? null
                                    : $record->procedure_type_raw)
                                ->placeholder('—'),
                            TextEntry::make('region_code')->label('Код региона')->placeholder('—'),
                            TextEntry::make('advance_percent')->label('Аванс, %')->numeric()->placeholder('—'),
                            TextEntry::make('okved_code')->label('Основной код ОКВЭД')->placeholder('—'),
                            TextEntry::make('okved_additional')->label('Дополнительные коды ОКВЭД')->placeholder('—'),
                        ]),
                    Section::make('Сроки закупки')
                        ->columns(3)
                        ->columnSpanFull()
                        ->schema([
                            TextEntry::make('bidding_starts_at')->label('Начало подачи заявок')->dateTime()->placeholder('—'),
                            TextEntry::make('bidding_ends_at')->label('Окончание подачи заявок')->dateTime()->placeholder('—'),
                            TextEntry::make('summary_at')->label('Подведение итогов')->dateTime()->placeholder('—'),
                        ]),
                    Section::make('Карточка на площадке')
                        ->columns(3)
                        ->columnSpanFull()
                        ->headerActions([
                            Action::make('openOnPlatform')
                                ->label('Открыть на площадке')
                                ->icon(Heroicon::ArrowTopRightOnSquare)
                                ->link()
                                ->url(fn (Procurement $record): ?string => ProcurementResource::externalCardUrl($record))
                                ->openUrlInNewTab()
                                ->visible(fn (Procurement $record): bool => ProcurementResource::externalCardUrl($record) !== null),
                        ])
                        ->schema([
                            TextEntry::make('registry.name')->label('Реестр площадки'),
                            TextEntry::make('source_identity_value')->label('Номер закупки в реестре')->copyable(),
                            TextEntry::make('source_stage')->label('Статус на площадке')->placeholder('—'),
                            TextEntry::make('detail_url')
                                ->label('Ссылка на карточку')
                                ->state(fn (Procurement $record): ?string => ProcurementResource::externalCardUrl($record))
                                ->url(fn (Procurement $record): ?string => ProcurementResource::externalCardUrl($record))
                                ->openUrlInNewTab()
                                ->color('primary')
                                ->limit(90)
                                ->tooltip(fn (?string $state): ?string => $state)
                                ->copyable()
                                ->placeholder('—')
                                ->columnSpanFull(),
                            TextEntry::make('source_updated_at')->label('Обновлена на площадке')->dateTime()->placeholder('—'),
                            TextEntry::make('detail_fetched_at')->label('Карточка получена')->dateTime()->placeholder('—'),
                            TextEntry::make('detail_work_state')->label('Получение карточки')->badge()
                                ->formatStateUsing(fn (string $state): string => AdminPresentation::label(WorkState::class, $state))
                                ->color(fn (?string $state): string => AdminPresentation::color(WorkState::class, $state))
                                ->placeholder('Не запланировано'),
                            TextEntry::make('detail_work_due_at')->label('Следующая попытка')->dateTime()->placeholder('—')
                                ->visible(fn (Procurement $record): bool => filled($record->getAttribute('detail_work_due_at'))),
                            TextEntry::make('detail_work_reason_code')->label('Причина ожидания или ошибки')
                                ->formatStateUsing(fn (string $state): string => AdminPresentation::workReason($state))
                                ->tooltip(fn (?string $state): ?string => $state)->placeholder('—')
                                ->visible(fn (Procurement $record): bool => filled($record->getAttribute('detail_work_reason_code'))),
                        ]),
                    ...($platformUi?->procurementInfolistSections($record) ?? []),
                    Section::make('История статусов')
                        ->columns(3)
                        ->columnSpanFull()
                        ->collapsible()
                        ->schema([
                            TextEntry::make('history.discovered_at')
                                ->label('Закупка найдена')
                                ->state(fn (Procurement $record): ?string => self::durations($record)->discoveredAt?->format('d.m.Y H:i'))
                                ->placeholder('—'),
                            TextEntry::make('history.terminal_status')
                                ->label('Итог закупки')
                                ->hintIcon('heroicon-m-information-circle', 'Статус, в котором закупка завершилась, была отменена или признана несостоявшейся')
                                ->state(fn (Procurement $record): ?string => self::durations($record)->terminalStatus?->getLabel())
                                ->placeholder('Итог пока неизвестен'),
                            TextEntry::make('history.total_duration')
                                ->label('Наблюдаемая длительность')
                                ->hintIcon('heroicon-m-information-circle', 'Время от первого наблюдения до зафиксированного итога')
                                ->state(fn (Procurement $record): string => self::durationLabel(self::durations($record)->totalDuration)),
                            TextEntry::make('history.by_status')
                                ->label('Время в каждом статусе')
                                ->state(fn (Procurement $record): array => collect(self::durations($record)->byStatus)
                                    ->map(fn (int $seconds, string $status): string => AdminPresentation::label(ProcurementStatus::class, $status)
                                        .' · '.self::durationLabel($seconds))
                                    ->values()
                                    ->all())
                                ->listWithLineBreaks()
                                ->columnSpanFull()
                                ->placeholder('—'),
                        ]),
                    Section::make('Служебные сведения')
                        ->columns(3)
                        ->columnSpanFull()
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            TextEntry::make('uuid')->label('Внутренний идентификатор')->copyable(),
                            TextEntry::make('revision_count')->label('Количество редакций')->numeric(),
                            TextEntry::make('current_revision_detected_at')->label('Когда найдена последняя редакция')->dateTime()->placeholder('—'),
                            TextEntry::make('last_seen_at')->label('Последнее наблюдение')->dateTime()->placeholder('—'),
                            TextEntry::make('ignored_at')->label('Исключена из обработки')->dateTime()->placeholder('—'),
                            TextEntry::make('ignore_reason')->label('Причина исключения')->placeholder('—'),
                        ]),
                ];
            });
    }

    private static function durations(Procurement $record): ProcurementDurations
    {
        /** @var WeakMap<Procurement, ProcurementDurations> $durations */
        static $durations = new WeakMap;

        return $durations[$record] ??= app(ProcurementTimelineBuilder::class)
            ->build(procurement: $record, from: Carbon::parse(self::rawDateTime($record, 'first_seen_at')), until: now())
            ->durations;
    }

    private static function rawDateTime(Procurement $record, string $attribute): \DateTimeInterface|float|int|string|null
    {
        $value = $record->getRawOriginal($attribute);

        return is_string($value) || is_int($value) || is_float($value) || $value instanceof \DateTimeInterface
            ? $value
            : null;
    }

    private static function durationLabel(?int $seconds): string
    {
        return $seconds === null ? 'идёт' : CarbonInterval::seconds($seconds)->cascade()->forHumans();
    }
}
