<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements\Schemas;

use App\Contracts\Procurement\Platform\PlatformUiExtension;
use App\Dto\Procurement\History\ProcurementDurations;
use App\Dto\Procurement\Intelligence\Package\PackageDocument;
use App\Dto\Procurement\Intelligence\Package\PackageDocumentStatus;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Intelligence\Package\PackageSnapshot;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateSummaryService;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentTableRepository;
use App\Repositories\Procurement\Intelligence\Package\PackageReadRepository;
use App\Services\Procurement\History\ProcurementTimelineBuilder;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Platform\PlatformUiResolver;
use Carbon\CarbonInterval;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
                            TextEntry::make('status')->label('Статус закупки')->badge()
                                ->formatStateUsing(AdminPresentation::formatter(ProcurementStatus::class))
                                ->color(AdminPresentation::colorFormatter(ProcurementStatus::class)),
                            TextEntry::make('initial_price')->label('Начальная цена')
                                ->money(fn (Procurement $record): ?string => $record->currency)->placeholder('—'),
                            TextEntry::make('published_at')->label('Опубликована')->date('d.m.Y'),
                            TextEntry::make('customer.full_name')
                                ->label('Заказчик')
                                ->state(function (Procurement $record): ?string {
                                    $customerName = $record->customer?->getAttribute('full_name');
                                    if (is_string($customerName) && $customerName !== '') {
                                        return $customerName;
                                    }

                                    $attributes = $record->getAttribute('attributes');
                                    $attrName = match (true) {
                                        $attributes instanceof Collection => $attributes->get('customer_name'),
                                        is_array($attributes) => $attributes['customer_name'] ?? null,
                                        default => null,
                                    };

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
                    Section::make('Сводка по сметам (425-ФЗ и дедупликация)')
                        ->columns(3)
                        ->columnSpanFull()
                        ->visible(fn (): bool => self::canViewEstimates())
                        ->schema([
                            TextEntry::make('estimates_canonical_total')
                                ->label('Итого по сметам')
                                ->state(function (Procurement $record): ?string {
                                    $summary = self::estimateSummary($record);
                                    $totals = $summary['canonical_totals_by_currency'];
                                    $incomplete = $summary['incomplete_currencies'];
                                    if ($totals === [] && $incomplete === []) {
                                        return null;
                                    }
                                    $incompleteSet = array_flip($incomplete);
                                    $parts = [];
                                    foreach ($totals as $currency => $amount) {
                                        $formatted = ProcurementEstimateSummaryService::formatMoney($amount, $currency);
                                        if ($formatted !== null) {
                                            $parts[] = isset($incompleteSet[$currency]) ? $formatted.' (неполный)' : $formatted;
                                        }
                                    }
                                    foreach ($incomplete as $currency) {
                                        if (! isset($totals[$currency])) {
                                            $currencyLabel = $currency === ProcurementEstimateSummaryService::UNKNOWN_CURRENCY
                                                ? '(валюта не указана)'
                                                : $currency;
                                            $parts[] = $currencyLabel.': неполный (сумма неизвестна)';
                                        }
                                    }

                                    return $parts === [] ? null : implode(' · ', $parts);
                                })
                                ->placeholder('—')
                                ->helperText('Только основные недедуплицированные сметы (без ВОР и КС-3), по валютам'),
                            TextEntry::make('estimates_nmck_variance')
                                ->label('Отклонение от НМЦК ЕИС')
                                ->badge()
                                ->state(function (Procurement $record): ?string {
                                    $summary = self::estimateSummary($record);
                                    $varianceAmount = $summary['variance_amount'];
                                    $variancePercent = $summary['variance_percent'];
                                    if ($varianceAmount === null || $variancePercent === null || ! is_numeric($varianceAmount)) {
                                        return null;
                                    }
                                    $sign = bccomp($varianceAmount, '0.00', 2) > 0 ? '+' : '';
                                    $amountLabel = ProcurementEstimateSummaryService::formatMoney(
                                        $varianceAmount,
                                        $summary['currency'],
                                    );

                                    return sprintf('%s%s (%s%s%%)', $sign, $amountLabel ?? $varianceAmount, $sign, $variancePercent);
                                })
                                ->color(function (Procurement $record): string {
                                    $variance = self::estimateSummary($record)['variance_amount'];
                                    if ($variance === null || ! is_numeric($variance)) {
                                        return 'gray';
                                    }
                                    $cmp = bccomp($variance, '0.00', 2);

                                    return $cmp > 0 ? 'danger' : ($cmp < 0 ? 'success' : 'gray');
                                })
                                ->helperText(function (Procurement $record): ?string {
                                    $summary = self::estimateSummary($record);
                                    if (in_array($summary['currency'], $summary['incomplete_currencies'], true)) {
                                        return 'Отклонение скрыто: итого по валюте '.$summary['currency'].' неполное (есть сметы без суммы)';
                                    }

                                    return count($summary['canonical_totals_by_currency']) > 1
                                        ? 'Сравнение только по сопоставимой валюте НМЦК ('.$summary['currency'].')'
                                        : null;
                                })
                                ->placeholder('—'),
                            TextEntry::make('estimates_discrepancy_count')
                                ->label('Расхождения арифметики')
                                ->badge()
                                ->state(fn (Procurement $record): int => self::estimateSummary($record)['discrepancy_flagged_count'])
                                ->color(fn (Procurement $record): string => self::estimateSummary($record)['discrepancy_flagged_count'] > 0 ? 'danger' : 'success'),
                            TextEntry::make('estimates_tax_regimes')
                                ->label('Налоговые режимы (425-ФЗ)')
                                ->badge()
                                ->state(fn (Procurement $record): array => array_map(
                                    static fn (TaxRegime $regime): string => AdminPresentation::label(TaxRegime::class, $regime),
                                    self::estimateSummary($record)['tax_regimes'],
                                ))
                                ->placeholder('—'),
                            TextEntry::make('estimates_scope_counts')
                                ->label('Состав агрегата смет')
                                ->state(function (Procurement $record): string {
                                    $s = self::estimateSummary($record);

                                    return sprintf(
                                        'Учтено: %d · Исключено дублей: %d · ВОР: %d · КС-3: %d',
                                        $s['included_count'],
                                        $s['excluded_duplicate_count'],
                                        $s['excluded_vor_count'],
                                        $s['excluded_ks3_count'],
                                    );
                                }),
                            TextEntry::make('documents_track_dedup')
                                ->label('Треки и дедупликация документов')
                                ->badge()
                                ->state(function (Procurement $record): array {
                                    $s = self::estimateSummary($record);
                                    $badges = [];
                                    foreach ($s['track_counts'] as $track => $count) {
                                        $badges[] = AdminPresentation::analysisTrackLabel($track).': '.$count;
                                    }
                                    if ($s['dedup_documents_count'] > 0) {
                                        $badges[] = 'Дедуп документов: '.$s['dedup_documents_count'];
                                    }
                                    if ($s['prepare_reused_documents_count'] > 0) {
                                        $badges[] = 'Reuse подготовки: '.$s['prepare_reused_documents_count'];
                                    }
                                    if ($s['analysis_reused_documents_count'] > 0) {
                                        $badges[] = 'Reuse анализа: '.$s['analysis_reused_documents_count'];
                                    }

                                    return $badges;
                                })
                                ->placeholder('—'),
                        ]),
                    self::packageSection(),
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
                            RepeatableEntry::make('analyzed_source_documents')
                                ->label('Анализированные документы (скачать)')
                                ->state(fn (Procurement $record): array => self::analyzedDownloadEntries($record))
                                ->visible(fn (Procurement $record): bool => self::analyzedDownloadEntries($record) !== [])
                                ->columnSpanFull()
                                ->columns(2)
                                ->schema([
                                    TextEntry::make('title')
                                        ->label('Файл / архив'),
                                    TextEntry::make('download_url')
                                        ->label('Скачивание')
                                        ->color('primary')
                                        ->formatStateUsing(fn (string $state): string => str_starts_with($state, 'http') ? 'Скачать с площадки' : 'Скачать файл')
                                        ->url(fn (string $state): string => $state)
                                        ->openUrlInNewTab(fn (string $state): bool => str_starts_with($state, 'http')),
                                ]),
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
                                ->state(fn (Procurement $record): ?string => self::durations($record)->terminalStatus?->label())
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

    /**
     * @return array{
     *     canonical_total: ?string,
     *     canonical_totals_by_currency: array<string, string>,
     *     incomplete_currencies: list<string>,
     *     comparable_currency_total: ?string,
     *     currency: string,
     *     initial_price: ?string,
     *     variance_amount: ?string,
     *     variance_percent: ?string,
     *     included_count: int,
     *     excluded_duplicate_count: int,
     *     excluded_vor_count: int,
     *     excluded_ks3_count: int,
     *     discrepancy_flagged_count: int,
     *     tax_regimes: list<TaxRegime>,
     *     track_counts: array<string, int>,
     *     dedup_documents_count: int,
     *     reused_documents_count: int,
     *     prepare_reused_documents_count: int,
     *     analysis_reused_documents_count: int,
     *     estimates: list<array{
     *         id: int,
     *         title: string,
     *         estimate_number: ?string,
     *         document_title: ?string,
     *         total_amount: ?string,
     *         currency: string,
     *         validation_status: string,
     *         tax_regime: ?string,
     *         included_in_total: bool,
     *         exclusion_reason: ?string,
     *     }>,
     * }
     */
    private static function estimateSummary(Procurement $record): array
    {
        /** @var WeakMap<Procurement, array{
         *     canonical_total: ?string,
         *     canonical_totals_by_currency: array<string, string>,
         *     incomplete_currencies: list<string>,
         *     comparable_currency_total: ?string,
         *     currency: string,
         *     initial_price: ?string,
         *     variance_amount: ?string,
         *     variance_percent: ?string,
         *     included_count: int,
         *     excluded_duplicate_count: int,
         *     excluded_vor_count: int,
         *     excluded_ks3_count: int,
         *     discrepancy_flagged_count: int,
         *     tax_regimes: list<TaxRegime>,
         *     track_counts: array<string, int>,
         *     dedup_documents_count: int,
         *     reused_documents_count: int,
         *     prepare_reused_documents_count: int,
         *     analysis_reused_documents_count: int,
         *     estimates: list<array{
         *         id: int,
         *         title: string,
         *         estimate_number: ?string,
         *         document_title: ?string,
         *         total_amount: ?string,
         *         currency: string,
         *         validation_status: string,
         *         tax_regime: ?string,
         *         included_in_total: bool,
         *         exclusion_reason: ?string,
         *     }>,
         * }> $summaries */
        static $summaries = new WeakMap;

        return $summaries[$record] ??= app(ProcurementEstimateSummaryService::class)->summarize($record);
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

    /**
     * @return list<array{title: string, download_url: string}>
     */
    private static function analyzedDownloadEntries(Procurement $record): array
    {
        /** @var WeakMap<Procurement, list<array{title: string, download_url: string}>> $cache */
        static $cache = new WeakMap;

        if (isset($cache[$record])) {
            return $cache[$record];
        }

        if (! self::canViewDocuments()) {
            return $cache[$record] = [];
        }

        $documents = app(DocumentTableRepository::class)->withAnalysisEvidence(DocumentResource::ownerVisibilityQuery(), $record->id);

        $grouped = [];
        foreach ($documents as $document) {
            $sourceTarget = DocumentResource::sourceDownloadTarget($document);
            $downloadDocument = $sourceTarget ?? $document;
            $downloadUrl = DocumentResource::bestDownloadUrl($downloadDocument);

            if ($downloadUrl === null) {
                continue;
            }

            $key = $downloadDocument->id;
            if (isset($grouped[$key])) {
                $grouped[$key]['count']++;

                continue;
            }

            $isExternal = DocumentResource::sourceDownloadUrl($downloadDocument) !== null;
            $isArchive = $sourceTarget !== null && $sourceTarget->id !== $document->id;

            $grouped[$key] = [
                'document' => $downloadDocument,
                'is_external' => $isExternal,
                'is_archive' => $isArchive,
                'download_url' => $downloadUrl,
                'count' => 1,
            ];
        }

        $entries = [];
        foreach ($grouped as $item) {
            /** @var Document $doc */
            $doc = $item['document'];
            $title = $doc->title ?: ('Документ #'.$doc->id);
            if ($item['is_archive']) {
                $title .= $item['count'] > 1
                    ? ' (архив, файлов: '.$item['count'].')'
                    : ' (архив)';
            }

            $entries[] = [
                'title' => $title,
                'download_url' => $item['download_url'],
            ];
        }

        return $cache[$record] = $entries;
    }

    private static function packageSection(): Section
    {
        return Section::make('Что разобрано')
            ->description('Предварительно по составу пакета документов (только просмотр, без загрузки и запуска анализа).')
            ->columns(3)
            ->columnSpanFull()
            ->visible(fn (Procurement $record, mixed $livewire): bool => $record->exists
                && $record->id !== null
                && self::canViewDocuments()
                && self::packageSnapshot($record, $livewire) !== null)
            ->headerActions([
                Action::make('packagePrevPage')
                    ->label('Предыдущие 20')
                    ->icon(Heroicon::OutlinedChevronLeft)
                    ->color('gray')
                    ->authorize(fn (Procurement $record): bool => ProcurementResource::canView($record) && self::canViewDocuments())
                    ->visible(fn (Procurement $record, mixed $livewire): bool => $livewire instanceof ViewProcurement && $livewire->packageOffset > 0)
                    ->action(function (Procurement $record, mixed $livewire): void {
                        abort_unless(ProcurementResource::canView($record) && self::canViewDocuments(), 403);
                        if ($livewire instanceof ViewProcurement) {
                            $livewire->previousPackagePage();
                        }
                    }),
                Action::make('packageNextPage')
                    ->label('Следующие 20')
                    ->icon(Heroicon::OutlinedChevronRight)
                    ->color('gray')
                    ->authorize(fn (Procurement $record): bool => ProcurementResource::canView($record) && self::canViewDocuments())
                    ->visible(function (Procurement $record, mixed $livewire): bool {
                        if (! $livewire instanceof ViewProcurement) {
                            return false;
                        }
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot === null) {
                            return false;
                        }

                        return ($livewire->packageOffset + ViewProcurement::PACKAGE_PAGE_SIZE) < count($snapshot->documents);
                    })
                    ->action(function (Procurement $record, mixed $livewire): void {
                        abort_unless(ProcurementResource::canView($record) && self::canViewDocuments(), 403);
                        if ($livewire instanceof ViewProcurement) {
                            $livewire->nextPackagePage();
                        }
                    }),
            ])
            ->schema([
                TextEntry::make('package_observed_at')
                    ->label('Дата наблюдения')
                    ->state(function (Procurement $record, mixed $livewire): ?string {
                        $snapshot = self::packageSnapshot($record, $livewire);

                        return $snapshot?->observedAt->format('d.m.Y H:i').($snapshot !== null ? ' UTC' : '');
                    })
                    ->helperText(function (Procurement $record, mixed $livewire): ?string {
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot === null) {
                            return null;
                        }
                        if ($livewire instanceof ViewProcurement && $livewire->packageHeadChanged) {
                            return 'Состав пакета изменился — показан обновлённый срез с первой страницы.';
                        }
                        if ($snapshot->isStale()) {
                            return 'Состав пакета изменился во время чтения — показан последний согласованный срез.';
                        }

                        return null;
                    })
                    ->placeholder('—'),
                TextEntry::make('package_zero_silent_loss')
                    ->label('Раскладка документов (Zero Silent Loss)')
                    ->badge()
                    ->state(function (Procurement $record, mixed $livewire): string {
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot === null) {
                            return '—';
                        }
                        $c = $snapshot->counts;

                        return sprintf(
                            'Всего: %d · Разобрано: %d · Осознанный отсев: %d · В очереди: %d · Сбой инструмента: %d · Источник недоступен: %d',
                            $c->totalDocs,
                            $c->analyzed,
                            $c->classifiedSkip,
                            $c->pending,
                            $c->toolFailure,
                            $c->sourceUnavailable,
                        );
                    })
                    ->color(function (Procurement $record, mixed $livewire): string {
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot === null) {
                            return 'gray';
                        }
                        if ($snapshot->counts->toolFailure > 0) {
                            return 'danger';
                        }
                        if ($snapshot->counts->sourceUnavailable > 0) {
                            return 'warning';
                        }

                        return $snapshot->counts->totalDocs === 0 ? 'gray' : 'success';
                    })
                    ->helperText(function (Procurement $record, mixed $livewire): ?string {
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot !== null && $snapshot->counts->toolFailure > 0) {
                            return sprintf('Внимание: обнаружен сбой инструмента (%d док.) — требуется проверка, чтобы документы не терялись молча.', $snapshot->counts->toolFailure);
                        }

                        return null;
                    })
                    ->columnSpan(2),
                TextEntry::make('package_coverage_counts')
                    ->label('Версии, скрининг и сметы')
                    ->state(function (Procurement $record, mixed $livewire): string {
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot === null) {
                            return '—';
                        }
                        $c = $snapshot->counts;
                        $parts = [
                            sprintf('С версиями: %d', $c->withVersion),
                        ];
                        if ($snapshot->capabilities->canReadAnalyses) {
                            $parts[] = sprintf('Со скринингом: %d (ТЗ: %d)', $c->withScreening, $c->withTechSpecScreening);
                        }
                        if ($snapshot->capabilities->canReadEstimates) {
                            $parts[] = sprintf('Со сметой: %d', $c->withPrimaryEstimate);
                        }

                        return implode(' · ', $parts);
                    })
                    ->columnSpan(2),
                TextEntry::make('package_page_range')
                    ->label('Показано строк')
                    ->state(function (Procurement $record, mixed $livewire): string {
                        $snapshot = self::packageSnapshot($record, $livewire);
                        if ($snapshot === null || $snapshot->documents === []) {
                            return 'Документы не найдены';
                        }
                        $total = count($snapshot->documents);
                        $offset = $livewire instanceof ViewProcurement ? max(0, min($livewire->packageOffset, $total - 1)) : 0;
                        $end = min($offset + ViewProcurement::PACKAGE_PAGE_SIZE, $total);

                        return sprintf('%d–%d из %d', $offset + 1, $end, $total);
                    }),
                RepeatableEntry::make('package_documents')
                    ->label('Состав пакета')
                    ->state(fn (Procurement $record, mixed $livewire): array => self::packageDocumentRows($record, $livewire))
                    ->visible(fn (Procurement $record, mixed $livewire): bool => self::packageDocumentRows($record, $livewire) !== [])
                    ->columnSpanFull()
                    ->columns(5)
                    ->schema([
                        TextEntry::make('title')
                            ->label('Документ')
                            ->color(fn (Get $get): ?string => is_string($get('document_url')) ? 'primary' : null)
                            ->url(fn (Get $get): ?string => is_string($get('document_url')) ? $get('document_url') : null),
                        TextEntry::make('status_label')
                            ->label('Статус')
                            ->badge()
                            ->color(fn (Get $get): string => is_string($get('status_color')) ? $get('status_color') : 'gray'),
                        TextEntry::make('reason')
                            ->label('Причина')
                            ->placeholder('—'),
                        TextEntry::make('screening_note')
                            ->label('Скрининг')
                            ->limit(240)
                            ->placeholder('—'),
                        TextEntry::make('analysis_link_label')
                            ->label('Анализ')
                            ->color('primary')
                            ->placeholder('—')
                            ->url(fn (Get $get): ?string => is_string($get('analysis_url')) ? $get('analysis_url') : null),
                    ]),
            ]);
    }

    private static function packageSnapshot(Procurement $record, mixed $livewire = null): ?PackageSnapshot
    {
        if (! $record->exists || $record->id === null) {
            return null;
        }

        if ($livewire instanceof ViewProcurement) {
            return $livewire->packageSnapshot();
        }

        /** @var WeakMap<Procurement, ?PackageSnapshot> $cache */
        static $cache = new WeakMap;

        if ($cache->offsetExists($record)) {
            return $cache[$record];
        }

        if (! ProcurementResource::canView($record) || ! self::canViewDocuments()) {
            return $cache[$record] = null;
        }

        $scope = new PackageReadScope(
            procurements: ProcurementResource::ownerVisibilityQuery(),
            documents: DocumentResource::ownerVisibilityQuery(),
            analyses: self::canViewAnalyses() ? AnalysisResource::ownerVisibilityQuery() : null,
            estimates: self::canViewEstimates() ? EstimateResource::ownerVisibilityQuery() : null,
        );

        try {
            return $cache[$record] = app(PackageReadRepository::class)
                ->forProcurement($scope, (int) $record->getKey());
        } catch (AuthorizationException) {
            return $cache[$record] = null;
        }
    }

    /**
     * @return list<array{
     *     title: string,
     *     document_url: ?string,
     *     status_label: string,
     *     status_color: string,
     *     reason: ?string,
     *     screening_note: ?string,
     *     analysis_link_label: ?string,
     *     analysis_url: ?string,
     * }>
     */
    private static function packageDocumentRows(Procurement $record, mixed $livewire = null): array
    {
        $snapshot = self::packageSnapshot($record, $livewire);
        if ($snapshot === null || $snapshot->documents === []) {
            return [];
        }

        $total = count($snapshot->documents);
        $offset = $livewire instanceof ViewProcurement ? max(0, min($livewire->packageOffset, $total - 1)) : 0;
        $slice = array_slice($snapshot->documents, $offset, ViewProcurement::PACKAGE_PAGE_SIZE);

        $canViewDocuments = self::canViewDocuments();
        $canViewAnalyses = $snapshot->capabilities->canReadAnalyses && self::canViewAnalyses();

        $rows = [];
        foreach ($slice as $doc) {
            $analysisId = $doc->acceptedId ?? $doc->screeningId;
            $analysisUrl = ($canViewAnalyses && $analysisId !== null)
                ? AnalysisResource::getUrl('view', ['record' => $analysisId])
                : null;

            $rows[] = [
                'title' => $doc->title,
                'document_url' => $canViewDocuments
                    ? DocumentResource::getUrl('view', ['record' => $doc->documentId])
                    : null,
                'status_label' => $doc->status->label(),
                'status_color' => self::packageStatusColor($doc->status),
                'reason' => $doc->reason,
                'screening_note' => self::packageScreeningNote($doc, $canViewAnalyses),
                'analysis_link_label' => $analysisUrl !== null ? 'Открыть анализ #'.$analysisId : null,
                'analysis_url' => $analysisUrl,
            ];
        }

        return $rows;
    }

    private static function packageStatusColor(PackageDocumentStatus $status): string
    {
        return match ($status) {
            PackageDocumentStatus::Analyzed => 'success',
            PackageDocumentStatus::ClassifiedSkip => 'gray',
            PackageDocumentStatus::Pending => 'info',
            PackageDocumentStatus::ToolFailure => 'danger',
            PackageDocumentStatus::SourceUnavailable => 'warning',
        };
    }

    private static function packageScreeningNote(PackageDocument $doc, bool $canViewAnalyses): ?string
    {
        if (! $canViewAnalyses || $doc->screeningId === null) {
            return null;
        }

        if (! $doc->screeningResultReadable) {
            return 'Результат сохранён в неподдерживаемом или повреждённом формате.';
        }

        $parts = [];
        if ($doc->screeningPreliminary) {
            $parts[] = 'предварительно по скринингу';
        }
        if ($doc->screeningDocumentType !== null) {
            $parts[] = $doc->screeningDocumentType->label();
        }
        if (is_string($doc->screeningSummary) && trim($doc->screeningSummary) !== '') {
            $parts[] = trim($doc->screeningSummary);
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private static function canViewDocuments(): bool
    {
        return DocumentResource::canViewAny() && DocumentResource::getAuthorizationResponse('view')->allowed();
    }

    private static function canViewAnalyses(): bool
    {
        return AnalysisResource::canViewAny() && AnalysisResource::getAuthorizationResponse('view')->allowed();
    }

    private static function canViewEstimates(): bool
    {
        return EstimateResource::canViewAny() && EstimateResource::getAuthorizationResponse('view')->allowed();
    }
}
