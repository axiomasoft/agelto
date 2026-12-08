<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Registries\Schemas;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Support\Json\RawJsonPayload;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use JsonException;
use stdClass;

class RegistryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Источник реестра')
                    ->description('Реестр принадлежит площадке и задаёт источник, из которого создаются задания сбора.')
                    ->schema([
                        TextInput::make('uuid')
                            ->label('Внутренний идентификатор')
                            ->hidden()
                            ->dehydrated(false),
                        Select::make('platform_id')
                            ->label('Площадка')
                            ->relationship('platform', 'name')
                            ->disabled(fn (?Model $record): bool => $record !== null)
                            ->dehydrated(fn (?Model $record): bool => $record === null)
                            ->required(fn (?Model $record): bool => $record === null),
                        TextInput::make('code')
                            ->label('Код реестра')
                            ->disabled(fn (?Model $record): bool => $record !== null)
                            ->dehydrated(fn (?Model $record): bool => $record === null)
                            ->helperText('Системный код реестра — изменение вручную недоступно.')
                            ->required(fn (?Model $record): bool => $record === null),
                        TextInput::make('name')
                            ->label('Название реестра')
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('Параметры реестра')
                    ->description('Технические настройки адаптера (включая вложенные card_url_templates и procedure_url_types). Изменяйте только при точной уверенности в формате параметров.')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Textarea::make('settings')
                            ->label('Дополнительные параметры (JSON)')
                            ->helperText('JSON-объект настроек адаптера; многоуровневые структуры сохраняются без потерь.')
                            ->rows(12)
                            ->extraAttributes(['class' => 'font-mono text-xs'])
                            ->default('{}')
                            ->formatStateUsing(static fn (mixed $state, ?Model $record): string => self::encodeSettings($state, $record))
                            ->dehydrateStateUsing(static fn (mixed $state): RawJsonPayload => self::dehydrateSettings($state))
                            ->rules([static fn (): Closure => self::validateSettingsRule()])
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function encodeSettings(mixed $state, ?Model $record = null): string
    {
        if (is_string($state)) {
            return $state !== '' ? $state : '{}';
        }

        if ($state instanceof RawJsonPayload) {
            return self::prettyPrintJsonObject($state->json);
        }

        if ($record instanceof Model && ! $record->isDirty('settings')) {
            $raw = $record->getRawOriginal('settings');
            if (is_string($raw) && trim($raw) !== '') {
                try {
                    $decoded = json_decode($raw, associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    if ($decoded instanceof stdClass) {
                        return self::prettyPrintJsonObject($raw);
                    }
                } catch (JsonException) {
                    // Fall back to hydrated attribute below.
                }
            }
        }

        if ($state instanceof stdClass) {
            $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) ? $encoded : '{}';
        }

        if (! is_array($state) || $state === []) {
            return '{}';
        }

        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '{}';
    }

    private static function dehydrateSettings(mixed $state): RawJsonPayload
    {
        if ($state instanceof RawJsonPayload) {
            return $state;
        }

        if ($state instanceof stdClass) {
            $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return new RawJsonPayload($encoded);
        }

        if (is_array($state)) {
            if ($state === [] || array_is_list($state)) {
                return new RawJsonPayload('{}');
            }

            try {
                $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $decoded = json_decode($encoded, associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

                return $decoded instanceof stdClass ? new RawJsonPayload($encoded) : new RawJsonPayload('{}');
            } catch (JsonException) {
                return new RawJsonPayload('{}');
            }
        }

        if (! is_string($state)) {
            return new RawJsonPayload('{}');
        }

        $trimmed = trim($state);
        if ($trimmed === '') {
            return new RawJsonPayload('{}');
        }

        try {
            $decoded = json_decode($trimmed, associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return new RawJsonPayload('{}');
        }

        return $decoded instanceof stdClass ? new RawJsonPayload($trimmed) : new RawJsonPayload('{}');
    }

    private static function prettyPrintJsonObject(string $json): string
    {
        $length = strlen($json);
        $out = '';
        $indent = 0;
        $i = 0;

        while ($i < $length) {
            $char = $json[$i];

            if ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\r") {
                $i++;

                continue;
            }

            if ($char === '"') {
                $start = $i;
                $i++;
                while ($i < $length) {
                    if ($json[$i] === '\\') {
                        $i += 2;

                        continue;
                    }
                    if ($json[$i] === '"') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $out .= substr($json, $start, $i - $start);

                continue;
            }

            if ($char === '{' || $char === '[') {
                $closing = $char === '{' ? '}' : ']';
                $j = $i + 1;
                while ($j < $length && ($json[$j] === ' ' || $json[$j] === "\t" || $json[$j] === "\n" || $json[$j] === "\r")) {
                    $j++;
                }
                if ($j < $length && $json[$j] === $closing) {
                    $out .= $char.$closing;
                    $i = $j + 1;

                    continue;
                }

                $indent++;
                $out .= $char."\n".str_repeat('    ', $indent);
                $i++;

                continue;
            }

            if ($char === '}' || $char === ']') {
                $indent = max(0, $indent - 1);
                $out .= "\n".str_repeat('    ', $indent).$char;
                $i++;

                continue;
            }

            if ($char === ',') {
                $out .= ",\n".str_repeat('    ', $indent);
                $i++;

                continue;
            }

            if ($char === ':') {
                $out .= ': ';
                $i++;

                continue;
            }

            $start = $i;
            while ($i < $length && ! in_array($json[$i], [' ', "\t", "\n", "\r", ',', ':', '}', ']'], true)) {
                $i++;
            }
            $out .= substr($json, $start, $i - $start);
        }

        return $out !== '' ? $out : '{}';
    }

    /** @return Closure(string, mixed, Closure(string): mixed): void */
    private static function validateSettingsRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if ($value instanceof RawJsonPayload) {
                $value = $value->json;
            }

            if ($value instanceof stdClass) {
                $decoded = $value;
            } elseif (is_array($value)) {
                if (array_is_list($value)) {
                    $fail('Настройки реестра должны быть JSON-объектом.');

                    return;
                }

                try {
                    $decoded = json_decode(json_encode($value, JSON_THROW_ON_ERROR), associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                } catch (JsonException) {
                    $fail('Поле настроек должно содержать валидный JSON.');

                    return;
                }
            } elseif (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed === '') {
                    return;
                }

                try {
                    $decoded = json_decode($trimmed, associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                } catch (JsonException) {
                    $fail('Поле настроек должно содержать валидный JSON.');

                    return;
                }
            } else {
                $fail('Поле настроек должно содержать JSON-объект.');

                return;
            }

            if (! $decoded instanceof stdClass) {
                $fail('Настройки реестра должны быть JSON-объектом.');

                return;
            }

            $templates = $decoded->card_url_templates ?? null;
            if ($templates === null) {
                return;
            }

            if (! $templates instanceof stdClass) {
                $fail('Параметр card_url_templates должен быть объектом.');

                return;
            }

            foreach (get_object_vars($templates) as $procedureKey => $tabs) {
                if (! $tabs instanceof stdClass) {
                    $fail('Каждый раздел card_url_templates должен быть объектом URL-шаблонов.');

                    return;
                }

                foreach (get_object_vars($tabs) as $tab => $template) {
                    if ($template === null) {
                        continue;
                    }

                    if (! is_string($template) || trim($template) === '') {
                        $fail('Каждый не-null шаблон в card_url_templates должен быть непустой строкой URL.');

                        return;
                    }

                    if (substr_count($template, '{regNumber}') !== 1) {
                        $fail("Шаблон card_url_templates.{$procedureKey}.{$tab} должен содержать плейсхолдер {regNumber}.");

                        return;
                    }

                    $candidate = str_replace('{regNumber}', '0000000000000000000', $template);

                    if (preg_match('/\{[^}]*\}/', $candidate) === 1 || str_contains($candidate, '{') || str_contains($candidate, '}')) {
                        $fail("Шаблон card_url_templates.{$procedureKey}.{$tab} содержит неподдерживаемые плейсхолдеры.");

                        return;
                    }

                    try {
                        new SafeUrl($candidate);
                    } catch (InvalidArgumentException) {
                        $fail("Некорректный URL-шаблон в card_url_templates.{$procedureKey}.{$tab}.");

                        return;
                    }
                }
            }
        };
    }
}
