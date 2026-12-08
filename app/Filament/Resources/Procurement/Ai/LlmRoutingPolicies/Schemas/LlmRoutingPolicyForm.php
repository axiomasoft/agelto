<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Schemas;

use App\Enums\Llm\ComplexityTier;
use App\Filament\Resources\Procurement\Ai\LlmModels\Schemas\LlmModelForm;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Models\Llm\LlmRoutingPolicy;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;

final class LlmRoutingPolicyForm
{
    public const array DOCUMENT_TYPES = [
        'any' => 'Любой тип документа',
        'estimate' => 'Смета',
        'tech_spec' => 'Техническое задание',
        'contract_draft' => 'Проект договора',
        'protocol' => 'Протокол',
        'unknown' => 'Не определён',
    ];

    public const array PURPOSES = [
        'screening' => 'Скрининг',
        'column_mapper' => 'Маппер колонок (Excel)',
        'discovery' => 'Поиск структуры (Discovery)',
        'extraction' => 'Извлечение сметы',
        'repair' => 'Доизвлечение / ремонт (Repair)',
        'audit' => 'Аудит',
    ];

    public const array EXECUTION_VIA = [
        'agenthub_cli' => 'AgentHub CLI (подписка)',
        'agenthub_api' => 'AgentHub API',
        'direct_api' => 'Direct API',
    ];

    public const array INPUT_MODES = [
        'windowed_structured' => 'Окна structured (Direct API)',
        'attached_document_dialogue' => 'Вложение файла (AgentHub)',
        'whole_pdf_interactions' => 'Целый PDF (Gemini 4 Interactions / Files)',
        'hybrid_mapper' => 'Гибридный маппер (Excel)',
    ];

    public const array SERVICE_TIERS = [
        'standard' => 'Standard (1.0×)',
        'bg_2h' => 'Background 2h (0.7×)',
        'bg_8h' => 'Background 8h (0.6×)',
        'batch' => 'Batch (0.5×)',
        'flex' => 'Flex',
        'priority' => 'Priority',
    ];

