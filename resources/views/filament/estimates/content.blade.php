@php
    use App\Enums\Procurement\Estimate\EstimateType;
    use App\Filament\Resources\Procurement\Estimates\EstimateResource;
    use App\Services\Procurement\Estimate\Presentation\EstimateNumber;
    use App\Services\Procurement\Estimate\Presentation\EstimateQuality;

    $sourceDownload = EstimateResource::sourceDownload($estimate);

    $estimate->loadMissing(['sections', 'items.resources', 'items.workType', 'totals']);
    $sectionsById = $estimate->sections->keyBy('id');
    $sections = $estimate->sections->sortBy('position')->groupBy('parent_id');
    $items = $estimate->items->sortBy('row_index')->groupBy('section_id');
    $hasBase = $estimate->items->contains(fn ($item) => $item->unit_price_base !== null || $item->total_price_base !== null);
    $hasIndex = $estimate->items->contains(fn ($item) => filled($item->index_code) || $item->index_value !== null);
    $hasEmptyColumns = ! $hasBase || ! $hasIndex;
    $columns = 6 + ($hasBase ? 2 : 0) + ($hasIndex ? 1 : 0);
    $allColumns = 9;
    $totalItems = $estimate->items->count();
    $problematicCount = 0;
    $missingNumbersCount = 0;
    $rawDataCount = 0;
    $problemSectionIds = [];
    foreach ($estimate->items as $itemCheck) {
        $isProblem = $itemCheck->quality !== null
            && (EstimateQuality::lines($itemCheck) !== [] || EstimateQuality::problemFieldMap($itemCheck) !== []);
        if ($isProblem) {
            $problematicCount++;
            $sid = $itemCheck->section_id;
            $guard = 0;
            while ($sid !== null && $guard < 20 && ! isset($problemSectionIds[$sid])) {
                $problemSectionIds[$sid] = true;
                $sid = $sectionsById->get($sid)?->parent_id;
                $guard++;
            }
        }
        if ($itemCheck->quantity === null || $itemCheck->quantity === '' || $itemCheck->total_price_curr === null || $itemCheck->total_price_curr === '') {
            $missingNumbersCount++;
        }
        if (EstimateQuality::hasRawDetails($itemCheck)) {
            $rawDataCount++;
        }
    }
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
<section class="estimate-sheet" x-data="{ closed: {}, mode: 'standard', showAllColumns: false }" aria-label="{{ $heading }}">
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
    @if ($totalItems > 0)
        <div class="estimate-toolbar" role="toolbar" aria-label="Режим отображения сметы">
            <div class="estimate-tabs" role="tablist" aria-label="Режим таблицы">
                <button type="button" class="estimate-tab" :class="{ 'is-active': mode === 'standard' }" :aria-selected="(mode === 'standard').toString()" @click="mode = 'standard'">Смета</button>
                <button type="button" class="estimate-tab" :class="{ 'is-active': mode === 'raw' }" :aria-selected="(mode === 'raw').toString()" @click="mode = 'raw'">С исходными значениями ({{ $rawDataCount }})</button>
                <button type="button" class="estimate-tab" :class="{ 'is-active': mode === 'issues' }" :aria-selected="(mode === 'issues').toString()" @click="mode = 'issues'">Только проблемы ({{ $problematicCount }})</button>
            </div>
            <div class="estimate-toolbar-meta">
                <span>Позиций: {{ $totalItems }}</span>
                @if ($problematicCount > 0)
                    <span class="estimate-pill-warn">Проблемных: {{ $problematicCount }}</span>
                @endif
                @if ($missingNumbersCount > 0)
                    <span>Без кол-ва/суммы: {{ $missingNumbersCount }}</span>
                @endif
                @if ($hasEmptyColumns)
                    <button type="button" class="estimate-toggle-cols" :class="{ 'is-active': showAllColumns }" :aria-pressed="showAllColumns.toString()" @click="showAllColumns = !showAllColumns">
                        <span x-text="showAllColumns ? 'Скрыть пустые колонки' : 'Показать все колонки'">Показать все колонки</span>
                    </button>
                @endif
            </div>
        </div>
    @endif
    <div class="estimate-scroll" role="region" aria-label="Таблица позиций сметы" tabindex="0">
        <table class="estimate-grid">
            <caption>Позиции сметы</caption>
            <thead>
                <tr>
                    <th scope="col" rowspan="2" class="estimate-no">№</th>
                    <th scope="col" rowspan="2" class="estimate-name">Наименование работ и затрат</th>
                    <th colspan="2">Объём работ</th>
                    @if ($hasBase || $hasEmptyColumns)
                        <th colspan="2" @if (! $hasBase) x-show="showAllColumns" x-cloak @endif>Базисная стоимость{{ $currency ? ', '.$currency : '' }}</th>
                    @endif
                    @if ($hasIndex || $hasEmptyColumns)
                        <th scope="col" rowspan="2" @if (! $hasIndex) x-show="showAllColumns" x-cloak @endif>Индекс</th>
                    @endif
                    <th colspan="2">{{ $hasBase ? 'Текущая стоимость' : 'Стоимость' }}{{ $currency ? ', '.$currency : '' }}</th>
                </tr>
                <tr>
                    <th scope="col">Ед. изм.</th><th scope="col">Количество</th>
                    @if ($hasBase || $hasEmptyColumns)
                        <th scope="col" @if (! $hasBase) x-show="showAllColumns" x-cloak @endif>Цена за ед.</th>
                        <th scope="col" @if (! $hasBase) x-show="showAllColumns" x-cloak @endif>Сумма</th>
                    @endif
                    <th scope="col">Цена за ед.</th><th scope="col">Сумма</th>
                </tr>
            </thead>
            @include('filament.estimates.section', ['parent' => '', 'ancestors' => []])
            @if ($estimate->items->isEmpty())
                <tbody><tr><td colspan="{{ $columns }}" @if ($hasEmptyColumns) :colspan="showAllColumns ? {{ $allColumns }} : {{ $columns }}" @endif>Позиции в этом варианте сметы отсутствуют.</td></tr></tbody>
            @elseif ($problematicCount === 0)
                <tbody x-show="mode === 'issues'" x-cloak><tr><td colspan="{{ $columns }}" @if ($hasEmptyColumns) :colspan="showAllColumns ? {{ $allColumns }} : {{ $columns }}" @endif>В этой смете проблемных позиций не найдено.</td></tr></tbody>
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
