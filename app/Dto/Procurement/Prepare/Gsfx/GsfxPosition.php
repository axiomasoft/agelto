<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Prepare\Gsfx;

use Spatie\LaravelData\Data;

/**
 * Позиция сметы из `Data.xml` (`<Chapter><Position>`).
 * - number: номер позиции (`Number`).
 * - code: шифр расценки (`Code`, напр. ФЕР/ТЕР/ФСБЦ).
 * - name: наименование работы (`Caption`).
 * - unit: единица измерения (`Units`).
 * - quantity: количество — `<Quantity Result="…">`, если есть, иначе атрибут `Quantity` самой
 *   позиции (формула как строка); decimal-строка как в XML, конверсия во float запрещена.
 * - index_code: собственный код индекса позиции (`Position@IndexCode`) — ссылка в каталог
 *   `GsfxDocument::$index_catalog->positions`; значение переносится КАК ЕСТЬ, разыменование в
 *   `@MT`/`@EM` — работа маппера. На эталоне непуст ровно у тех 64 из 110 позиций, что
 *   не несут дочернего `<Resources>`.
 * - work_type_id: ссылка позиции на вид работ (`Position@Vr2001`), значение КАК ЕСТЬ — резолвится
 *   в `GsfxWorkType::$id` 110 из 110 на эталоне (findings §7); резолв в дерево `EstimateWorkType` —
 *   работа маппера.
 * - price_base: базовая цена позиции (`PriceBase/@Value`, при отсутствии — `@MT`, затем `@PZ`).
 * - price_curr: текущая цена позиции (`PriceCurr/@Value`, при отсутствии — `@MT`).
 * - indices: коды индексов пересчёта, СОБРАННЫЕ из `index_code` дочерних ресурсов (уникальные,
 *   в порядке первого появления) — агрегация ресурсных `Mat|Mch@IndexCode`, отдельная величина от
 *   `index_code` самой позиции: `Data.xml` хранит код индекса на разных носителях в зависимости от
 *   того, есть ли у позиции собственные ресурсы (позиция без `<Resources>` несёт `IndexCode` сама,
 *   позиция с `<Resources>` — на каждом ресурсе отдельно).
 * - coefficients: коэффициенты ПОЗИЦИИ из `Position/Koefficients/K` — связь с позицией выражена
 *   ВЛОЖЕННОСТЬЮ, додумывать её не нужно. Документные
 *   `Document/Koefficients/K` — ОТДЕЛЬНЫЙ список без ссылки на конкретную позицию (`Options="InPos …"`
 *   — флаг применимости, не ID) — уходят в `GsfxDocument::$coefficients`, по позициям не раскладываются.
 * - resources: ресурсы позиции. Трудозатраты — это записи `resources` с
 *   `resource_type` `Tzr`/`Tzm` (затраты труда рабочих/машинистов, разведка §3), отдельного поля
 *   не заводим — дублировало бы те же данные вторым носителем.
 *
 * @property list<GsfxResource> $resources
 * @property list<GsfxCoefficient> $coefficients
 * @property list<string> $warnings
 */
final class GsfxPosition extends Data
{
    /**
     * @param  list<string>  $indices
     * @param  list<GsfxCoefficient>  $coefficients
     * @param  list<GsfxResource>  $resources
     * @param  array<string, ?string>|null  $price_base_parts
     * @param  array<string, ?string>|null  $price_curr_parts
     * @param  list<string>  $warnings
     * @param  array<string, ?string>|null  $total_parts
     */
    public function __construct(
        public string $name,
        public ?string $number = null,
        public ?string $code = null,
        public ?string $unit = null,
        public ?string $quantity = null,
        public ?string $index_code = null,
        public ?string $work_type_id = null,
        public ?string $price_base = null,
        public ?string $price_curr = null,
        public array $indices = [],
        public array $coefficients = [],
        public array $resources = [],
        public ?array $price_base_parts = null,
        public ?array $price_curr_parts = null,
        public array $warnings = [],
        public ?string $total_curr = null,
        public ?array $total_parts = null,
    ) {}
}
