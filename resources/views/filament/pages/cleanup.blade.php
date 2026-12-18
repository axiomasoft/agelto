<x-filament-panels::page>
    <x-filament::section heading="Политики очистки">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr><th>Обработчик</th><th>Хранение</th><th>Интервал</th><th>Партия</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($policies as $key => $policy)
                        <tr wire:key="policy-{{ $key }}">
                            <td class="py-2">{{ $handlers[$key]['label'] }}</td>
                            <td>{{ ! $policy->active() ? 'Отключено' : ($policy->hours() === 0 ? 'Сразу' : $policy->hours().' ч') }}</td>
                            <td>{{ $policy->interval_minutes }} мин</td>
                            <td>{{ $policy->batch_limit }}</td>
                            <td><x-filament::button size="sm" color="gray" wire:click="edit('{{ $key }}')">Изменить</x-filament::button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
    @if ($handler !== '')
    <x-filament::section :heading="$handlers[$handler]['label']" :description="$handlers[$handler]['hint']">
        <form wire:submit="save" class="space-y-4" wire:key="editor-{{ $handler }}">
            {{ $this->form }}
            <x-filament::button type="submit">Сохранить политику</x-filament::button>
        </form>
    </x-filament::section>
    @endif
    <x-filament::section heading="Последние запуски" description="Показаны последние 30 обработчиков. Предпросмотры не записываются.">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr><th>Прогон</th><th>Начало</th><th>Обработчик</th><th>Статус</th><th>Кандидаты</th><th>Удалено</th><th>В архив</th><th>Ошибки</th><th>мс</th></tr>
                </thead>
                <tbody>
                    @forelse ($runs as $row)
                        <tr>
                            <td class="py-2">#{{ $row->cleanup_run_id }} · {{ ['success' => 'Готово', 'failed' => 'Ошибка', 'running' => 'В работе'][$row->run_status] ?? $row->run_status }}</td>
                            <td>{{ $row->started_at }}</td>
                            <td>{{ $handlers[$row->handler]['label'] ?? $row->handler }}</td>
                            <td>{{ ['success' => 'Готово', 'failed' => 'Ошибка', 'skipped' => 'Пропуск'][$row->status] ?? $row->status }}
                                {{ ['storage_disabled' => 'GC выключен', 'maintenance' => 'Обслуживание проекций'][$row->reason] ?? $row->reason }}</td>
                            <td>{{ $row->eligible }}</td><td>{{ $row->deleted }}</td><td>{{ $row->archived }}</td><td>{{ $row->failed }}</td><td>{{ $row->duration_ms }}</td>
                        </tr>
                    @empty
                        <tr><td class="py-2" colspan="9">Очистка ещё не запускалась.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
