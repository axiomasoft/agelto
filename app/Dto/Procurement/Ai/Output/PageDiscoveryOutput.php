<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use ControLlm\Application\Schema\SchemaConstraints;
use Spatie\LaravelData\Data;

final class PageDiscoveryOutput extends Data
{
    /**
     * @param  DiscoveredPage[]  $pages
     * @param  int[]  $ambiguous_pages
     */
    public function __construct(
        #[Description('страницы документа и их 1-based номера смет.')]
        #[SchemaConstraints(['minItems' => 1, 'maxItems' => 4096])]
        public array $pages,
        #[Description('0-based индексы страниц с неоднозначной принадлежностью смете.')]
        #[SchemaConstraints(['maxItems' => 4096])]
        public array $ambiguous_pages,
    ) {}
}
