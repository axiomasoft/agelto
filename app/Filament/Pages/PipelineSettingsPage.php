<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Admin\SavePipelineSettingsAction;
use App\Enums\Telemetry\LogChannel;
use App\Filament\Support\AdminNavigationGroup;
use App\Repositories\Procurement\Ai\Execution\TargetOptionsRepository;
use App\Settings\EstimateParsingSettings;
use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * 6-вкладочная страница управления всеми группами `AgeltoSettings` (`prc_settings`)
 * с валидацией потолков Horizon, живой синхронизацией пула и аудит-логом изменений.
 *
 * @property-read Schema $form
 */
final class PipelineSettingsPage extends Page
{
    use AuthorizesPage;

    protected static ?string $azguardKey = 'pipeline-settings';

    protected static ?string $slug = 'pipeline-settings';

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::System;

    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?string $navigationLabel = 'Настройки пайплайна';

    /** @var array<string, array<string, mixed>>|null */
    public ?array $data = [];

    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $originalState = [];

    public function getTitle(): string
    {
        return 'Настройки пайплайна';
    }

    public function mount(): void
    {
        $loaded = app(SavePipelineSettingsAction::class)->loadState();
        $this->originalState = $loaded;
        $this->form->fill($loaded);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make($this->getFormActions())
                            ->alignment($this->getFormActionsAlignment())
                            ->key('form-actions'),
                    ]),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('settings_tabs')
                    ->tabs([
                        $this->pipelineConcurrencyTab(),
                        $this->llmRoutingTab(),
                        $this->estimateParsingTab(),
                        $this->documentAcquisitionTab(),
                        $this->budgetLimitsTab(),
                        $this->alertingDiagnosticsTab(),
                    ])
                    ->persistTabInQueryString('tab'),
            ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        /** @var array<string, array<string, mixed>> $state */
        $state = $this->form->getState();

        $action = app(SavePipelineSettingsAction::class);

        try {
            $result = $action->save($state, $this->originalState);
        } catch (ValidationException $exception) {
            /** @var list<string> $messages */
            $messages = [];
            foreach ($exception->errors() as $fieldMessages) {
                if (! is_iterable($fieldMessages)) {
                    continue;
                }
                foreach ($fieldMessages as $message) {
                    if (is_string($message)) {
                        $messages[] = $message;
                    }
                }
            }

            Notification::make()
                ->title('Ошибка валидации настроек')
                ->body(implode(' ', array_slice($messages, 0, 3)))
                ->danger()
                ->send();

            throw $exception;
        }

        $changedGroups = $result['saved_groups'];
        $auditChanges = $result['changes'];

        $loaded = $action->loadState();
        $this->originalState = $loaded;
        $this->form->fill($loaded);

        LogChannel::Process->info('settings.pipeline_updated', [
            'user_id' => auth()->id(),
            'saved_groups' => $changedGroups,
            'changes' => $auditChanges,
        ]);

        Notification::make()
            ->title('Настройки пайплайна сохранены')
            ->body($auditChanges === []
                ? 'Изменений не обнаружено; лимиты пула синхронизированы.'
                : 'Обновлены группы: '.implode(', ', array_keys($auditChanges)).'.')
            ->success()
            ->send();
    }

    /** @return list<Action> */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Сохранить настройки')
                ->submit('save')
                ->keyBindings(['mod+s']),
            Action::make('reset_state')
                ->label('Сбросить несохранённые правки')
                ->color('gray')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);

                    $loaded = app(SavePipelineSettingsAction::class)->loadState(forgetCached: true);
                    $this->originalState = $loaded;
                    $this->form->fill($loaded);
                }),
        ];
    }

    private function pipelineConcurrencyTab(): Tab
    {
        return Tab::make('Пул и параллелизм')
            ->id('pipeline_concurrency')
            ->icon(Heroicon::OutlinedQueueList)
            ->schema([
                Section::make('Автозапуск фидеров')
                    ->schema([
                        Toggle::make('pipeline_concurrency.auto_download_enabled')
                            ->label('Автоматическое скачивание (DocumentFeeder)')
                            ->helperText('При детализации сохраняются только ссылки. Автозагрузка файлов требует включённого автоанализа.'),
                        Toggle::make('pipeline_concurrency.auto_analysis_enabled')
                            ->label('Автоматический анализ и парсинг (AnalysisFeeder)')
                            ->helperText('Пауза останавливает новые автоматические загрузки. Ручной запуск анализа доступен в документах.'),
                    ])
                    ->columns(2),
                Section::make('Лимиты параллельных слотов пула (живая синхронизация)')
                    ->description('Значения применяются без перезапуска Horizon и не должны превышать (maxProcesses − 1) соответствующего супервизора.')
                    ->schema([
                        TextInput::make('pipeline_concurrency.download_max_parallel')
                            ->label('Параллельное скачивание (download)')
                            ->helperText($this->horizonCeilingHelper('supervisor-process-download'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(16)
                            ->required(),
                        TextInput::make('pipeline_concurrency.download_queue_depth')
                            ->label('Размер очереди скачивания')
                            ->helperText('Минимальный размер очереди. Ноль оставляет авторасчёт по числу слотов.')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->required(),
                        TextInput::make('pipeline_concurrency.prepare_max_parallel')
                            ->label('Параллельная подготовка (prepare)')
                            ->helperText($this->horizonCeilingHelper('supervisor-process-prepare'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(12)
                            ->required(),
                        TextInput::make('pipeline_concurrency.analysis_max_parallel_documents')
                            ->label('Параллельный анализ документов (analysis*)')
                            ->helperText($this->horizonCeilingHelper('supervisor-process-ai'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(50)
                            ->required(),
                        TextInput::make('pipeline_concurrency.extraction_max_parallel_documents')
                            ->label('Параллельная экстракция документов (extraction)')
                            ->helperText('Ограничивает пул extraction отдельно от screening (эффективный лимит = min с analysis*).')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(32)
                            ->required(),
                        TextInput::make('pipeline_concurrency.publication_max_parallel')
                            ->label('Параллельная публикация (publication)')
                            ->helperText($this->horizonCeilingHelper('supervisor-process-publication'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(8)
                            ->required(),
                        TextInput::make('pipeline_concurrency.max_concurrent_windows_per_document')
                            ->label('Макс. параллельных окон на 1 документ (anti-monopoly)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(8)
                            ->required(),
                        TextInput::make('pipeline_concurrency.max_concurrent_candidates_per_document')
                            ->label('Макс. параллельных кандидатов на 1 документ')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(10)
                            ->required(),
                        TextInput::make('pipeline_concurrency.feeder_batch_limit')
                            ->label('Размер батча фидеров (feeder_batch_limit)')
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(200)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    private function llmRoutingTab(): Tab
    {
        return Tab::make('Маршрутизация LLM')
            ->id('llm_routing')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->schema([
                Section::make('Triage, приоритеты и failover')
                    ->schema([
                        Select::make('llm_routing.triage_model_key')
                            ->label('Модель для triage и column_mapper')
                            ->options(fn (): array => $this->triageModelOptions())
                            ->searchable()
                            ->required()
                            ->rules([
                                fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (! is_string($value) || $value === '') {
                                        return;
                                    }
                                    $baseline = $this->originalState['llm_routing']['triage_model_key'] ?? null;
                                    if ($value === $baseline) {
                                        return;
                                    }
                                    $isActive = ! LlmModel::isBannedModelKey($value)
                                        && app(TargetOptionsRepository::class)->hasActiveModel($value);
                                    if (! $isActive) {
                                        $fail("Модель «{$value}» неактивна или отсутствует в каталоге LLM.");
                                    }
                                },
                            ]),
                        Select::make('llm_routing.triage_effort')
                            ->label('Уровень effort для triage')
                            ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Глубина рассуждений (reasoning effort) при быстрой сортировке/триаже документов. Значение none отключает рассуждения и ускоряет обработку.')
                            ->options([
                                'none' => 'none (temperature=0, 0 reasoning)',
                                'low' => 'low',
                                'medium' => 'medium',
                            ])
                            ->required(),
                        Toggle::make('llm_routing.prefer_subscription_quota_over_api')
                            ->label('Приоритет CLI-подписок перед платным API'),
                        Toggle::make('llm_routing.allow_paid_api_fallback')
                            ->label('Разрешить авто-переход CLI → Direct API'),
                        TextInput::make('llm_routing.max_failover_hops')
                            ->label('Макс. число переключений failover (hops)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(8)
                            ->required(),
                        TextInput::make('llm_routing.min_quota_5h_headroom')
                            ->label('Минимальный запас 5h-квоты (доля)')
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(0.50)
                            ->step(0.01)
                            ->required(),
                        TextInput::make('llm_routing.min_quota_7d_headroom')
                            ->label('Минимальный запас 7d-квоты (доля)')
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(0.50)
                            ->step(0.01)
                            ->required(),
                        TextInput::make('llm_routing.account_cooldown_default_seconds')
                            ->label('Cooldown аккаунта при 429 без Retry-After (сек)')
                            ->numeric()
                            ->integer()
                            ->minValue(15)
                            ->maxValue(3600)
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('AgentHub Async Jobs')
                    ->schema([
                        Toggle::make('llm_routing.agenthub_enabled')
                            ->label('Включить AgentHub'),
                        Toggle::make('llm_routing.agenthub_webhooks_enabled')
                            ->label('Использовать push-вебхуки AgentHub'),
                        TextInput::make('llm_routing.agenthub_poll_interval_seconds')
                            ->label('Интервал fallback-опроса (сек)')
                            ->numeric()
                            ->integer()
                            ->minValue(2)
                            ->maxValue(120)
                            ->required(),
                        TextInput::make('llm_routing.agenthub_max_wait_seconds')
                            ->label('Дедлайн ожидания async job (сек)')
                            ->numeric()
                            ->integer()
                            ->minValue(60)
                            ->maxValue(3600)
                            ->required(),
                        TextInput::make('llm_routing.agenthub_recovery_max_hours')
                            ->label('TTL восстановления async operation (часов)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(72)
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('OpenAI и Google Gemini 4')
                    ->schema([
                        Toggle::make('llm_routing.openai_use_responses_api')
                            ->label('Использовать OpenAI Responses API (/v1/responses)'),
                        Toggle::make('llm_routing.enable_openai_prompt_caching')
                            ->label('Включить OpenAI Prompt Caching (N ≥ 2)'),
                        Select::make('llm_routing.openai_prompt_cache_ttl')
                            ->label('TTL записи prompt cache OpenAI')
                            ->options([
                                'none' => 'none',
                                '30m' => '30m (1.25×)',
                                '12h' => '12h (2.50×)',
                            ])
                            ->required(),
                        Select::make('llm_routing.openai_background_mode_tier')
                            ->label('Тарифный режим OpenAI')
                            ->options([
                                'standard' => 'standard (1.0×)',
                                'bg_2h' => 'bg_2h (0.7×)',
                                'bg_8h' => 'bg_8h (0.6×)',
                                'batch' => 'batch (0.5×)',
                            ])
                            ->required(),
                        Select::make('llm_routing.openai_pdf_vision_detail')
                            ->label('Детализация OpenAI PDF Vision')
                            ->options([
                                'low' => 'low',
                                'high' => 'high',
                                'auto' => 'auto',
                            ])
                            ->required(),
                        TextInput::make('llm_routing.openai_max_prompt_tokens')
                            ->label('Потолок входных токенов OpenAI (ниже 272K)')
                            ->numeric()
                            ->integer()
                            ->minValue(32000)
                            ->maxValue(1000000)
                            ->required(),
                        Select::make('llm_routing.gemini_pdf_media_resolution')
                            ->label('Разрешение PDF для Gemini 4')
                            ->options([
                                'MEDIA_RESOLUTION_LOW' => 'MEDIA_RESOLUTION_LOW',
                                'MEDIA_RESOLUTION_MEDIUM' => 'MEDIA_RESOLUTION_MEDIUM',
                                'MEDIA_RESOLUTION_HIGH' => 'MEDIA_RESOLUTION_HIGH',
                            ])
                            ->required(),
                        TextInput::make('llm_routing.gemini_whole_pdf_min_pages')
                            ->label('Порог страниц для целого PDF в Gemini 4')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(300)
                            ->required(),
                        Toggle::make('llm_routing.enable_gemini_legacy_explicit_cache')
                            ->label('Legacy Explicit Context Cache (только Gemini 2.5/3)')
                            ->helperText('На Gemini 4 cachedContents удалён (HTTP 400); для Gemini 4 используется бесплатный Implicit Cache.'),
                    ])
                    ->columns(2),
            ]);
    }

    private function estimateParsingTab(): Tab
    {
        return Tab::make('Парсинг смет')
            ->id('estimate_parsing')
            ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
            ->schema([
                Section::make('Скрининг и треки обработки')
                    ->schema([
                        TextInput::make('estimate_parsing.screening_preview_head_pages')
                            ->label('Страниц превью PDF (начало)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(20)
                            ->required(),
                        TextInput::make('estimate_parsing.screening_preview_tail_pages')
                            ->label('Страниц превью PDF (конец)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10)
                            ->required(),
                        TextInput::make('estimate_parsing.screening_excel_preview_head_rows')
                            ->label('Строк превью Excel (начало)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(100)
                            ->required(),
                        TextInput::make('estimate_parsing.screening_excel_preview_tail_rows')
                            ->label('Строк превью Excel (конец)')
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(100)
                            ->required(),
                        TextInput::make('estimate_parsing.screening_confidence_low')
                            ->label('Нижний порог уверенности скрининга')
                            ->numeric()
                            ->minValue(0.05)
                            ->maxValue(0.95)
                            ->step(0.01)
                            ->required(),
                        TextInput::make('estimate_parsing.screening_confidence_high')
                            ->label('Верхний порог уверенности скрининга')
                            ->numeric()
                            ->minValue(0.06)
                            ->maxValue(0.99)
                            ->step(0.01)
                            ->required(),
                        Toggle::make('estimate_parsing.deterministic_native_enabled')
                            ->label('Track 1: нативные форматы (.gsfx/.gge/.arps, $0)'),
                        Toggle::make('estimate_parsing.hybrid_excel_mapper_enabled')
                            ->label('Track 2a: гибридный маппер Excel'),
                        Toggle::make('estimate_parsing.enable_content_hash_reuse')
                            ->label('Повторное использование по content_hash'),
                        Toggle::make('estimate_parsing.enable_sibling_format_dedup')
                            ->label('Кросс-форматная дедупликация в архиве'),
                    ])
                    ->columns(2),
                Section::make('Окна, вложения и Vision')
                    ->schema([
                        TextInput::make('estimate_parsing.api_window_pages')
                            ->label('Размер окна Direct API (страниц)')
                            ->numeric()
                            ->integer()
                            ->minValue(3)
                            ->maxValue(30)
                            ->required(),
                        TextInput::make('estimate_parsing.api_window_overlap_pages')
                            ->label('Перекрытие окон (страниц)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(3)
                            ->required(),
                        TextInput::make('estimate_parsing.attached_dialogue_max_pages')
                            ->label('Порог резки PDF перед AgentHub (страниц)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(500)
                            ->required(),
                        TextInput::make('estimate_parsing.max_estimates_per_document')
                            ->label('Макс. смет в одном томе')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(100)
                            ->required(),
                        TextInput::make('estimate_parsing.pdf_vision_ocr_ratio_threshold')
                            ->label('Порог доли OCR-страниц для PDF Vision')
                            ->numeric()
                            ->minValue(0.05)
                            ->maxValue(1.0)
                            ->step(0.01)
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('НДС, УСН, допуски арифметики и re-ask')
                    ->schema([
                        TextInput::make('estimate_parsing.default_vat_rate')
                            ->label('Базовая ставка НДС (доля, напр. 0.22)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(0.30)
                            ->step(0.01)
                            ->required(),
                        TagsInput::make('estimate_parsing.allowed_vat_rates')
                            ->label('Допустимые ставки НДС (список долей)')
                            ->helperText('Например: 0.22, 0.20, 0.10, 0.07, 0.05, 0.00')
                            ->splitKeys([',', ' '])
                            ->required(),
                        TextInput::make('estimate_parsing.usn_compensation_nr_share')
                            ->label('Доля материалов в НР для УСН (BCMath)')
                            ->regex('/^0\.\d{1,6}$/')
                            ->required(),
                        TextInput::make('estimate_parsing.usn_compensation_sp_share')
                            ->label('Доля материалов в СП для УСН (BCMath)')
                            ->regex('/^0\.\d{1,6}$/')
                            ->required(),
                        TextInput::make('estimate_parsing.usn_input_vat_rate')
                            ->label('Ставка входного НДС для компенсации УСН (BCMath)')
                            ->regex('/^0\.\d{1,4}$/')
                            ->required(),
                        Select::make('estimate_parsing.nr_sp_rate_rounding_mode')
                            ->label('Режим округления НР/СП')
                            ->options([
                                'auto' => 'auto (3-гипотезный автодетектор)',
                                'integer' => 'integer (до целых)',
                                'two_decimals' => 'two_decimals (2 знака)',
                                'unrounded' => 'unrounded (без округления)',
                            ])
                            ->required(),
                        TextInput::make('estimate_parsing.line_rounding_tolerance_rub')
                            ->label('Абсолютный допуск строки (руб., BCMath)')
                            ->regex('/^\d+(\.\d{1,4})?$/')
                            ->required(),
                        TextInput::make('estimate_parsing.line_rounding_tolerance_pct')
                            ->label('Относительный допуск строки (доля)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(0.05)
                            ->step(0.0001)
                            ->required(),
                        TextInput::make('estimate_parsing.section_tolerance_pct')
                            ->label('Относительный допуск раздела (доля)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(0.05)
                            ->step(0.0001)
                            ->required(),
                        Toggle::make('estimate_parsing.legacy_whole_ruble_mode')
                            ->label('Режим архивных смет (допуск 1.00 руб.)'),
                        TextInput::make('estimate_parsing.max_reasks_per_document')
                            ->label('Макс. число re-ask на документ')
                            ->helperText('0 — без повторных запросов, 1 — один ремонтный запрос на документ.')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(EstimateParsingSettings::MAX_REASKS_PER_DOCUMENT_CEILING)
                            ->required(),
                        TextInput::make('estimate_parsing.reask_budget_cap_ratio')
                            ->label('Бюджетный потолок re-ask (доля)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(1.0)
                            ->step(0.01)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    private function documentAcquisitionTab(): Tab
    {
        return Tab::make('Скачивание и архивы')
            ->id('document_acquisition')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->schema([
                Section::make('Транспорт ЕИС и Desktop Worker')
                    ->schema([
                        Select::make('document_acquisition.eis_download_transport_mode')
                            ->label('Режим транспорта ЕИС')
                            ->options([
                                'http_then_browser_fallback' => 'HTTP → fallback на desktop-worker',
                                'http_only' => 'Только HTTP',
                                'browser_only' => 'Только desktop-worker (браузер)',
                            ])
                            ->required(),
                        TextInput::make('document_acquisition.eis_download_route_profile')
                            ->label('Профиль маршрута Proxyma (route_profile)')
                            ->maxLength(128)
                            ->required(),
                        TextInput::make('document_acquisition.eis_http_failures_before_browser_fallback')
                            ->label('Порог HTTP-сбоев перед браузерным fallback')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(10)
                            ->required(),
                        Toggle::make('document_acquisition.eis_anubis_immediate_browser_fallback')
                            ->label('Мгновенная эскалация в desktop-worker при Anubis PoW'),
                        TextInput::make('document_acquisition.desktop_download_lease_seconds')
                            ->label('Lease-таймаут задачи desktop-worker (сек)')
                            ->numeric()
                            ->integer()
                            ->minValue(60)
                            ->maxValue(600)
                            ->required(),
                        TextInput::make('document_acquisition.download_max_mb')
                            ->label('Макс. размер скачиваемого файла (МиБ)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(1024)
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('Лимиты распаковки архивов и OCR')
                    ->schema([
                        TextInput::make('document_acquisition.archive_max_depth')
                            ->label('Макс. глубина вложенности архивов')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(5)
                            ->required(),
                        TextInput::make('document_acquisition.archive_max_files')
                            ->label('Макс. файлов в архиве')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(2000)
                            ->required(),
                        TextInput::make('document_acquisition.archive_max_total_mb')
                            ->label('Макс. распакованный объём (МиБ)')
                            ->numeric()
                            ->integer()
                            ->minValue(50)
                            ->maxValue(2048)
                            ->required(),
                        TextInput::make('document_acquisition.archive_max_entry_mb')
                            ->label('Макс. размер 1 файла в архиве (МиБ)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(512)
                            ->required(),
                        TextInput::make('document_acquisition.archive_max_ratio')
                            ->label('Макс. коэффициент сжатия (anti-zipbomb)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(500)
                            ->required(),
                        TextInput::make('document_acquisition.archive_max_path_length')
                            ->label('Макс. длина пути внутри архива')
                            ->numeric()
                            ->integer()
                            ->minValue(64)
                            ->maxValue(1024)
                            ->required(),
                        TextInput::make('document_acquisition.prepare_max_ocr_pages')
                            ->label('Потолок OCR-страниц')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(1000)
                            ->required(),
                        TextInput::make('document_acquisition.prepare_ocr_languages')
                            ->label('Языки Tesseract')
                            ->minLength(2)
                            ->maxLength(64)
                            ->required(),
                        TextInput::make('document_acquisition.prepare_artifact_max_bytes')
                            ->label('Лимит представления (байт)')
                            ->numeric()
                            ->integer()
                            ->minValue(1048576)
                            ->maxValue(33554432)
                            ->required(),
                        TextInput::make('document_acquisition.prepare_quality_threshold')
                            ->label('Порог качества PDF-текста (доля)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(1.0)
                            ->step(0.01)
                            ->required(),
                        TagsInput::make('document_acquisition.skip_extensions')
                            ->label('Игнорируемые расширения')
                            ->splitKeys([',', ' ']),
                        TagsInput::make('document_acquisition.skip_filename_patterns')
                            ->label('Игнорируемые шаблоны имён файлов')
                            ->splitKeys([',']),
                    ])
                    ->columns(2),
            ]);
    }

    private function budgetLimitsTab(): Tab
    {
        return Tab::make('Бюджет и лимиты')
            ->id('budget_limits')
            ->icon(Heroicon::OutlinedBanknotes)
            ->schema([
                Section::make('Финансовые лимиты и экспозиция (BCMath USD)')
                    ->schema([
                        TextInput::make('budget_limits.global_daily_spend_cap_usd')
                            ->label('Глобальный суточный потолок (USD)')
                            ->regex('/^\d+(\.\d{1,4})?$/')
                            ->required(),
                        TextInput::make('budget_limits.max_cost_per_document_usd')
                            ->label('Макс. стоимость 1 документа (USD)')
                            ->regex('/^\d+(\.\d{1,4})?$/')
                            ->required(),
                        TextInput::make('budget_limits.unknown_exposure_cap_usd')
                            ->label('Порог unknown-экспозиции на аккаунт (USD)')
                            ->helperText('Блокирует новые вызовы только на затронутом (account_id, currency) при достижении порога.')
                            ->regex('/^\d+(\.\d{1,4})?$/')
                            ->required(),
                        TextInput::make('budget_limits.low_balance_warn_usd')
                            ->label('Предупреждение низкого остатка (USD)')
                            ->regex('/^\d+(\.\d{1,4})?$/')
                            ->required(),
                        TextInput::make('budget_limits.low_balance_critical_usd')
                            ->label('Критический порог остатка (USD)')
                            ->regex('/^\d+(\.\d{1,4})?$/')
                            ->required(),
                        Toggle::make('budget_limits.gemini_prepay_auto_pause_on_402')
                            ->label('Автопауза billing_group_id при HTTP 402 Gemini Prepay'),
                        Select::make('budget_limits.openai_data_residency_multiplier')
                            ->label('Множитель OpenAI Data Residency')
                            ->options([
                                '1.0' => '1.0× (Стандарт)',
                                '1.1' => '1.1× (+10% US/EU Data Residency)',
                            ])
                            ->required(),
                        TextInput::make('budget_limits.usd_to_rub_rate')
                            ->label('Курс USD → RUB для отчётов')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(1000)
                            ->step(0.1)
                            ->required(),
                        TextInput::make('budget_limits.billing_reconcile_drift_warn_pct')
                            ->label('Порог расхождения биллинга (%)')
                            ->numeric()
                            ->minValue(0.5)
                            ->maxValue(50.0)
                            ->step(0.1)
                            ->required(),
                        TextInput::make('budget_limits.receipt_retention_days')
                            ->label('Хранение чеков ReceiptStore (дней)')
                            ->numeric()
                            ->integer()
                            ->minValue(14)
                            ->maxValue(365)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    private function alertingDiagnosticsTab(): Tab
    {
        return Tab::make('Алерты и диагностика')
            ->id('alerting_diagnostics')
            ->icon(Heroicon::OutlinedBellAlert)
            ->schema([
                Section::make('Telegram и дедупликация')
                    ->schema([
                        Toggle::make('alerting_diagnostics.telegram_alerts_enabled')
                            ->label('Включить Telegram-алерты'),
                        TextInput::make('alerting_diagnostics.alert_antispam_minutes')
                            ->label('Окно дедупликации алертов (мин)')
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(1440)
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('Пороги зависания, очередей и качества')
                    ->schema([
                        TextInput::make('alerting_diagnostics.analysis_stuck_minutes')
                            ->label('Зависание скрининга (мин)')
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(240)
                            ->required(),
                        TextInput::make('alerting_diagnostics.checkpoint_stuck_minutes')
                            ->label('Зависание чекпоинта extraction (мин)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(360)
                            ->required(),
                        TextInput::make('alerting_diagnostics.document_stuck_minutes')
                            ->label('Зависание документа (мин)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(720)
                            ->required(),
                        TextInput::make('alerting_diagnostics.backlog_threshold')
                            ->label('Порог роста backlog (задач)')
                            ->numeric()
                            ->integer()
                            ->minValue(10)
                            ->maxValue(10000)
                            ->required(),
                        TextInput::make('alerting_diagnostics.failure_rate_window_hours')
                            ->label('Окно расчёта доли ошибок (часов)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(24)
                            ->required(),
                        TextInput::make('alerting_diagnostics.failure_rate_threshold_percent')
                            ->label('Порог доли ошибок (%)')
                            ->numeric()
                            ->minValue(5)
                            ->maxValue(100)
                            ->step(0.5)
                            ->required(),
                        TextInput::make('alerting_diagnostics.no_completions_minutes')
                            ->label('Простой без завершений при backlog (мин)')
                            ->numeric()
                            ->integer()
                            ->minValue(15)
                            ->maxValue(1440)
                            ->required(),
                        TextInput::make('alerting_diagnostics.model_eol_warn_days')
                            ->label('Предупреждение EOL моделей (дней)')
                            ->numeric()
                            ->integer()
                            ->minValue(7)
                            ->maxValue(180)
                            ->required(),
                        TextInput::make('alerting_diagnostics.ca_cert_expiry_warn_days')
                            ->label('Предупреждение срока НУЦ/CA (дней)')
                            ->numeric()
                            ->integer()
                            ->minValue(14)
                            ->maxValue(180)
                            ->required(),
                        TextInput::make('alerting_diagnostics.ca_cert_expiry_critical_days')
                            ->label('Критический порог срока НУЦ/CA (дней)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(179)
                            ->required(),
                        TextInput::make('alerting_diagnostics.quota_exhaustion_warn_percent')
                            ->label('Порог исчерпания 5h/7d квот (%)')
                            ->numeric()
                            ->integer()
                            ->minValue(50)
                            ->maxValue(99)
                            ->required(),
                        TextInput::make('alerting_diagnostics.unknown_spike_threshold')
                            ->label('Всплеск unknown за сутки')
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(500)
                            ->required(),
                        TextInput::make('alerting_diagnostics.unprocessable_spike_threshold')
                            ->label('Всплеск unprocessable за сутки')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(500)
                            ->required(),
                        TextInput::make('alerting_diagnostics.estimate_mismatch_threshold')
                            ->label('Всплеск расхождений арифметики смет')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(500)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    private function horizonCeilingHelper(string $supervisor): string
    {
        $maxProcesses = config("horizon.defaults.{$supervisor}.maxProcesses");
        if (! is_numeric($maxProcesses)) {
            return "Супервизор {$supervisor}: потолок maxProcesses не задан.";
        }

        $max = (int) $maxProcesses;
        $allowed = max(1, $max - 1);

        return "Потолок Horizon ({$supervisor}.maxProcesses = {$max}): допустимо ≤ {$allowed}.";
    }

    /** @return array<string, string> */
    private function triageModelOptions(): array
    {
        $options = app(TargetOptionsRepository::class)->activeModels()
            ->mapWithKeys(static fn (LlmModel $model): array => [
                $model->model_key => "{$model->model_key} — {$model->display_name}",
            ])
            ->all();

        $baseline = $this->originalState['llm_routing']['triage_model_key'] ?? null;
        if (is_string($baseline) && $baseline !== '' && ! array_key_exists($baseline, $options)) {
            $options[$baseline] = $baseline;
        }

        return $options;
    }
}
