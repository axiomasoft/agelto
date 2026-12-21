<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;

/**
 * Параметры структурированного и полнотекстового поиска по витрине `intel_searchable_facts` (04.2, S04).
 */
final readonly class IntelSearchCriteria
{
    /**
     * @param  array<string, list<int|string>>  $facets  Карта `axis_key => list<term_id|slug|alias>` (например: `industry_category`, `equipment`, `material`, `work_type`, `document_kind`).
     * @param  list<int>  $termIds  Дополнительный фильтр по `effective_term_ids` (иерархия разворачивается автоматически).
     * @param  list<RoleCode>  $roles
     * @param  list<ActorCode>  $actors
     * @param  list<PolarityCode>  $polarities
     * @param  list<ValueKindCode>  $valueKinds
     * @param  list<SourceFamilyCode>  $sourceFamilies
     * @param  list<string>  $excludeTerms  Отрицательные фильтры по подстрокам (например `['IP54']`).
     */
    public function __construct(
        public ?string $query = null,
        public ?int $lotId = null,
        public array $facets = [],
        public array $termIds = [],
        public array $roles = [],
        public array $actors = [],
        public array $polarities = [],
        public array $valueKinds = [],
        public array $sourceFamilies = [],
        public ?string $parameterCode = null,
        public ?int $unitId = null,
        public ?string $unitRaw = null,
        public ?string $minValueSi = null,
        public ?string $maxValueSi = null,
        public ?int $regionId = null,
        public ?string $epochMonthFrom = null,
        public ?string $epochMonthTo = null,
        public array $excludeTerms = [],
        public bool $includeReviewSentences = false,
        public bool $resolveQueryAliases = true,
        public int $limit = 50,
    ) {}

    public function normalizedQuery(): string
    {
        if ($this->query === null) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', $this->query));
    }
}
