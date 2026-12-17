<?php

declare(strict_types=1);

namespace App\Filament\Platforms\Eis;

use App\Dto\Platforms\Eis\EisPolicy;
use App\Enums\Procurement\Crawler\ListingSortField;
use App\Models\Procurement\Platform\Okpd2Node;
use App\Models\Procurement\Platform\Registry;
use App\Repositories\Procurement\Platform\Okpd2NodeReadRepository;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Illuminate\Support\Collection;

final readonly class EisCrawlerPlatformForm
{
    private const int OKPD2_OPTIONS_LIMIT = 50;

    public function __construct(private Okpd2NodeReadRepository $okpd2Nodes) {}

    /** @return list<Component> */
    public function components(Registry $registry): array
    {
        return [Fieldset::make('Фильтр площадки')->columnSpanFull()->schema($this->filterFields($registry))];
    }

    /** @return list<Component> */
    private function filterFields(Registry $registry): array
    {
        return [
            $this->okpd2CodeField(registry: $registry),
            Toggle::make('filter.stageApplications')->label('Этап «Подача заявок»'),
            Toggle::make('filter.stageCommission')->label('Этап «Работа комиссии»'),
            Toggle::make('filter.stageCompleted')->label('Этап «Закупка завершена»'),
            Toggle::make('filter.stageCancelled')->label('Этап «Закупка отменена»'),
            TextInput::make('filter.priceFrom')->label('НМЦК от')->numeric()->minValue(0),
            TextInput::make('filter.priceTo')->label('НМЦК до')->numeric()->minValue(1),
            self::sourceDateField('filter.publishedFrom', 'Дата размещения с'),
            self::sourceDateField('filter.publishedTo', 'Дата размещения по'),
            TextInput::make('filter.searchString')->label('Строка поиска'),
            Toggle::make('filter.morphology')->label('Морфология поиска'),
            Select::make('filter.sortField')->label('Сортировка выдачи')->options(
                collect(ListingSortField::cases())
                    ->mapWithKeys(static fn (ListingSortField $field): array => [$field->value => $field->label()])
                    ->all(),
            ),
            Toggle::make('filter.sortAscending')->label('По возрастанию'),
        ];
    }

    private static function sourceDateField(string $name, string $label): DatePicker
    {
        $timezone = app(EisPolicy::class)->sourceTimezone->getName();

        // Date-only state не должен терять день источника или получать текущее время при DTO cast.
        return SourceDatePicker::make($name)
            ->native(false)
            ->locale('ru')
            ->displayFormat('d.m.Y')
            ->placeholder('дд.мм.гггг')
            ->closeOnDateSelection()
            ->label($label)
            ->timezone($timezone)
            ->format(DATE_ATOM)
            ->dehydrateStateUsing(static fn (?string $state): ?string => $state === null ? null
                : CarbonImmutable::parse($state)->setTimezone($timezone)->startOfDay()->toAtomString());
    }

    private function okpd2CodeField(Registry $registry): Select|Placeholder
    {
        $platformId = $registry->platform_id;

        if (! $this->okpd2Nodes->hasNodes(platformId: $platformId)) {
            return Placeholder::make('filter_okpd2_empty')
                ->label('ОКПД2')
                ->content('Карта ОКПД2 этой площадки пуста — прогоните сид карты. Без карты профиль сохранить нельзя.');
        }

        return Select::make('filter.okpd2Codes')
            ->label('ОКПД2')
            ->multiple()
            ->required()
            ->searchable()
            ->optionsLimit(self::OKPD2_OPTIONS_LIMIT)
            ->options(fn (): array => $this->groupedOkpd2Options(
                platformId: $platformId,
                nodes: $this->okpd2Nodes->initialNodes(platformId: $platformId, limit: self::OKPD2_OPTIONS_LIMIT),
            ))
            ->getSearchResultsUsing(fn (string $search): array => $this->groupedOkpd2Options(
                platformId: $platformId,
                nodes: $this->okpd2Nodes->searchNodes(platformId: $platformId, search: $search, limit: self::OKPD2_OPTIONS_LIMIT),
            ))
            ->getOptionLabelsUsing(fn (array $values): array => $this->okpd2LabelsForValues(
                platformId: $platformId,
                values: self::stringList($values),
            ))
            ->dehydrateStateUsing(static fn (mixed $state): array => self::stringList($state));
    }

    /**
     * @param  Collection<int, Okpd2Node>  $nodes
     * @return array<string, array<string, string>>
     */
    private function groupedOkpd2Options(int $platformId, Collection $nodes): array
    {
        if ($nodes->isEmpty()) {
            return [];
        }

        $labelsByCode = $nodes->mapWithKeys(
            static fn (Okpd2Node $node): array => [self::nodeAttribute($node, 'code') => self::okpd2OptionLabel(node: $node)],
        );

        $missingParentCodes = [];
        foreach ($nodes as $node) {
            $parentCode = self::nodeAttribute($node, 'parent_code', '');
            if ($parentCode !== '' && ! $labelsByCode->has($parentCode)) {
                $missingParentCodes[] = $parentCode;
            }
        }

        if ($missingParentCodes !== []) {
            foreach ($this->okpd2Nodes->byCodes(platformId: $platformId, codes: $missingParentCodes) as $parent) {
                $labelsByCode->put(
                    self::nodeAttribute($parent, 'code'),
                    self::okpd2OptionLabel(node: $parent),
                );
            }
        }

        return $nodes
            ->groupBy(static fn (Okpd2Node $node): string => self::nodeAttribute($node, 'parent_code', ''))
            ->mapWithKeys(static function (Collection $group, string $parentCode) use ($labelsByCode): array {
                $groupLabel = $parentCode === '' ? 'Разделы' : ($labelsByCode->get($parentCode) ?? $parentCode);

                return [$groupLabel => $group->mapWithKeys(static fn (Okpd2Node $node): array => [
                    self::nodeAttribute($node, 'code') => self::okpd2OptionLabel(node: $node),
                ])->all()];
            })
            ->all();
    }

    /**
     * @param  list<string>  $values
     * @return array<string, string>
     */
    private function okpd2LabelsForValues(int $platformId, array $values): array
    {
        if ($values === []) {
            return [];
        }

        return $this->okpd2Nodes->byCodes(platformId: $platformId, codes: $values)
            ->mapWithKeys(static fn (Okpd2Node $node): array => [
                self::nodeAttribute($node, 'code') => self::okpd2OptionLabel(node: $node),
            ])
            ->all();
    }

    private static function okpd2OptionLabel(Okpd2Node $node): string
    {
        return sprintf('%s — %s', self::nodeAttribute($node, 'code'), self::nodeAttribute($node, 'name'));
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $strings = [];

        foreach ($value as $entry) {
            if (is_string($entry) || is_int($entry)) {
                $strings[] = (string) $entry;
            }
        }

        return $strings;
    }

    private static function nodeAttribute(Okpd2Node $node, string $attribute, ?string $default = null): string
    {
        $value = $node->getAttribute($attribute);

        if ($value === null && $default !== null) {
            return $default;
        }

        if (! is_string($value)) {
            throw new \LogicException("OKPD2 {$attribute} должен быть строкой.");
        }

        return $value;
    }
}
