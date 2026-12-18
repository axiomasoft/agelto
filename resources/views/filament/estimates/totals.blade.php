@php
    use App\Services\Procurement\Estimate\Presentation\EstimateNumber;
@endphp
<ul>
    @foreach ($totals->get($parent, []) as $total)
        <li>
            @if ($totals->has($total->id))
                <details open>
                    <summary>{{ $total->label }} <strong class="estimate-total-value">{{ EstimateNumber::format($total->amount, 2) }} {{ $currency }}</strong></summary>
                    @include('filament.estimates.totals', ['parent' => $total->id])
                </details>
            @else
                {{ $total->label }} <span class="estimate-total-value">{{ EstimateNumber::format($total->amount, 2) }} {{ $currency }}</span>
            @endif
        </li>
    @endforeach
</ul>
