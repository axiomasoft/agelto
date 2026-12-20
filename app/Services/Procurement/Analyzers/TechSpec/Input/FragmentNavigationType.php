<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

/**
 * Подтверждённый тип навигации к фрагменту источника (S02, 02.1).
 *
 * Ссылка на страницу оригинала (`original_page`) допускается только при
 * доказанном соответствии `coverage_manifest` (`unit = 'page'` и подтверждённая
 * запись в `pages[]`). Во всех остальных случаях выдаётся `representation_block`.
 */
enum FragmentNavigationType: string
{
    case VerifiedOriginalPage = 'original_page';
    case RepresentationBlock = 'representation_block';
}
