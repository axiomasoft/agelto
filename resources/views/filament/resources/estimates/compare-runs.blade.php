<x-filament-panels::page>
    <div class="overflow-x-auto">
        <table class="w-full text-start">
            <caption>Сводка разборов</caption>
            <thead><tr><th>Показатель</th><th>Левый вариант</th><th>Правый вариант</th></tr></thead>
            <tbody>
                @foreach (['model_label' => 'Модель', 'id' => 'Разбор', 'estimate_count' => 'Смет', 'sections' => 'Разделов',
                    'expected' => 'Ожидалось строк', 'extracted' => 'Извлечено строк', 'validation' => 'Валидация', 'notes' => 'Замечания',
                    'marked' => 'Строк с пометками', 'total' => 'Общая сумма', 'total_tokens' => 'Токены'] as $field => $label)
                    <tr><th scope="row">{{ $label }}</th><td>{{ $left?->$field ?? '—' }}</td><td>{{ $right?->$field ?? '—' }}</td></tr>
                @endforeach
                <tr><th scope="row">Покрытие строк</th>
                    @foreach ([$left, $right] as $run)
                        <td>
                            @if ($run === null)
                                —
                            @elseif (str_contains((string) ($run->validation ?? ''), 'valid_unverified_coverage'))
                                <x-filament::badge color="warning">Полнота покрытия не подтверждена</x-filament::badge>
                            @else
                                {{ $run->expected === null ? 'Число позиций не установлено' : ($run->extracted ?? 0).' из '.$run->expected }}
                            @endif
                        </td>
                    @endforeach
                </tr>
                <tr><th scope="row">Стоимость разбора</th>
                    @foreach ([$left, $right] as $run)
                        <td>
                            @if ($run?->is_subscription)
                                — (подписка)
                            @elseif ($run?->cost_micros !== null && $run->cost_currency)
                                {{ \ControLlm\Application\Billing\ReportMoney::format((int) $run->cost_micros, $run->cost_currency) }}
                            @else
                                —
                            @endif
                        </td>
                    @endforeach
                </tr>
                <tr><th scope="row">Итоги по сметам</th>
                    @foreach ([$left, $right] as $run)
                        <td>@forelse ($run !== null ? $totals->get($run->id, []) : [] as $total)
                            <div>№{{ $total->ordinal }} · {{ $total->label }} · {{ $total->amount }} {{ $total->currency }}</div>
                        @empty — @endforelse</td>
                    @endforeach
                </tr>
            </tbody>
        </table>
    </div>
    @if (isset($totalsPaginator) && ($totalsPaginator->hasPages() || $totalsPaginator->currentPage() > 1))
        <div class="my-2">
            {{ $totalsPaginator->links() }}
        </div>
    @endif
    <div class="overflow-x-auto">
        <table class="w-full text-start">
            <caption>Сопоставление позиций</caption>
            <thead><tr><th>Раздел</th><th>Код</th><th>Наименование</th><th>Количество слева</th><th>Количество справа</th><th>Сумма слева</th><th>Сумма справа</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr><td>{{ $row->section }}</td><td>{{ $row->code }}</td><td>{{ $row->name }}</td>
                    <td>{{ $row->left_quantity ?? '—' }} {{ $row->left_unit }}</td><td>{{ $row->right_quantity ?? '—' }} {{ $row->right_unit }}</td>
                    <td>{{ $row->left_amount ?? '—' }} @if ($row->left_quality)<small>{{ $row->left_quality }}</small>@endif</td>
                    <td>{{ $row->right_amount ?? '—' }} @if ($row->right_quality)<small>{{ $row->right_quality }}</small>@endif</td></tr>
            @empty
                <tr><td colspan="7">В разборах нет позиций.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</x-filament-panels::page>
