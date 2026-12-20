<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

/**
 * Тип субъекта аналитического пакета (S02).
 * Каркас готов для подключения workspace_project и contract без смены контракта v1.
 */
enum SubjectKind: string
{
    case Procurement = 'procurement';
    case WorkspaceProject = 'workspace_project';
    case Contract = 'contract';
}