    /** @return array<string, string> */
    public static function complexityTierOptions(): array
    {
        $options = [];
        foreach (ComplexityTier::cases() as $tier) {
            $options[$tier->value] = $tier->label();
        }

        return $options;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Область применения и приоритет')
                    ->description('SmartTargetResolver перебирает активные политики по возрастанию приоритета (0 — первый кандидат).')
                    ->schema([
                        Select::make('document_type')
                            ->label('Тип документа')
                            ->options(self::DOCUMENT_TYPES)
                            ->default('estimate')
                            ->required(),
                        Select::make('purpose')
                            ->label('Назначение (purpose)')
                            ->options(self::PURPOSES)
                            ->required(),
                        Select::make('complexity_tier')
                            ->label('Тир сложности')
                            ->options(self::complexityTierOptions())
                            ->default(ComplexityTier::Any->value)
                            ->required(),
                        TextInput::make('priority')
                            ->label('Приоритет (меньше = выше)')
                            ->numeric()
                            ->integer()
                            ->default(0)
                            ->required()
                            ->rules([
                                static fn (Get $get, ?LlmRoutingPolicy $record): mixed => Rule::unique('llm_routing_policies', 'priority')
                                    ->where(static function (QueryBuilder $query) use ($get): QueryBuilder {
                                        $docType = is_scalar($get('document_type')) ? (string) $get('document_type') : '';
                                        $purpose = is_scalar($get('purpose')) ? (string) $get('purpose') : '';
                                        $tier = is_scalar($get('complexity_tier')) ? (string) $get('complexity_tier') : '';

                                        return $query
                                            ->where('document_type', $docType)
                                            ->where('purpose', $purpose)
                                            ->where('complexity_tier', $tier);
                                    })
                                    ->ignore($record?->id),
                            ]),
                        Toggle::make('is_active')
                            ->label('Политика активна')
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),

                Section::make('Модель, канал и режим вызова')
                    ->schema([
                        Select::make('model_id')
                            ->label('Модель ИИ')
                            ->options(static function (?LlmRoutingPolicy $record): array {
                                $query = LlmModel::query()
                                    ->where('is_active', true);

                                if ($record !== null) {
                                    $query->orWhere('id', $record->model_id);
                                }

                                return $query
                                    ->orderBy('sort_order')
                                    ->orderBy('model_key')
                                    ->get(['id', 'model_key', 'display_name'])
                                    ->mapWithKeys(static fn (LlmModel $model): array => [
                                        $model->id => "{$model->model_key} — {$model->display_name}",
                                    ])
                                    ->all();
                            })
                            ->searchable()
                            ->live()
                            ->required(),
                        Select::make('preferred_execution_via')
                            ->label('Предпочтительный канал')
                            ->options(self::EXECUTION_VIA)
                            ->placeholder('Любой доступный канал')
                            ->nullable(),
                        Select::make('pinned_account_id')
                            ->label('Закреплённый аккаунт (опционально)')
                            ->options(static fn (): array => LlmAccount::query()
                                ->orderBy('label')
                                ->pluck('label', 'id')
                                ->all())
                            ->searchable()
                            ->placeholder('Автовыбор по квотам и балансу')
                            ->nullable(),
                        Select::make('input_mode')
                            ->label('Режим подачи входа (input_mode)')
                            ->options(self::INPUT_MODES)
                            ->default('windowed_structured')
                            ->required(),
                        Select::make('service_tier')
                            ->label('Тарифный режим (service_tier)')
                            ->options(self::SERVICE_TIERS)
                            ->default('standard')
                            ->required(),
                        Select::make('effort')
                            ->label('Уровень рассуждения (effort)')
                            ->options(static function (Get $get): array {
                                $modelId = $get('model_id');
                                if (! is_numeric($modelId)) {
                                    return LlmModelForm::EFFORTS;
                                }

                                $model = LlmModel::query()->find((int) $modelId);
                                if ($model === null || $model->allowed_efforts === []) {
                                    return LlmModelForm::EFFORTS;
                                }

                                $options = [];
                                foreach ($model->allowed_efforts as $allowed) {
                                    $options[$allowed] = $allowed;
                                }

                                return $options;
                            })
                            ->placeholder('По умолчанию модели')
                            ->nullable()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if ($value === null || $value === '') {
                                        return;
                                    }

                                    $modelId = $get('model_id');
                                    if (! is_numeric($modelId)) {
                                        return;
                                    }

                                    $model = LlmModel::query()->find((int) $modelId);
                                    if ($model === null) {
                                        return;
                                    }

                                    if (! is_scalar($value)) {
                                        return;
                                    }

                                    $effort = (string) $value;
                                    if (! in_array($effort, $model->allowed_efforts, true)) {
                                        $allowed = implode(', ', $model->allowed_efforts);
                                        $fail("Уровень effort «{$effort}» не поддерживается моделью {$model->model_key} (допустимо: {$allowed}).");
                                    }
                                },
                            ]),
                    ])
                    ->columns(2),

                Section::make('Ограничения страниц, бюджета и Vision')
                    ->schema([
                        TextInput::make('min_pages')
                            ->label('Мин. страниц')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('max_pages')
                            ->label('Макс. страниц')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $minPages = $get('min_pages');
                                    if (is_numeric($minPages) && is_numeric($value) && (int) $value < (int) $minPages) {
                                        $fail('Макс. страниц должно быть больше или равно мин. страниц.');
                                    }
                                },
                            ]),
                        TextInput::make('max_output_tokens')
                            ->label('Макс. выходных токенов')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('max_cost_usd_micros')
                            ->label('Лимит стоимости вызова (microUSD)')
                            ->helperText('1 USD = 1 000 000 microUSD (например, 1500000 = $1.50).')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        Toggle::make('requires_raw_pdf_vision')
                            ->label('Требуется Native PDF Vision')
                            ->default(false)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
