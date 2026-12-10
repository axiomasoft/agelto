@php
    use App\Filament\Support\EstimateNumber;
    use App\Filament\Support\EstimateQuality;
@endphp
@foreach ($items->get($parent, []) as $item)
    @php
        $attrs = $item->getAttribute('attributes');
        $notes = EstimateQuality::lines($item);
        $extra = array_filter([
            'Базовая единица' => $item->unit_base !== $item->unit ? $item->unit_base : null,
            'Множитель единицы' => $item->unit_multiplier !== null && EstimateNumber::format($item->unit_multiplier) !== '1' ? EstimateNumber::format($item->unit_multiplier) : null,
            'Расчёт объёма' => $attrs?->get('vor_formula'),
            'Чертёж' => $attrs?->get('vor_project_link'),
            'С начала работ' => $attrs?->get('amount_since_start'),
            'С начала года' => $attrs?->get('amount_since_year_start'),
            'За отчётный период' => $attrs?->get('amount_reporting_period'),
            'Доставка оборудования' => $attrs?->get('equipment_transport_cost'),
            'Заготовительно-складские расходы' => $attrs?->get('equipment_zsr_cost'),
            'Вычитаемая позиция' => $attrs?->get('is_deductible') ? 'Да' : null,
        ], static fn ($v) => is_scalar($v) && filled($v));
        $modifiers = $attrs?->get('modifiers') ?? [];
        $hasDetail = $extra !== [] || $modifiers !== [] || $item->resources->isNotEmpty() || $notes !== [];
    @endphp
    <tbody class="estimate-item" @if ($ancestors) x-show="!{{ json_encode($ancestors) }}.some(id => closed[id])" @endif
        @if ($hasDetail) x-data="{ expanded: false }" @endif>
        <tr>
            <td class="estimate-no">{{ $item->source_position_number ?? $item->row_index }}</td>
            <th scope="row" class="estimate-name">
                {{ $item->name }}
                @if (filled($item->code) || filled($item->workType?->title))
                    <small>{{ implode(' · ', array_filter([$item->code, $item->workType?->title], 'filled')) }}</small>
                @endif
                @if ($hasDetail)
                    <button class="estimate-disclosure" type="button" @click="expanded = !expanded" :aria-expanded="expanded.toString()"><span class="estimate-chevron" aria-hidden="true"></span>{{ implode(' · ', array_filter([$item->resources->isNotEmpty() ? 'Ресурсы ('.$item->resources->count().')' : null, $notes !== [] ? 'Замечания ('.count($notes).')' : null, $extra !== [] || $modifiers !== [] ? 'Расчёт позиции' : null])) }}</button>
                @endif
            </th>
            <td class="estimate-unit">{{ $item->unit ?? '—' }}</td>
            <td class="estimate-num">{{ EstimateNumber::format($item->quantity) }}</td>
            @if ($hasBase)
                <td class="estimate-num">{{ EstimateNumber::format($item->unit_price_base, 2) }}</td>
                <td class="estimate-num">{{ EstimateNumber::format($item->total_price_base, 2) }}</td>
            @endif
            @if ($hasIndex)<td class="estimate-num">{{ EstimateNumber::format($item->index_value) }} @if ($item->index_code)<small>{{ $item->index_code }}</small>@endif</td>@endif
            <td class="estimate-num">{{ EstimateNumber::format($item->unit_price_curr, 2) }}</td>
            <td class="estimate-num estimate-sum">{{ EstimateNumber::format($item->total_price_curr, 2) }}</td>
        </tr>
        @if ($hasDetail)
            <tr x-show="expanded" x-cloak><td colspan="{{ $columns }}" class="estimate-detail">
                @include('filament.estimates.position-details')
            </td></tr>
        @endif
    </tbody>
@endforeach
@foreach ($sections->get($parent, []) as $section)
    <tbody class="estimate-group" @if ($ancestors) x-show="!{{ json_encode($ancestors) }}.some(id => closed[id])" @endif>
        <tr><th colspan="{{ $columns }}">
            <button type="button" @click="closed[{{ $section->id }}] = !closed[{{ $section->id }}]" :aria-expanded="(!closed[{{ $section->id }}]).toString()" style="--level: {{ count($ancestors) }}">
                <span class="estimate-chevron" aria-hidden="true"></span>{{ $section->title }}
            </button>
        </th></tr>
    </tbody>
    @include('filament.estimates.section', ['parent' => $section->id, 'ancestors' => [...$ancestors, $section->id]])
@endforeach
