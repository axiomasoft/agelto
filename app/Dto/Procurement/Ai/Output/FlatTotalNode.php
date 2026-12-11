<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use App\Enums\Procurement\Estimate\TotalKind;
use ControLlm\Application\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

/** Flat forest, arbitrary semantic depth within the explicit node limit. */
final class FlatTotalNode extends Data
{
    public function __construct(
        #[Description('1-based порядковый номер сметы.')]
        #[SchemaConstraints(['minimum' => 1])]
        public int $estimate_ordinal,
        #[Description('уникальный ID узла итога в пределах сметы.')]
        #[SchemaConstraints(['minLength' => 1, 'maxLength' => 128])]
        public string $node_id,
        #[Description('ID родителя в той же смете; null для корня. Не вкладывать дочерние узлы.')]
        public ?string $parent_id,
        #[Description('координата/якорь строки итога в источнике.')]
        #[SchemaConstraints(['minLength' => 1, 'maxLength' => 256])]
        public string $source_anchor,
        #[Description('подпись строки итога как в документе.')]
        public string $label,
        #[Description('значение итога (decimal-строка) или null.')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $value,
        #[Description('канонический вид строки итога (или null).')]
        public ?TotalKind $kind = null,
        #[Description('ставка/процент начисления (decimal-строка) или null.')]
        #[SchemaConstraints(['pattern' => MoneyDecimal::PATTERN, 'maxLength' => 80])]
        public ?string $rate = null,
        #[Description('номер главы ССР/ОС (если применимо).')]
        #[SchemaConstraints(['minimum' => 1])]
        public ?int $chapter_number = null,
    ) {}
}
