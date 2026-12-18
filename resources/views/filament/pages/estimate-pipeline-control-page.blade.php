<x-filament-panels::page>
    <div wire:poll.15s>
    @php($data = $this->telemetry())
    @php($automation = $data['automation'])

    {{-- 1. Automation Toggles & Lane Pools --}}
    <div class="grid gap-6 md:grid-cols-2">
        <x-filament::section heading="Автоматизация конвейера">
            @php($canPause = auth()->user()?->hasPermission(\App\Guards\Admin\Permissions\Procurement\ProcessControlPermission::PauseScope, panelId: 'admin') ?? false)
            @php($canResume = auth()->user()?->hasPermission(\App\Guards\Admin\Permissions\Procurement\ProcessControlPermission::ResumeScope, panelId: 'admin') ?? false)
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <div class="text-sm font-medium">Автоскачивание документов</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        Статус: <span class="font-semibold">{{ $automation['auto_download_enabled'] ? 'Включено' : 'На паузе' }}</span>
                    </div>
                </div>
                <x-filament::button
                    wire:click="setAutoDownload({{ $automation['auto_download_enabled'] ? 'false' : 'true' }})"
                    color="{{ $automation['auto_download_enabled'] ? 'success' : 'gray' }}"
                    size="sm"
                    :disabled="$automation['auto_download_enabled'] ? ! $canPause : ! $canResume"
                >
                    {{ $automation['auto_download_enabled'] ? 'Поставить на паузу' : 'Возобновить' }}
                </x-filament::button>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-4 border-t pt-4 dark:border-gray-700">
                <div>
                    <div class="text-sm font-medium">Автопарсинг смет</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        Статус: <span class="font-semibold">{{ $automation['auto_analysis_enabled'] ? 'Включено' : 'На паузе' }}</span>
                    </div>
                </div>
                <x-filament::button
                    wire:click="setAutoAnalysis({{ $automation['auto_analysis_enabled'] ? 'false' : 'true' }})"
                    color="{{ $automation['auto_analysis_enabled'] ? 'success' : 'gray' }}"
                    size="sm"
                    :disabled="$automation['auto_analysis_enabled'] ? ! $canPause : ! $canResume"
                >
                    {{ $automation['auto_analysis_enabled'] ? 'Поставить на паузу' : 'Возобновить' }}
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section heading="Экономия: дедупликация и reuse">
            <div class="grid grid-cols-2 gap-4 text-sm">
                <div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">Reuse подготовки (Level A)</div>
                    <div class="text-lg font-semibold">{{ $data['dedup_reuse']['prepare_reused'] }}</div>
                </div>
                <div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">Reuse анализа (Level B)</div>
                    <div class="text-lg font-semibold">{{ $data['dedup_reuse']['analysis_reused'] }}</div>
                </div>
                <div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">Дедуп документов (Barrier 1)</div>
                    <div class="text-lg font-semibold">{{ $data['dedup_reuse']['sibling_docs_dedup'] }}</div>
                </div>
                <div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">Дедуп смет (Barrier 2)</div>
                    <div class="text-lg font-semibold">{{ $data['dedup_reuse']['sibling_estimates_dedup'] }}</div>
                </div>
            </div>
            <div class="mt-3 border-t pt-3 text-sm dark:border-gray-700">
                @php($savedByCurrency = $data['dedup_reuse']['estimated_saved_by_currency_exact'])
                @php($unknownSavedCalls = $data['dedup_reuse']['estimated_saved_unknown_calls'])
                Оценка экономии LLM по повторным прогонам:
                @if ($savedByCurrency !== [])
                    <span class="font-mono font-semibold">
                        {{ implode(' · ', array_map(
                            static fn (string $currency, string $amount): string => $currency === 'USD' ? '$'.$amount : $amount.' '.$currency,
                            array_keys($savedByCurrency),
                            $savedByCurrency,
                        )) }}
                    </span>
                @elseif ($unknownSavedCalls > 0)
                    <span class="font-mono font-semibold text-warning-600">неизвестно</span>
                @else
                    <span class="font-mono font-semibold">$0.00</span>
                @endif
                @if ($unknownSavedCalls > 0)
                    <span class="ml-1 text-xs text-warning-600">({{ $unknownSavedCalls }} вызовов без cost_actual)</span>
                @endif
            </div>
        </x-filament::section>
    </div>

    {{-- 2. Live Lanes & Queue Depth --}}
    <div class="mt-6 grid gap-6 md:grid-cols-2">
        <x-filament::section heading="Активные пулы (lanes)">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b text-gray-600 dark:border-gray-700 dark:text-gray-300">
                        <tr>
                            <th class="p-2">Пул</th>
                            <th class="p-2">Active / Max</th>
                            <th class="p-2">Outstanding / Max</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['lanes'] as $lane)
                            <tr class="border-b dark:border-gray-800">
                                <td class="p-2 font-mono">{{ $lane['lane_key'] }}</td>
                                <td class="p-2 font-mono">{{ $lane['active'] }} / {{ $lane['max_running'] }}</td>
                                <td class="p-2 font-mono">{{ $lane['outstanding'] }} / {{ $lane['max_outstanding'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-2 text-gray-500" colspan="3">Пулы ещё не инициализированы.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="Глубина очередей по стадиям">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b text-gray-600 dark:border-gray-700 dark:text-gray-300">
                        <tr>
                            <th class="p-2">Стадия</th>
                            <th class="p-2">В очереди</th>
                            <th class="p-2">В работе</th>
                            <th class="p-2">Пауза/Блок</th>
                            <th class="p-2">Сбой</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($data['queues'] as $queue)
                            <tr class="border-b dark:border-gray-800">
                                <td class="p-2 font-mono">{{ $queue['stage'] }}</td>
                                <td class="p-2 font-mono">{{ $queue['total_pending'] }}</td>
                                <td class="p-2 font-mono">{{ $queue['running'] }}</td>
                                <td class="p-2 font-mono">{{ $queue['blocked'] }}</td>
                                <td class="p-2 font-mono text-danger-600">{{ $queue['failed_item'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    </div>

    {{-- 3. Document Statuses & Track Distribution --}}
    <div class="mt-6 grid gap-6 md:grid-cols-2">
        <x-filament::section heading="Статусы документов">
            <div class="grid grid-cols-2 gap-2 text-sm sm:grid-cols-3">
                @foreach ($data['document_statuses'] as $status => $count)
                    <div class="flex items-center justify-between rounded border px-3 py-2 dark:border-gray-700">
                        <span class="truncate">{{ \App\Filament\Support\AdminPresentation::label(\App\Enums\Procurement\Document\DocumentStatus::class, $status) }}</span>
                        <span class="ml-2 font-mono font-semibold">{{ $count }}</span>
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section heading="Распределение по трекам (Track 1 / 2a / 3)">
            <div class="space-y-2 text-sm">
                @foreach ($data['track_distribution'] as $track => $count)
                    <div class="flex items-center justify-between rounded border px-3 py-2 dark:border-gray-700">
                        <span>{{ $track === 'unspecified' ? 'Без указания трека' : \App\Filament\Pages\EstimatePipelineControlPage::trackLabel($track) }}</span>
                        <span class="font-mono font-semibold">{{ $count }}</span>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    </div>

    {{-- 4. LLM Accounts & AgentHub Quotas --}}
    <x-filament::section class="mt-6" heading="LLM-аккаунты, балансы и квоты AgentHub">
        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            @forelse ($data['llm_accounts'] as $account)
                <div class="rounded-lg border p-4 text-sm dark:border-gray-700">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="font-semibold">{{ $account->label }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $account->provider?->name ?? $account->remote_provider ?? 'LLM' }} · {{ $account->execution_via }}
                            </div>
                        </div>
                        <span class="rounded bg-gray-100 px-2 py-0.5 font-mono text-xs dark:bg-gray-800">
                            {{ $account->status }}{{ $account->locally_enabled ? '' : ' (выкл)' }}
                        </span>
                    </div>

                    <div class="mt-3 space-y-1 text-xs">
                        <div>Остаток депозита: <span class="font-mono font-semibold">{{ \App\Filament\Pages\EstimatePipelineControlPage::formatMicrosUsd($account->estimatedRemainingMicros()) }}</span></div>
                        <div>Конкурентность: <span class="font-mono">{{ $account->active_inflight }} / {{ $account->max_concurrency }}</span></div>
                    </div>

                    @if ($account->quotaSnapshots->isNotEmpty())
                        <div class="mt-3 space-y-2 border-t pt-2 dark:border-gray-700">
                            @foreach ($account->quotaSnapshots as $snapshot)
                                <div class="text-xs">
                                    <div class="font-mono text-gray-500">Группа квот: {{ $snapshot->quota_group }}</div>
                                    <div class="mt-1">
                                        5h: <span class="font-mono">{{ $snapshot->window_5h_used_fraction !== null ? number_format($snapshot->window_5h_used_fraction * 100, 1).'%' : '—' }}</span>
                                        ({{ $snapshot->window_5h_state }})
                                        @if ($snapshot->window_5h_resets_at !== null)
                                            · сброс {{ $snapshot->window_5h_resets_at->format('d.m H:i') }}
                                        @endif
                                    </div>
                                    <div>
                                        7d: <span class="font-mono">{{ $snapshot->window_7d_used_fraction !== null ? number_format($snapshot->window_7d_used_fraction * 100, 1).'%' : '—' }}</span>
                                        ({{ $snapshot->window_7d_state }})
                                        @if ($snapshot->window_7d_resets_at !== null)
                                            · сброс {{ $snapshot->window_7d_resets_at->format('d.m H:i') }}
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <div class="text-sm text-gray-500">LLM-аккаунты пока не настроены.</div>
            @endforelse
        </div>
        @if ($data['llm_accounts']->hasPages())
            <div class="mt-4">
                {{ $data['llm_accounts']->links() }}
            </div>
        @endif
    </x-filament::section>

    {{-- 5. Desktop Workstations & Download Queue --}}
    <x-filament::section class="mt-6" heading="Desktop-воркеры и очередь резервного скачивания">
        <div class="mb-4 flex flex-wrap gap-4 text-sm">
            <div>Ожидают скачивания: <span class="font-mono font-semibold">{{ $data['desktop_queue']['pending'] }}</span></div>
            <div>В работе (leased): <span class="font-mono font-semibold">{{ $data['desktop_queue']['leased'] }}</span></div>
            <div>Загружены (awaiting consumption): <span class="font-mono font-semibold">{{ $data['desktop_queue']['uploaded'] }}</span></div>
            <div>Завершены: <span class="font-mono font-semibold">{{ $data['desktop_queue']['completed'] }}</span></div>
            <div>С ошибкой: <span class="font-mono font-semibold text-danger-600">{{ $data['desktop_queue']['failed'] }}</span></div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b text-gray-600 dark:border-gray-700 dark:text-gray-300">
                    <tr>
                        <th class="p-2">Рабочая станция</th>
                        <th class="p-2">Профиль маршрута</th>
                        <th class="p-2">Состояние</th>
                        <th class="p-2">Последний отклик</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($data['workstations'] as $ws)
                        <tr class="border-b dark:border-gray-800">
                            <td class="p-2 font-medium">{{ $ws['name'] }}</td>
                            <td class="p-2 font-mono">{{ $ws['route_profile_key'] ?? '—' }}</td>
                            <td class="p-2">
                                @if (! $ws['enabled'])
                                    <span class="text-gray-500">Отключена</span>
                                @elseif ($ws['is_online'])
                                    <span class="font-semibold text-success-600">Онлайн</span>
                                @else
                                    <span class="text-warning-600">Офлайн</span>
                                @endif
                            </td>
                            <td class="p-2 font-mono text-xs">{{ $ws['last_seen_at'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td class="p-2 text-gray-500" colspan="4">Desktop-воркеры не зарегистрированы.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($data['workstations']->hasPages())
            <div class="mt-4">
                {{ $data['workstations']->links() }}
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Неопубликованные сметы с остановленной обработкой" class="mt-6">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b text-gray-600 dark:border-gray-700 dark:text-gray-300">
                    <tr>
                        <th scope="col" class="p-2">Документ</th>
                        <th scope="col" class="p-2">Сложность</th>
                        <th scope="col" class="p-2">Страниц представления</th>
                        <th scope="col" class="p-2">Завершено окон</th>
                        <th scope="col" class="p-2">Этап и причина</th>
                        <th scope="col" class="p-2">Обновлено</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($data['extraction_issues'] as $issue)
                        <tr class="border-b dark:border-gray-800">
                            <td class="p-2 font-mono" title="Работа {{ $issue['work_id'] }}">#{{ $issue['document_id'] }}</td>
                            <td class="p-2">{{ $issue['complexity_tier'] === null ? '—' : \App\Filament\Support\AdminPresentation::label(\ControLlm\Domain\Enums\ComplexityTier::class, $issue['complexity_tier']) }}</td>
                            <td class="p-2 tabular-nums">{{ $issue['source_pages'] ?? '—' }}</td>
                            <td class="p-2 tabular-nums">
                                @if ($issue['windows_total'] > 0)
                                    {{ $issue['windows_complete'] }} из {{ $issue['windows_total'] }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="p-2">
                                <div>{{ $issue['stage'] === 'extraction' ? 'Извлечение' : 'Публикация' }}</div>
                                {{ \App\Filament\Support\AdminPresentation::workReason($issue['reason_code']) }}
                                @if ($issue['timeout_phase'] === 'response')
                                    <div>Таймаут после установки TLS</div>
                                @elseif ($issue['timeout_phase'] === 'unknown')
                                    <div>Таймаут передачи</div>
                                @endif
                            </td>
                            <td class="p-2 font-mono text-xs">{{ $issue['updated_at'] }}</td>
                        </tr>
                    @empty
                        <tr><td class="p-2 text-gray-500" colspan="6">Текущих остановленных извлечений или публикаций нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>

    {{-- 6. Recent Failures & Arithmetic Discrepancies --}}
    <div class="mt-6 grid gap-6 md:grid-cols-2">
        <x-filament::section heading="Сбойные и заблокированные задачи">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b text-gray-600 dark:border-gray-700 dark:text-gray-300">
                        <tr>
                            <th class="p-2">Стадия</th>
                            <th class="p-2">Статус</th>
                            <th class="p-2">Причина</th>
                            <th class="p-2">Обновлена</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['recent_failures'] as $failure)
                            <tr class="border-b dark:border-gray-800">
                                <td class="p-2 font-mono">{{ $failure['stage'] }}</td>
                                <td class="p-2 font-mono">{{ $failure['state'] }}</td>
                                <td class="p-2">{{ \App\Filament\Support\AdminPresentation::workReason($failure['reason_code']) }}</td>
                                <td class="p-2 font-mono text-xs">{{ $failure['updated_at'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-2 text-gray-500" colspan="4">Сбойных и заблокированных задач нет.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="Расхождения арифметики (arithmetic_discrepancy_flagged)">
            <div class="mb-3 text-sm">
                Всего смет с флагом расхождения: <span class="font-mono font-semibold">{{ $data['discrepancy_flagged_count'] }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b text-gray-600 dark:border-gray-700 dark:text-gray-300">
                        <tr>
                            <th class="p-2">Смета</th>
                            <th class="p-2">Сумма</th>
                            <th class="p-2">Обновлена</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($canViewEstimate = \App\Filament\Resources\Procurement\Estimates\EstimateResource::canViewAny())
                        @forelse ($data['recent_discrepancy_estimates'] as $item)
                            <tr class="border-b dark:border-gray-800">
                                <td class="p-2">
                                    @if ($canViewEstimate)
                                        <a class="text-primary-600 underline" href="{{ \App\Filament\Resources\Procurement\Estimates\EstimateResource::getUrl('view', ['record' => $item['id']]) }}">
                                            {{ $item['estimate_number'] ? 'Смета №'.$item['estimate_number'] : 'Смета #'.$item['id'] }}
                                        </a>
                                    @else
                                        <span>{{ $item['estimate_number'] ? 'Смета №'.$item['estimate_number'] : 'Смета #'.$item['id'] }}</span>
                                    @endif
                                </td>
                                <td class="p-2 font-mono">{{ $item['total_amount'] ?? '—' }} {{ $item['currency'] ?? '' }}</td>
                                <td class="p-2 font-mono text-xs">{{ $item['updated_at'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-2 text-gray-500" colspan="3">Смет с расхождением арифметики нет.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    </div>
    </div>
</x-filament-panels::page>
