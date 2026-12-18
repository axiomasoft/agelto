@php
    use App\Services\Procurement\Estimate\Presentation\EstimateNumber;
    use App\Services\Procurement\Estimate\Presentation\EstimateQuality;
@endphp
@foreach ($items->get($parent, []) as $item)
    @php
        $attrs = $item->getAttribute('attributes');
        $notes = EstimateQuality::lines($item);
        $problemFields = EstimateQuality::problemFieldMap($item);
        $problemFieldLabels = EstimateQuality::problemFieldLabels($item);
        $isProblemItem = $notes !== [] || $problemFields !== [];
        $sourceLocation = EstimateQuality::sourceLocation($item);
        $rawFields = EstimateQuality::rawFields($item);
        $marketPrices = EstimateQuality::marketPrices($item);
        $offers = EstimateQuality::offers($item);
        $hasRaw = $sourceLocation !== null || $rawFields !== [] || $marketPrices !== [] || $offers !== [];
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
        $hasDetail = $extra !== [] || $modifiers !== [] || $item->resources->isNotEmpty() || $notes !== [] || $hasRaw;
        $ancestorExpr = $ancestors ? '!'.json_encode($ancestors).'.some(id => closed[id])' : null;
        $itemShowExpr = match (true) {
            $ancestorExpr !== null && ! $isProblemItem => "({$ancestorExpr}) && (mode !== 'issues')",
            $ancestorExpr !== null => $ancestorExpr,
            ! $isProblemItem => "mode !== 'issues'",
            default => null,
        };
        $rowCols = [
            ['cell' => EstimateQuality::textCell($item->unit), 'class' => 'estimate-unit', 'issue' => $problemFields['unit'] ?? null, 'show' => null, 'suffix' => null],
            ['cell' => EstimateQuality::numericCell($item->quantity), 'class' => 'estimate-num', 'issue' => $problemFields['quantity'] ?? null, 'show' => null, 'suffix' => null],
            ...($hasBase || $hasEmptyColumns ? [
                ['cell' => EstimateQuality::numericCell($item->unit_price_base, 2), 'class' => 'estimate-num', 'issue' => $problemFields['unit_price_base'] ?? null, 'show' => $hasBase ? null : 'showAllColumns', 'suffix' => null],
                ['cell' => EstimateQuality::numericCell($item->total_price_base, 2), 'class' => 'estimate-num', 'issue' => $problemFields['total_price_base'] ?? null, 'show' => $hasBase ? null : 'showAllColumns', 'suffix' => null],
            ] : []),
            ...($hasIndex || $hasEmptyColumns ? [
                ['cell' => EstimateQuality::numericCell($item->index_value), 'class' => 'estimate-num', 'issue' => $problemFields['index_value'] ?? $problemFields['index_code'] ?? null, 'show' => $hasIndex ? null : 'showAllColumns', 'suffix' => $item->index_code],
            ] : []),
            ['cell' => EstimateQuality::numericCell($item->unit_price_curr, 2), 'class' => 'estimate-num', 'issue' => $problemFields['unit_price_curr'] ?? null, 'show' => null, 'suffix' => null],
            ['cell' => EstimateQuality::numericCell($item->total_price_curr, 2), 'class' => 'estimate-num estimate-sum', 'issue' => $problemFields['total_price_curr'] ?? null, 'show' => null, 'suffix' => null],
        ];
        $nameIssue = $problemFields['name'] ?? $problemFields['code'] ?? $problemFields['work_type_name'] ?? null;
    @endphp
    <tbody class="estimate-item @if ($isProblemItem) estimate-item-problem @endif"
        @if ($itemShowExpr !== null) x-show="{{ $itemShowExpr }}" @endif
        @if ($hasDetail) x-data="{ expanded: false }" @endif>
        <tr>
            <td class="estimate-no @if (isset($problemFields['source_position_number'])) estimate-cell-issue @endif" @if (isset($problemFields['source_position_number'])) title="{{ $problemFields['source_position_number'] }}" @endif>{{ $item->source_position_number ?? $item->row_index }}</td>
            <th scope="row" class="estimate-name @if ($nameIssue) estimate-cell-issue @endif" @if ($nameIssue) title="{{ $nameIssue }}" @endif>
                {{ $item->name }}
                @if (filled($item->code) || filled($item->workType?->title))
                    <small>{{ implode(' · ', array_filter([$item->code, $item->workType?->title], 'filled')) }}</small>
                @endif
                @if ($sourceLocation !== null)
                    <small x-show="mode === 'raw'" x-cloak>Источник: {{ $sourceLocation }}</small>
                @endif
                @if ($hasDetail)
                    <button class="estimate-disclosure" type="button" @click="expanded = !expanded" :aria-expanded="(expanded || (mode === 'raw' && {{ $hasRaw ? 'true' : 'false' }})).toString()"><span class="estimate-chevron" aria-hidden="true"></span>{{ implode(' · ', array_filter([
                        $item->resources->isNotEmpty() ? 'Ресурсы ('.$item->resources->count().')' : null,
                        $notes !== [] ? 'Замечания ('.count($notes).')' : null,
                        $extra !== [] || $modifiers !== [] ? 'Расчёт позиции' : null,
                        $offers !== [] ? 'Предложения ('.count($offers).')' : null,
                        ($rawFields !== [] || $marketPrices !== [] || $sourceLocation !== null) ? 'Исходные поля' : null,
                    ])) }}</button>
                @endif
            </th>
            @foreach ($rowCols as $col)
                <td class="{{ $col['class'] }} @if ($col['issue']) estimate-cell-issue @endif"
                    @if ($col['show']) x-show="{{ $col['show'] }}" x-cloak @endif
                    @if ($col['issue']) title="{{ $col['issue'] }}" @endif>
                    @if ($col['cell']['state'] === 'value'){{ $col['cell']['text'] }}@else<span class="estimate-val-{{ $col['cell']['state'] }}" title="{{ $col['cell']['title'] }}">{{ $col['cell']['text'] }}</span>@endif
                    @if ($col['suffix']) <small>{{ $col['suffix'] }}</small>@endif
                </td>
            @endforeach
        </tr>
        @if ($hasDetail)
            <tr x-show="expanded || (mode === 'raw' && {{ $hasRaw ? 'true' : 'false' }})" x-cloak><td colspan="{{ $columns }}" @if ($hasEmptyColumns) :colspan="showAllColumns ? {{ $allColumns }} : {{ $columns }}" @endif class="estimate-detail">
                @include('filament.estimates.position-details')
            </td></tr>
        @endif
    </tbody>
