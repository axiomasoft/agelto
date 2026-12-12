<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Repositories\Procurement\Process\Authority\LaneSettingsRepository;
use App\Services\Procurement\Process\Policy\ProcessLaneSettingsSynchronizer;
use App\Settings\AgeltoSettings;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\LlmRoutingSettings;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Загружает и атомарно сохраняет все группы `AgeltoSettings` (`prc_settings`)
 * с оптимистичным сравнением baseline, блокировкой Process-lane синхронизации
 * и перемаппингом ошибок валидации на пути формы Filament.
 */
final readonly class SavePipelineSettingsAction
{
    public function __construct(private LaneSettingsRepository $locks = new LaneSettingsRepository) {}

    /** @var array<string, class-string<AgeltoSettings>> */
    public const array SETTINGS_CLASSES = [
        'pipeline_concurrency' => PipelineConcurrencySettings::class,
        'llm_routing' => LlmRoutingSettings::class,
        'estimate_parsing' => EstimateParsingSettings::class,
        'document_acquisition' => DocumentAcquisitionSettings::class,
        'budget_limits' => BudgetAndLimitsSettings::class,
        'alerting_diagnostics' => AlertingAndDiagnosticsSettings::class,
    ];

    /** @return array<string, array<string, mixed>> */
    public function loadState(bool $forgetCached = false): array
    {
        if ($forgetCached) {
            $this->forgetInstances();
        }

        /** @var array<string, array<string, mixed>> $state */
        $state = [];
        foreach (self::SETTINGS_CLASSES as $group => $class) {
            $settings = app($class);
            /** @var array<string, mixed> $values */
            $values = $settings->toArray();

            if ($group === 'estimate_parsing' && is_array($values['allowed_vat_rates'] ?? null)) {
                $values['allowed_vat_rates'] = array_values(array_map(
                    static function (mixed $rate): string {
                        if (is_string($rate)) {
                            return trim($rate);
                        }
                        if (is_int($rate) || is_float($rate)) {
                            $float = (float) $rate;
                            if (is_finite($float)) {
                                $encoded = json_encode($float, JSON_PRESERVE_ZERO_FRACTION);
                                if (is_string($encoded)) {
                                    return $encoded;
                                }
                            }

                            return (string) $float;
                        }

                        return is_scalar($rate) ? (string) $rate : '';
                    },
                    $values['allowed_vat_rates'],
                ));
            }

            $state[$group] = $values;
        }

        return $state;
    }

    /**
     * @param  array<string, array<string, mixed>>  $state
     * @param  array<string, array<string, mixed>>  $originalState
     * @return array{saved_groups: list<string>, changes: array<string, array<string, array{from: mixed, to: mixed}>>}
     */
    public function save(array $state, array $originalState): array
    {
        /** @var list<string> $changedGroups */
        $changedGroups = [];
        /** @var array<string, array<string, array{from: mixed, to: mixed}>> $auditChanges */
        $auditChanges = [];

        try {
            DB::transaction(function () use ($state, $originalState, &$changedGroups, &$auditChanges): void {
                ProcessLaneSettingsSynchronizer::acquireTransactionLock();
                $this->locks->lockSettingsGroups(array_keys(self::SETTINGS_CLASSES));

                $instances = [];
                $dirtyGroups = [];

                foreach (self::SETTINGS_CLASSES as $group => $class) {
                    app()->forgetInstance($class);
                    $settings = app($class);
                    $instances[$group] = $settings;

                    $groupInput = $state[$group] ?? [];
                    $groupBaseline = $originalState[$group] ?? [];
                    $groupDiff = $this->applyGroupState($group, $settings, $groupInput, $groupBaseline);

                    if ($groupDiff !== []) {
                        $dirtyGroups[] = $group;
                        $auditChanges[$group] = $groupDiff;
                    }
                }

                // Всегда валидируем и синхронизируем пул, если изменены настройки параллелизма
                // либо оператор повторно подтвердил форму без изменений (проверка потолка Horizon).
                if ($dirtyGroups === []) {
                    $dirtyGroups = ['pipeline_concurrency'];
                }

                foreach ($dirtyGroups as $group) {
                    try {
                        $instances[$group]->save();
                        $changedGroups[] = $group;
                    } catch (ValidationException $exception) {
                        throw $this->remapValidationException($group, $exception);
                    }
                }
            });
        } finally {
            $this->forgetInstances();
        }

        return [
            'saved_groups' => $changedGroups,
            'changes' => $auditChanges,
        ];
    }

    private function forgetInstances(): void
    {
        foreach (self::SETTINGS_CLASSES as $class) {
            app()->forgetInstance($class);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $baselineGroup
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function applyGroupState(string $group, AgeltoSettings $settings, array $input, array $baselineGroup): array
    {
        $changes = [];

        foreach (array_keys($settings::rules()) as $property) {
            if (str_contains($property, '.')) {
                continue;
            }
            if (! array_key_exists($property, $input)) {
                continue;
            }

            $reflection = new ReflectionProperty($settings, $property);
            $current = $settings->{$property};
            $next = $this->coerceValue($reflection, $property, $input[$property]);
            $baseline = array_key_exists($property, $baselineGroup)
                ? $this->coerceValue($reflection, $property, $baselineGroup[$property])
                : $current;

            if ($next === $baseline) {
                continue;
            }

            if ($current !== $baseline && $current !== $next) {
                throw ValidationException::withMessages([
                    "data.{$group}.{$property}" => [
                        'Настройка была изменена другим оператором. Обновите страницу перед сохранением.',
                    ],
                ]);
            }

            if ($current !== $next) {
                $settings->{$property} = $next;
                $changes[$property] = ['from' => $current, 'to' => $next];
            }
        }

        return $changes;
    }

    private function coerceValue(ReflectionProperty $reflection, string $property, mixed $value): mixed
    {
        $type = $reflection->getType();
        if (! $type instanceof ReflectionNamedType) {
            return $value;
        }

        return match ($type->getName()) {
            'bool' => (bool) $value,
            'int' => is_numeric($value) ? (int) $value : $value,
            'float' => is_numeric($value) ? (float) $value : $value,
            'string' => is_scalar($value) ? trim((string) $value) : $value,
            'array' => $this->coerceArrayValue($property, $value),
            default => $value,
        };
    }

    /** @return list<mixed> */
    private function coerceArrayValue(string $property, mixed $value): array
    {
        $items = is_array($value) ? array_values($value) : [];

        if ($property === 'allowed_vat_rates') {
            return array_map(
                static fn (mixed $item): mixed => is_numeric($item) ? (float) $item : $item,
                $items,
            );
        }

        return array_values(array_filter(
            array_map(
                static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '',
                $items,
            ),
            static fn (string $item): bool => $item !== '',
        ));
    }

    private function remapValidationException(string $group, ValidationException $exception): ValidationException
    {
        /** @var array<string, list<string>> $mapped */
        $mapped = [];
        foreach ($exception->errors() as $field => $messages) {
            $baseField = explode('.', (string) $field)[0];
            $key = "data.{$group}.{$baseField}";
            $stringMessages = [];
            if (is_iterable($messages)) {
                foreach ($messages as $message) {
                    if (is_string($message)) {
                        $stringMessages[] = $message;
                    }
                }
            }
            $mapped[$key] = array_values(array_unique([
                ...($mapped[$key] ?? []),
                ...$stringMessages,
            ]));
        }

        return ValidationException::withMessages($mapped);
    }
}
