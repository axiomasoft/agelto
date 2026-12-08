<?php

declare(strict_types=1);

namespace App\Services\Llm\Contracts;

/**
 * Поставщик переиспользуемых операторских поправок для подмешивания в системный промт.
 *
 * Контракт отделяет слой `Services\Llm` от доменных моделей `Procurement`.
 */
interface ReusableCorrectionProvider
{
    /**
     * Возвращает детерминированный список переиспользуемых поправок для типа документа.
     *
     * @return list<string>
     */
    public function hintsForDocumentType(string $documentType): array;
}
