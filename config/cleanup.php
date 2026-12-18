<?php

declare(strict_types=1);

use App\Services\Cleanup\Handlers;

$handler = static fn (string $class, string $label, int $hours, int $interval = 60, int $limit = 500, string $hint = ''): array => [
    'class' => $class,
    'label' => $label,
    'hint' => $hint,
    'enabled' => true,
    'retention_mode' => $hours === 0 ? 'immediate' : 'ttl',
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
        'process.outbox' => $handler(Handlers\PublishedOutbox::class, 'Опубликованные сообщения', 168, 1, 500),
        'analysis.states' => $handler(Handlers\RuntimeStates::class, 'Состояния анализа и работ', 72, hint: 'Только завершённые владельцы. Действует нижняя граница expires_at.'),
        'analysis.drift' => ['enabled' => false] + $handler(Handlers\DriftSignals::class, 'Сигналы дрейфа парсинга', 720, hint: 'Только после expires_at.'),
        'documents.blobs' => $handler(Handlers\DocumentBlobs::class, 'Оригиналы и бесхозные блобы', 24, 1, 100, 'Срок после обработки. Для бесхозных объектов минимум 1 час, для необработанных действует задержка из documents.php. Требуется BLOB_RETENTION_ENABLED.'),
        'documents.representations' => $handler(Handlers\Representations::class, 'Заменённые представления', 168, 60, 100, 'Триггер БД требует минимум сутки. Срок округляется вверх до целых суток. Требуется DOCUMENT_REPRESENTATION_GC_ENABLED.'),
        'documents.non_estimates' => $handler(Handlers\NonEstimateRepresentations::class, 'Несметные представления', 0, 1, 100, 'После удаления оригинала. Требуются оба флага документного GC.'),
        'documents.temporary' => $handler(Handlers\TemporaryFiles::class, 'Временные файлы и рабочие каталоги', 24, hint: 'Аварийный обход. Защитный интервал не менее часа.'),
        'process.transitions' => $handler(Handlers\Transitions::class, 'История переходов и проекций', 8760, hint: 'Действуют минимумы Process Core от 365 дней.'),
        'process.raw' => $handler(Handlers\RawArtifacts::class, 'Устаревшие raw-объекты', 720, 60, 100, 'Без исходных доказательств. Минимум 30 дней.'),
        'process.staged' => $handler(Handlers\StagedOutbound::class, 'Временные файлы исходящих запросов', 2, hint: 'Минимум 2 часа.'),
        'analysis.diagnostics' => $handler(Handlers\Diagnostics::class, 'Диагностические каталоги', 720, hint: 'Минимум сутки.'),
        'proxyma.retention' => $handler(Handlers\ProxymaRetention::class, 'История до авторизации Proxyma', 720, 60, 32, 'Максимум 64 операции. Предпросмотр недоступен.'),
        'llm.caches' => $handler(Handlers\LlmCaches::class, 'Истёкшие кеши и состояния вызовов', 0, 15, 1000, 'Срок и размер порции относятся к состояниям вызовов. Ассеты обслуживает ControLlm по expires_at. Предпросмотр недоступен.'),
    ],
];
