<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use Illuminate\Database\Eloquent\Builder;

/**
 * Серверная область чтения пакета закупки.
 *
 * Формируется вызывающим кодом (панель, сервис, инструмент агента) из уже
 * ограниченных AzGuard-запросов по каждому типу ресурса; пользователь не задаёт
 * себе область напрямую (01.1, D01, I9).
 */
final readonly class PackageReadScope
{
    /**
     * @param  Builder<Procurement>|null  $procurements
     * @param  Builder<Document>|null  $documents
     * @param  Builder<Analysis>|null  $analyses
     * @param  Builder<Estimate>|null  $estimates
     */
    public function __construct(
        public ?Builder $procurements,
        public ?Builder $documents,
        public ?Builder $analyses,
        public ?Builder $estimates,
        public ?int $tenantId = null,
    ) {}
}
