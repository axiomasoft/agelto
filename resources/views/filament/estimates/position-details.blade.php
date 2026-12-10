@php
    use App\Filament\Support\EstimateNumber;
@endphp
@if ($notes !== [])
    <ul class="estimate-notes">@foreach ($notes as $note)<li>{{ $note }}</li>@endforeach</ul>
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
