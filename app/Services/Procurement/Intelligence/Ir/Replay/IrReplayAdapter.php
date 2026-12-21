<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Контракт расширяемого адаптера воспроизводимого replay из `document-ir/1` (IR0.2, S12 §1).
 *
 * Адаптер работает строго по уже распакованному `DocumentIrEnvelope`:
 * - не обращается к `prc_document_blobs` и не скачивает файлы с ЕИС;
 * - при `$dryRun === true` не выполняет ни одной записи в БД;
 * - повторный запуск на том же входе должен быть идемпотентным.
 */
interface IrReplayAdapter
{
    /**
     * Уникальный код области (например, `estimates`, `tech_spec`).
     */
    public function scope(): string;

    /**
     * Проверяет, подходит ли слепок для этого адаптера.
     */
    public function supports(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate): bool;

    /**
     * Воспроизводимо разбирает/проверяет `document-ir/1` без повторного скачивания.
     */
    public function replay(
        DocumentIrEnvelope $envelope,
        IrReplayCandidate $candidate,
        bool $dryRun,
    ): IrReplayOutcome;
}