@endforeach
@foreach ($sections->get($parent, []) as $section)
    @php
        $sectionHasProblems = isset($problemSectionIds[$section->id]);
        $sectionAncestorExpr = $ancestors ? '!'.json_encode($ancestors).'.some(id => closed[id])' : 'true';
        $sectionShowExpr = $sectionHasProblems
            ? ($ancestors ? $sectionAncestorExpr : null)
            : ($ancestors ? "({$sectionAncestorExpr}) && (mode !== 'issues')" : "mode !== 'issues'");
    @endphp
    <tbody class="estimate-group" @if ($sectionShowExpr !== null) x-show="{{ $sectionShowExpr }}" @endif>
        <tr><th colspan="{{ $columns }}" @if ($hasEmptyColumns) :colspan="showAllColumns ? {{ $allColumns }} : {{ $columns }}" @endif>
            <button type="button" @click="closed[{{ $section->id }}] = !closed[{{ $section->id }}]" :aria-expanded="(!closed[{{ $section->id }}]).toString()" style="--level: {{ count($ancestors) }}">
                <span class="estimate-chevron" aria-hidden="true"></span>{{ $section->title }}
            </button>
        </th></tr>
    </tbody>
    @include('filament.estimates.section', ['parent' => $section->id, 'ancestors' => [...$ancestors, $section->id]])
@endforeach
