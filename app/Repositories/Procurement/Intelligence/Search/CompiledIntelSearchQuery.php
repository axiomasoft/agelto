<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

/**
 * Скомпилированный SQL-запрос поиска по `intel_searchable_facts` для одной из веток `IntelCapabilities`.
 */
final readonly class CompiledIntelSearchQuery
{
    /**
     * @param  'bm25'|'fallback'  $engine
     * @param  list<mixed>  $bindings
     */
    public function __construct(
        public string $engine,
        public string $sql,
        public array $bindings,
    ) {}
}
