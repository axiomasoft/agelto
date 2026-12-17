<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\Execution\TargetOptionsRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\ExecutionTargetSnapshot;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\DirectAnalysisModels;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Shared AgentHub / ENV-profile / complexity-tier target selection fields & context resolver
 * used consistently across ViewDocument, ViewEstimate, and table Bulk Actions.
 */
final class AnalysisTargetFields
{
    /** @return array<string, array<string, string>> */
    public static function modelOptions(?string $search = null, int $limit = 50): array
    {
        $needle = is_string($search) ? trim($search) : '';

        $local = [];
        foreach (app(AnalysisProviderConnections::class)->profileOptions() as $key => $label) {
            if ($needle !== '' && mb_stripos($label, $needle) === false && mb_stripos((string) $key, $needle) === false) {
                continue;
            }
            $local['profile:'.$key] = $label;
        }

        $remote = [];
        if (config('llm.agenthub.enabled') === true) {
            $pattern = $needle !== '' ? '%'.AdminPresentation::escapeLike($needle).'%' : null;
            $remote = app(TargetOptionsRepository::class)->remoteTargets($pattern, $limit)
                ->mapWithKeys(fn (ExecutionTarget $target): array => [
                    'agenthub:'.$target->id => self::formatTargetOption($target),
                ])->all();
        }

        $direct = array_filter(DirectAnalysisModels::options(), static fn (string $label): bool => $needle === '' || mb_stripos($label, $needle) !== false);

        return array_filter(['Модели по API' => $direct, 'Настроенные модели' => $local, 'AgentHub' => $remote]);
    }

    public static function modelOptionLabel(?string $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        [$source, $id] = array_pad(explode(':', $value, 2), 2, '');

        if ($source === 'direct') {
            return DirectAnalysisModels::options()[$value] ?? null;
        }
        if ($source === 'profile') {
            return app(AnalysisProviderConnections::class)->profileOptions()[$id] ?? null;
        }

        if ($source !== 'agenthub' || config('llm.agenthub.enabled') !== true || ! Str::isUuid($id)) {
            return null;
        }

        $target = app(TargetOptionsRepository::class)->remoteTarget($id);

        return $target !== null ? self::formatTargetOption($target) : null;
    }

    public static function formatTargetPricingSuffix(ExecutionTarget $target): string
    {
        $pricing = $target->effectivePricing();
        $input = $pricing['input_per_million_usd'] ?? null;
        $output = $pricing['output_per_million_usd'] ?? null;

        return ($target->account?->billing_mode === 'metered_api') && is_string($input) && is_string($output)
            ? ' (≈ $'.$input.' вход / $'.$output.' выход за 1 млн токенов)'
            : '';
    }

    public static function formatTargetOption(ExecutionTarget $target): string
    {
        return ($target->model->display_name ?? $target->remote_model_id)
            .' · '.($target->account->label ?? $target->account_id)
            .' ('.($target->account->remote_connection_id ?? 'default').')'
            .self::formatTargetPricingSuffix($target);
    }

    /** @return list<string> */
    public static function effortsForModel(?string $model): array
    {
        if (! is_string($model) || ! str_starts_with($model, 'agenthub:')) {
            return [];
        }

        return self::effortsForTargetId(substr($model, strlen('agenthub:')));
    }

    /** @return list<string> */
    public static function effortsForTargetId(?string $targetId): array
    {
        if (! is_string($targetId) || ! Str::isUuid($targetId)) {
            return [];
        }

        $record = app(TargetOptionsRepository::class)->targetForEfforts($targetId);

        return $record?->effectiveAllowedEfforts() ?? [];
    }

    /**
     * Synchronized model + AgentHub effort + input mode fields (preserving `model` field name).
     *
     * @return list<Select>
     */
    public static function modelEffortModeFields(bool $required = true, bool $includeTierSelector = false): array
    {
        $isAgentHub = static fn (Get $get): bool => is_string($get('model')) && str_starts_with($get('model'), 'agenthub:');
        $efforts = static fn (Get $get): array => self::effortsForModel(is_string($get('model')) ? $get('model') : null);
        $usesExplicitModel = static fn (Get $get): bool => ! $includeTierSelector || ($get('target_mode') ?? 'model') === 'model';

        $fields = [];

        if ($includeTierSelector) {
            $fields[] = Select::make('target_mode')
                ->label('Способ выбора модели')
                ->placeholder('Выберите значение')
                ->selectablePlaceholder(false)
                ->default('model')
                ->required()
                ->live()
                ->hintIcon('heroicon-o-question-mark-circle', tooltip: self::targetModeTooltip())
                ->options([
                    'model' => 'Конкретная модель / AgentHub',
                    'tier' => 'По уровню сложности (SmartTargetResolver)',
                ])
                ->afterStateUpdated(function (Set $set): void {
                    $set('model', null);
                    $set('effort', null);
                });

            $fields[] = Select::make('complexity_tier')
                ->label('Целевой уровень сложности')
                ->placeholder('Выберите значение')
                ->visible(static fn (Get $get): bool => $get('target_mode') === 'tier')
                ->required(static fn (Get $get): bool => $get('target_mode') === 'tier')
                ->default(ComplexityTier::High->value)
                ->hintIcon('heroicon-o-question-mark-circle', tooltip: self::complexityTierTooltip())
                ->options([
                    ComplexityTier::Low->value => 'Низкая сложность (low)',
                    ComplexityTier::Medium->value => 'Средняя сложность (medium)',
                    ComplexityTier::High->value => 'Высокая сложность (high)',
                ]);
        }

        $fields[] = Select::make('model')
            ->label('Модель для анализа')
            ->placeholder('Выберите значение')
            ->searchable()
            ->optionsLimit(50)
            ->live()
            ->visible($usesExplicitModel)
            ->required(static fn (Get $get): bool => $required && $usesExplicitModel($get))
            ->options(fn (): array => self::modelOptions())
            ->getSearchResultsUsing(fn (string $search): array => self::modelOptions($search))
            ->getOptionLabelUsing(fn (?string $value): ?string => self::modelOptionLabel($value))
            ->afterStateUpdated(fn (Set $set) => $set('effort', null));

        $fields[] = Select::make('effort')
            ->label('Глубина анализа')
            ->visible(static fn (Get $get): bool => $usesExplicitModel($get) && $isAgentHub($get) && $efforts($get) !== [])
            ->placeholder('По умолчанию для модели')
            ->hintIcon('heroicon-o-question-mark-circle', tooltip: self::effortTooltip())
            ->options(static function (Get $get) use ($efforts): array {
                $allowed = $efforts($get);

                return $allowed === [] ? [] : array_combine($allowed, $allowed);
            });

        $fields[] = Select::make('mode')
            ->label('Режим')
            ->placeholder('Выберите значение')
            ->visible(static fn (Get $get): bool => $usesExplicitModel($get) && $isAgentHub($get))
            ->required(static fn (Get $get): bool => $usesExplicitModel($get) && $isAgentHub($get))
            ->default(AnalysisInputMode::AttachedDocumentDialogue->value)
            ->hintIcon('heroicon-o-question-mark-circle', tooltip: self::modeTooltip())
            ->options([
                AnalysisInputMode::AttachedDocumentDialogue->value => 'Диалог с исходным документом',
                AnalysisInputMode::WindowedStructured->value => 'Оконный разбор',
            ]);

        return $fields;
    }

