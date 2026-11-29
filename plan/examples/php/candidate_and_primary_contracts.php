<?php

declare(strict_types=1);

/**
 * Эталонные контракты PHP 8.6 для Фаз 1 и 3 (Agelto).
 * Справочный файл в plan/examples — не автозагружается приложением.
 */

namespace Plan\Examples\Agelto;

enum AnalysisRunRole: string
{
    case Default = 'default';
    case Candidate = 'candidate';
}

enum AnalysisInputMode: string
{
    case WindowedStructured = 'windowed_structured';
    case AttachedDocumentDialogue = 'attached_document_dialogue';
}

final readonly class CandidateLaunchCommand
{
    public function __construct(
        public string $commandId,
        public int $documentVersionId,
        public string $basisRunId,
        public AnalysisInputMode $inputMode,
        /** Локальный профиль из config/llm.php ИЛИ UUID записи llm_execution_targets. */
        public string $targetRef,
        public ?string $reasoningEffort = null,
        public ?int $actorId = null,
    ) {}
}

final readonly class SelectPrimaryCommand
{
    public function __construct(
        public string $commandId,
        public int $documentVersionId,
        public string $targetRunId,
        public int $expectedSelectionRevision,
        public ?int $actorId = null,
        public string $reason = 'manual_select_primary',
    ) {}
}

final readonly class SelectPrimaryResult
{
    public function __construct(
        public string $documentVersionId,
        public ?string $previousRunId,
        public string $activeRunId,
        public int $selectionRevision,
        public bool $alreadyApplied,
    ) {}
}

interface CandidateAnalysisLauncher
{
    /**
     * Идемпотентно создаёт параллельный candidate run (НЕ меняя current_analysis_run_id
     * и published_analysis_run_id) и ставит его extraction work в prc_process_work.
     */
    public function launch(CandidateLaunchCommand $command): string;
}

interface PrimaryEstimateSelector
{
    /**
     * Атомарно перещёлкивает prc_document_versions.published_analysis_run_id,
     * активирует проекцию prc_ai_analyses по commandId и пишет запись в prc_analysis_promotions.
     * Свободно допускает переходы A -> B -> C -> A без копирования смет.
     */
    public function selectPrimary(SelectPrimaryCommand $command): SelectPrimaryResult;
}

interface AgentHubCatalogSynchronizer
{
    /**
     * Выполняет GET /v1/catalog вне SQL-транзакции и атомарно обновляет llm_execution_targets.
     * При сетевой ошибке НЕ очищает существующий кэш.
     */
    public function sync(string $connectionId = 'default'): int;
}
