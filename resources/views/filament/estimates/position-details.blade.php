@php
    use App\Services\Procurement\Estimate\Presentation\EstimateNumber;
@endphp
@if ($notes !== [])
    <ul class="estimate-notes">@foreach ($notes as $note)<li>{{ $note }}</li>@endforeach</ul>
@endif
@if ($problemFieldLabels !== [])
    <p class="estimate-field-badges">Поля с замечаниями:@foreach ($problemFieldLabels as $fieldLabel)<span class="estimate-badge-issue">{{ $fieldLabel }}</span>@endforeach</p>
@endif
@if ($sourceLocation !== null || $marketPrices !== [])
    <dl class="estimate-facts">
        @if ($sourceLocation !== null)
            <div><dt>Источник в документе</dt><dd>{{ $sourceLocation }}</dd></div>
        @endif
        @foreach ($marketPrices as $label => $value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
@endif
@if ($extra !== [])
    <dl class="estimate-facts">@foreach ($extra as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>
@endif
@foreach ($modifiers as $modifier)
    <p><strong>Коэффициент {{ $modifier['name'] ?? '' }}</strong> {{ $modifier['code'] ?? '' }}</p>
    <dl class="estimate-facts">
        @foreach (['value' => 'Значение', 'value_labor' => 'Оплата труда', 'value_machines' => 'Машины', 'value_machinists_wage' => 'Оплата машинистов', 'value_materials' => 'Материалы', 'level' => 'Уровень'] as $key => $label)
            @if (isset($modifier[$key]))<div><dt>{{ $label }}</dt><dd>{{ $modifier[$key] }}</dd></div>@endif
        @endforeach
    </dl>
@endforeach
@if ($rawFields !== [])
    <div>
        <h4>Исходные поля документа</h4>
        <dl class="estimate-facts estimate-raw-grid">
            @foreach ($rawFields as $rawKey => $rawValue)
                <div><dt><code>{{ $rawKey }}</code></dt><dd>{{ $rawValue }}</dd></div>
            @endforeach
        </dl>
    </div>
@endif
@if ($offers !== [])
    <table class="estimate-resources estimate-offers">
        <caption>Коммерческие предложения поставщиков</caption>
        <thead>
            <tr>
                <th scope="col">Поставщик</th>
                <th scope="col">ИНН / КПП</th>
                <th scope="col">Дата</th>
                <th scope="col">Победитель</th>
                <th scope="col">Сметн. без НДС</th>
                <th scope="col">КП без НДС</th>
                <th scope="col">КП с НДС</th>
                <th scope="col">Тек. / Баз.</th>
                <th scope="col">Доставка / ЗСР</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($offers as $offer)
                <tr class="@if ($offer['is_winner']) is-winner @endif">
                    <th scope="row">
                        {{ $offer['supplier'] }}
                        @if ($offer['raw_summary'] !== '')
                            <small>{{ $offer['raw_summary'] }}</small>
                        @endif
                    </th>
                    <td>{{ $offer['inn_kpp'] }}</td>
                    <td>{{ $offer['offer_date'] }}</td>
                    <td>{{ $offer['winner'] }}</td>
                    <td class="estimate-num">{{ $offer['estimate_without_vat'] }}</td>
                    <td class="estimate-num">{{ $offer['offer_without_vat'] }}</td>
                    <td class="estimate-num">{{ $offer['offer_with_vat'] }}</td>
                    <td class="estimate-num">{{ $offer['price_cur'] }} / {{ $offer['price_base'] }}</td>
                    <td class="estimate-num">{{ $offer['transport_cost'] }} / {{ $offer['zsr_cost'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
@if ($item->resources->isNotEmpty())
    <table class="estimate-resources">
        <caption>Ресурсы позиции {{ $item->source_position_number ?? $item->row_index }}</caption>
        <thead><tr><th scope="col">Ресурс</th><th scope="col">Ед. изм.</th><th scope="col">Количество</th><th scope="col">Базовая цена</th><th scope="col">Текущая цена</th></tr></thead>
        <tbody>
            @foreach ($item->resources as $resource)
                <tr>
                    <th scope="row">
                        {{ $resource->name }}
                        <small>{{ implode(' · ', array_filter([$resource->resource_type->label(), $resource->code])) }}</small>
                        @if ($resource->is_deductible)<small>Вычитаемый ресурс</small>@endif
                        @if ($resource->index_code || $resource->index_value !== null)<small>Индекс {{ $resource->index_code }} {{ EstimateNumber::format($resource->index_value) }}</small>@endif
                        @if ($resource->transport_cost !== null)<small>Доставка {{ EstimateNumber::format($resource->transport_cost, 2) }} {{ $currency }}</small>@endif
                        @if ($resource->zsr_cost !== null)<small>Заготовительно-складские расходы {{ EstimateNumber::format($resource->zsr_cost, 2) }} {{ $currency }}</small>@endif
                    </th>
                    <td>{{ $resource->unit ?? '—' }}</td>
                    <td class="estimate-num">{{ EstimateNumber::format($resource->quantity) }}</td>
                    <td class="estimate-num">{{ EstimateNumber::format($resource->price_base, 2) }}</td>
                    <td class="estimate-num">{{ EstimateNumber::format($resource->price_curr, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
