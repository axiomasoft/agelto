@php
    use App\Enums\Procurement\Estimate\EstimateType;
    use App\Filament\Support\EstimateNumber;
    use App\Filament\Resources\Procurement\Estimates\EstimateResource;

    $sourceDownload = EstimateResource::sourceDownload($estimate);

    $estimate->loadMissing(['sections', 'items.resources', 'items.workType', 'totals']);
    $sections = $estimate->sections->sortBy('position')->groupBy('parent_id');
    $items = $estimate->items->sortBy('row_index')->groupBy('section_id');
    $hasBase = $estimate->items->contains(fn ($item) => $item->unit_price_base !== null || $item->total_price_base !== null);
    $hasIndex = $estimate->items->contains(fn ($item) => filled($item->index_code) || $item->index_value !== null);
    $columns = 6 + ($hasBase ? 2 : 0) + ($hasIndex ? 1 : 0);
    $currency = $estimate->currency === 'RUB' ? '₽' : $estimate->currency;
    $type = $estimate->passport?->get('type');
    $object = $estimate->passport?->get('object_name');
    $heading = filled($estimate->estimate_number) ? $estimate->title : 'Смета';
    $subtitle = is_string($object) && filled($object) ? $object : $estimate->source_sheet_name;
    $passport = array_filter([
        'Вид документа' => is_string($type) ? EstimateType::tryFrom($type)?->label() : null,
        'Программа' => $estimate->passport?->get('generator'),
        'Масштаб сумм в источнике, руб.' => $estimate->passport?->get('unit_scale_rub'),
        'Лист' => $estimate->source_sheet_name !== $subtitle ? $estimate->source_sheet_name : null,
        'Адрес' => $estimate->passport?->get('address'),
        'Дата документа' => $estimate->document_date?->format('d.m.Y'),
        'Метод расчёта' => $estimate->calc_method?->label(),
        'Нормативная база' => $estimate->regulatory_base,
        'Уровень цен' => $estimate->price_level,
        'Базовый год' => $estimate->base_year,
    ], static fn ($value) => is_scalar($value) && filled($value));
@endphp
<section class="estimate-sheet" x-data="{ closed: {} }" aria-label="{{ $heading }}">
    @include('filament.estimates.styles')
    <header class="estimate-masthead">
        <div>
            <h2>{{ $heading }}</h2>
            @if (filled($subtitle))<p>{{ $subtitle }}</p>@endif
        </div>
        @if ($estimate->total_amount !== null)
            <div class="estimate-grand-total"><span>Сметная стоимость</span><strong>{{ EstimateNumber::format($estimate->total_amount, 2) }} {{ $currency }}</strong></div>
        @endif
        <div class="estimate-downloads">
            <a href="{{ route('filament.admin.procurement.estimates.download', ['estimate' => $estimate->id]) }}" download title="Скачать этот вариант сметы в Excel">Скачать</a>
            @if ($sourceDownload !== null)
                <a href="{{ $sourceDownload['url'] }}" target="_blank" rel="noopener noreferrer" title="{{ $sourceDownload['filename'] }}">Скачать с площадки{{ $sourceDownload['archive'] ? ' (архив)' : '' }}</a>
            @endif
        </div>
    </header>
    @if ($passport !== [])
        <dl class="estimate-passport">
            @foreach ($passport as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
    @endif
    <div class="estimate-scroll" role="region" aria-label="Таблица позиций сметы" tabindex="0">
        <table class="estimate-grid">
            <caption>Позиции сметы</caption>
            <thead>
                <tr>
                    <th scope="col" rowspan="2" class="estimate-no">№</th>
                    <th scope="col" rowspan="2" class="estimate-name">Наименование работ и затрат</th>
                    <th colspan="2">Объём работ</th>
                    @if ($hasBase)<th colspan="2">Базисная стоимость{{ $currency ? ', '.$currency : '' }}</th>@endif
                    @if ($hasIndex)<th scope="col" rowspan="2">Индекс</th>@endif
                    <th colspan="2">{{ $hasBase ? 'Текущая стоимость' : 'Стоимость' }}{{ $currency ? ', '.$currency : '' }}</th>
                </tr>
                <tr>
                    <th scope="col">Ед. изм.</th><th scope="col">Количество</th>
                    @if ($hasBase)<th scope="col">Цена за ед.</th><th scope="col">Сумма</th>@endif
                    <th scope="col">Цена за ед.</th><th scope="col">Сумма</th>
                </tr>
            </thead>
            @include('filament.estimates.section', ['parent' => '', 'ancestors' => []])
            @if ($estimate->items->isEmpty())
                <tbody><tr><td colspan="{{ $columns }}">Позиции в этом варианте сметы отсутствуют.</td></tr></tbody>
            @endif
        </table>
    </div>
    @if ($estimate->totals->isNotEmpty())
        <footer class="estimate-totals">
            <h3>Итоги по документу</h3>
            @include('filament.estimates.totals', ['parent' => '', 'totals' => $estimate->totals->sortBy('position')->groupBy('parent_id')])
        </footer>
    @endif
</section>
