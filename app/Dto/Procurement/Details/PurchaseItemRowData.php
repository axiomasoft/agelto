<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Details;

/**
 * Одна позиция объекта закупки из таблицы `purchase-items-block` вкладки `common-info`
 * или XML-формы извещения ЕИС (сырые коды классификаторов — резолв в `okpd2_ref_id`/`ktru_ref_id`
 * делает процессор через `ClassifierResolver`, не парсер).
 *
 * `$characteristics` содержит канонический JSON `ktru-characteristics/1` или `null`,
 * если структурированные характеристики КТРУ/ОКПД2 отсутствуют.
 */
final readonly class PurchaseItemRowData
{
    /** @param  array<string, list<string>>|null  $classifierFields  Original values grouped by source field in document order. */
    public function __construct(
        public int $positionNumber,
        public string $name,
        public ?string $characteristics,
        public string $classifierScheme,
        public ?string $classifierCodeOkpd2,
        public ?string $classifierCodeKtru,
        public ?string $unit,
        public ?string $quantity,
        public ?string $unitPrice,
        public ?string $totalCost,
        public ?int $lotNumber = null,
        public ?string $lotGuid = null,
        public ?array $classifierFields = null,
    ) {}
}