    public static function targetModeTooltip(): string
    {
        return '«Конкретная модель / AgentHub» — ручной выбор модели. «По уровню сложности» — автоматический подбор доступной модели нужного тира с учётом квот и отказоустойчивости.';
    }

    public static function complexityTierTooltip(): string
    {
        return "Автовыбор модели через SmartTargetResolver по уровню сложности:\n"
            ."• low — простые однолистные сметы;\n"
            ."• medium — типовые сметы средней сложности;\n"
            .'• high — сложные, многораздельные или проблемные документы.';
    }

    public static function effortTooltip(): string
    {
        return 'Глубина рассуждений (reasoning effort) модели: выше значение — тщательнее проверка сметы, но дольше и дороже запрос. Оставьте «По умолчанию для модели», если усиленный режим не нужен.';
    }

    public static function modeTooltip(): string
    {
        return "Способ передачи документа в модель:\n"
            ."• Диалог с исходным документом — передаёт модели исходный файл (Excel/PDF) целиком в одном диалоге; лучше сохраняет структуру разделов, формулы и итоги.\n"
            .'• Оконный разбор — делит извлечённые строки таблицы на отдельные фрагменты (окна) со строгой JSON-схемой; подходит для очень больших документов или моделей без поддержки вложений.';
    }

    /**
     * Resolves a PinnedLlmContext from form submission data (`model`/`effort`/`mode` or `complexity_tier`).
     *
     * @param  array<mixed>  $data
     */
    public static function resolveContext(array $data): PinnedLlmContext
    {
        if (($data['target_mode'] ?? 'model') === 'tier') {
            $rawTier = $data['complexity_tier'] ?? ComplexityTier::High->value;
            $tier = is_string($rawTier) ? ComplexityTier::tryFrom($rawTier) : null;
            if ($tier === null) {
                throw new InvalidArgumentException('Выберите допустимый уровень сложности.');
            }

            $resolved = app(SmartTargetResolver::class)->resolve(new TargetSelectionRequest(
                docType: 'estimate',
                purpose: TaskPurpose::AttachedFull,
                tier: $tier,
            ));
            if ($resolved instanceof AllTargetsExhausted) {
                $resolved = app(SmartTargetResolver::class)->resolve(new TargetSelectionRequest(
                    docType: 'estimate',
                    purpose: TaskPurpose::Rows,
                    tier: $tier,
                ));
            }

            if ($resolved instanceof AllTargetsExhausted) {
                throw new InvalidArgumentException('Нет доступных моделей для выбранного уровня сложности.');
            }

            return AnalysisContextFactory::fromTarget($resolved);
        }

        $model = $data['model'] ?? null;
        if (! is_string($model) || $model === '') {
            throw new InvalidArgumentException('Выберите доступную модель.');
        }

        [$source, $id] = array_pad(explode(':', $model, 2), 2, '');
        if ($source === 'direct') {
            return DirectAnalysisModels::resolve($model);
        }
        if ($source === 'profile') {
            return app(AnalysisProviderConnections::class)->named($id)->context;
        }

        if ($source !== 'agenthub' || config('llm.agenthub.enabled') !== true || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Выберите доступную модель.');
        }

        $rawEffort = $data['effort'] ?? null;
        $effort = is_string($rawEffort) && $rawEffort !== '' ? $rawEffort : null;

        $rawMode = $data['mode'] ?? AnalysisInputMode::WindowedStructured->value;
        $mode = is_string($rawMode) ? AnalysisInputMode::tryFrom($rawMode) : null;
        if ($mode === null) {
            throw new InvalidArgumentException('Выберите допустимый режим анализа.');
        }

        $attached = $mode === AnalysisInputMode::AttachedDocumentDialogue;
        $contract = $attached ? AttachedEstimateContract::snapshot() : [];
        $target = ExecutionTargetSnapshot::select(app(ExecutionTargetRepository::class)->selectable($id), effort: $effort, attached: $attached);
        $connection = AgeltoAgentHubConnection::configured($target->connectionId);

        return $target->context($connection->account, $connection->origin, $mode->value, $contract);
    }
}
