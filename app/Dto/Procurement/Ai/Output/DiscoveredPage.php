<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Application\Schema\SchemaConstraints;
use ControLlm\Attributes\Description;
use Spatie\LaravelData\Data;

final class DiscoveredPage extends Data
{
    public function __construct(
        #[Description('0-based индекс страницы документа.')]
        #[SchemaConstraints(['minimum' => 0])]
        public int $page_index,
        #[Description('1-based порядковый номер сметы на странице.')]
        #[SchemaConstraints(['minimum' => 1, 'maximum' => 128])]
        public int $estimate_ordinal,
    ) {}
}
