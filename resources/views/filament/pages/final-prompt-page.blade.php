<x-filament-panels::page>
    {{ $this->table }}

    @if ($selectedCall && $responsePayload)
        <div class="fi-section mt-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h2 class="text-base font-semibold">
                {{ $selectedCall->purpose }} · {{ $selectedCall->model }} · {{ $selectedCall->called_at?->toDateTimeString() }}
            </h2>

            <div class="mt-4">
                <h3 class="mb-2 text-sm font-medium">Ответ провайдера (Response)</h3>
                @include('filament.pages.partials.final-prompt-payload', ['payload' => $responsePayload])
                <p class="mt-3 text-xs text-gray-500">
                    Канонический журнал хранит только верифицированные квитанции ответов; сырой текст запроса не реконструируется.
                </p>
            </div>
        </div>
    @else
        <p class="mt-6 text-sm text-gray-500">Выберите вызов в таблице выше, чтобы увидеть его промт.</p>
    @endif
</x-filament-panels::page>
