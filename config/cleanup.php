<?php

declare(strict_types=1);

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupRetentionMode;
use App\Services\Cleanup\Handlers;

$handler = static fn (string $class, string $label, int $hours, int $interval = 60, int $limit = 500, string $hint = ''): array => [
    'class' => $class,
    'label' => $label,
    'hint' => $hint,
    'enabled' => true,
    'retention_mode' => $hours === 0 ? CleanupRetentionMode::Immediate->value : CleanupRetentionMode::Ttl->value,
    'ttl_hours' => $hours,
    'interval_minutes' => $interval,
    'batch_limit' => $limit,
];

return [
    'budget_seconds' => 50,
    // Unix timestamp. Без свежих измерений ускорение запрещено (OutboxCatchUp).
    'outbox_catch_up_until' => (int) env('CLEANUP_OUTBOX_CATCH_UP_UNTIL', 0),
    'outbox_pressure_file' => storage_path('app/private/outbox-pressure.json'),
    'handlers' => [
        CleanupHandlerKey::ProcessOutbox->value => $handler(Handlers\PublishedOutbox::class, 'Опубликованные сообщения', 168, 1, 500, 'Ограниченная построчная очистка горячих партиций и режима immediate; дневные партиции старше 72 ч снимаются через partitions:maintain.'),
        CleanupHandlerKey::AnalysisStates->value => $handler(Handlers\RuntimeStates::class, 'Состояния анализа и работ', 72, hint: 'Только завершённые владельцы. Действует нижняя граница expires_at.'),
        CleanupHandlerKey::AnalysisDrift->value => ['enabled' => false] + $handler(Handlers\DriftSignals::class, 'Сигналы дрейфа парсинга', 720, hint: 'Только после expires_at.'),
        CleanupHandlerKey::DocumentsBlobs->value => $handler(Handlers\DocumentBlobs::class, 'Оригиналы и бесхозные блобы', 24, 1, 100, 'Срок после обработки. Для бесхозных объектов минимум 1 час, для необработанных действует задержка из documents.php. Требуется BLOB_RETENTION_ENABLED.'),
        CleanupHandlerKey::DocumentsRepresentations->value => $handler(Handlers\Representations::class, 'Заменённые представления', 168, 60, 100, 'Триггер БД требует минимум сутки. Срок округляется вверх до целых суток. Требуется DOCUMENT_REPRESENTATION_GC_ENABLED.'),
        CleanupHandlerKey::DocumentsNonEstimates->value => $handler(Handlers\NonEstimateRepresentations::class, 'Представления после удаления оригинала', 0, 1, 100, 'Для смет обязательны проверенная публикация и восстановление из IR. Требуются оба флага документного GC.'),
        CleanupHandlerKey::DocumentsTemporary->value => $handler(Handlers\TemporaryFiles::class, 'Временные файлы и рабочие каталоги', 24, hint: 'Аварийный обход. Защитный интервал не менее часа.'),
        CleanupHandlerKey::ProcessTransitions->value => $handler(Handlers\Transitions::class, 'История переходов и проекций', 2160, hint: 'Действуют минимумы Process Core от 90 дней в PostgreSQL; операторский аудит от 365 дней обеспечивается холодным архивом S3.'),
        CleanupHandlerKey::ProcessRaw->value => $handler(Handlers\RawArtifacts::class, 'Устаревшие raw-объекты', 720, 60, 100, 'Без исходных доказательств. Минимум 30 дней.'),
        CleanupHandlerKey::ProcessStaged->value => $handler(Handlers\StagedOutbound::class, 'Временные файлы исходящих запросов', 2, hint: 'Минимум 2 часа.'),
        CleanupHandlerKey::AnalysisDiagnostics->value => $handler(Handlers\Diagnostics::class, 'Диагностические каталоги', 720, hint: 'Минимум сутки.'),
        CleanupHandlerKey::ProxymaRetention->value => $handler(Handlers\ProxymaRetention::class, 'История до авторизации Proxyma', 720, 5, 64, 'Максимум 64 операции. Предпросмотр недоступен.'),
        CleanupHandlerKey::LlmCaches->value => $handler(Handlers\LlmCaches::class, 'Истёкшие кеши и состояния вызовов', 0, 15, 1000, 'Срок и размер порции относятся к состояниям вызовов. Ассеты обслуживает ControLlm по expires_at. Предпросмотр недоступен.'),
        CleanupHandlerKey::OperationalAdmissionGroups->value => $handler(Handlers\Operational\AdmissionGroupsRetention::class, 'Освобождённые группы допуска', 72, 15, 5000, 'Только освобождённые группы (released_at). Каскадно очищает prc_process_reservations.'),
        CleanupHandlerKey::OperationalStorageReservations->value => $handler(Handlers\Operational\StorageReservationsRetention::class, 'Завершённые резервы хранилища', 24, 15, 5000, 'Активные резервы (reserved, writing, staged, cleaning) и неподтверждённые tool-маркеры не удаляются.'),
        CleanupHandlerKey::OperationalBrowseHubTasks->value => $handler(Handlers\Operational\BrowseHubTasksRetention::class, 'Завершённые задачи BrowseHub', 336, 60, 5000, 'Consumed через 14 дней, failed через 30 дней; активные связи prc_browsehub_task_links защищены.'),
        CleanupHandlerKey::OperationalDetailSnapshots->value => $handler(Handlers\Operational\DetailSnapshotsRetention::class, 'Устаревшие снимки деталей закупок', 720, 60, 5000, 'Последний опубликованный снимок закупки и снимки активных intents (:request/:reference) защищены.'),
        CleanupHandlerKey::OperationalProcessWork->value => $handler(Handlers\Operational\ProcessWorkRetention::class, 'Терминальные работы Process Core', 720, 60, 5000, 'Только терминальные работы старше 30 дней без всех входящих ссылок (включая финансовые RESTRICT FK).'),
        CleanupHandlerKey::OperationalOperationIntents->value => $handler(Handlers\Operational\OperationIntentsRetention::class, 'Терминальные намерения Process Core', 168, 60, 5000, 'Только terminal старше 7 дней с next_due_at IS NULL без ссылок из prc_process_work и prc_status_refreshes.'),
    ],
];
