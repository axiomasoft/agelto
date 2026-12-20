<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Baseline;

/**
 * Режим контрольного baseline-поиска поверх таблиц `agelto` (01.3, S04).
 */
enum BaselineSearchMode: string
{
    /** Только поля карточки закупки (`prc_procurements.title`). */
    case A = 'A';

    /** Карточка + активный скрининг (`prc_ai_analyses`, `schema_version = 2`). */
    case B1 = 'B1';

    /** Б1 + позиции действующих основных смет (`prc_estimate_items.name`). */
    case B2 = 'B2';
}
