<?php

declare(strict_types=1);

use App\Enums\Cleanup\CleanupHandlerKey;

return [
    'default_batch_size' => 5000,
    'max_batch_size' => 10000,
    'tables' => [
        'prc_admission_groups' => [
            'handler' => CleanupHandlerKey::OperationalAdmissionGroups->value,
            'strategy' => 'batch_delete',
            'ttl_hours' => 72,
            'interval_minutes' => 15,
            'batch_limit' => 5000,
            'timestamp_column' => 'released_at',
            'cascades' => ['prc_process_reservations'],
            'safety' => 'Только освобождённые группы (state = released, released_at IS NOT NULL). Каскадно очищает prc_process_reservations.',
        ],
        'prc_storage_reservations' => [
            'handler' => CleanupHandlerKey::OperationalStorageReservations->value,
            'strategy' => 'batch_delete',
            'ttl_hours' => 24,
            'interval_minutes' => 15,
            'batch_limit' => 5000,
            'timestamp_column' => 'created_at',
            'protected_statuses' => ['reserved', 'writing', 'staged', 'cleaning'],
            'safety' => 'Активные резервы (reserved, writing, staged, cleaning), резервы с живым prc_document_blobs и неподтверждённые tool-*.active=unconfirmed неприкосновенны (S14 I4).',
        ],
        'bh_tasks' => [
            'handler' => CleanupHandlerKey::OperationalBrowseHubTasks->value,
            'strategy' => 'batch_delete',
            'ttl_hours' => 336,
            'consumed_ttl_hours' => 336,
            'failed_ttl_hours' => 720,
            'interval_minutes' => 60,
            'batch_limit' => 5000,
            'timestamp_column' => 'updated_at',
            'terminal_statuses' => ['consumed', 'failed'],
            'safety' => 'Только consumed (>14д) и failed (>30д) без активной связи prc_browsehub_task_links (is_active = true).',
        ],
        'prc_detail_snapshots' => [
            'handler' => CleanupHandlerKey::OperationalDetailSnapshots->value,
            'strategy' => 'batch_delete',
            'ttl_hours' => 720,
            'interval_minutes' => 60,
            'batch_limit' => 5000,
            'timestamp_column' => 'created_at',
            'safety' => 'Хранит последний опубликованный снимок закупки и снимки (:request/:reference) незавершённых prc_operation_intents.',
        ],
    ],
    // Отдельная секция для FK-связанных таблиц Process Core (не меняет контракт ops:retention для 4 таблиц выше).
    'process_core_tables' => [
        'prc_process_work' => [
            'handler' => CleanupHandlerKey::OperationalProcessWork->value,
            'strategy' => 'batch_delete',
            'ttl_hours' => 720,
            'interval_minutes' => 60,
            'batch_limit' => 5000,
            'timestamp_column' => 'updated_at',
            'terminal_states' => ['succeeded', 'failed_item', 'cancelled', 'superseded'],
            'safety' => 'Удаляются только терминальные работы старше 30 дней при отсутствии всех 11 входящих FK (финансовые RESTRICT prc_analysis_llm_requests и prc_direct_batch_items сохраняются). Повторная проверка условий под блокировкой строки.',
        ],
        'prc_operation_intents' => [
            'handler' => CleanupHandlerKey::OperationalOperationIntents->value,
            'strategy' => 'batch_delete',
            'ttl_hours' => 168,
            'interval_minutes' => 60,
            'batch_limit' => 5000,
            'timestamp_column' => 'requested_at',
            'terminal_states' => ['terminal'],
            'safety' => 'Удаляются только terminal старше 7 дней с next_due_at IS NULL и без ссылок из prc_process_work и prc_status_refreshes. Повторная проверка условий под блокировкой строки защищает dueLag() и конкурентный StatusFinalizer.',
        ],
    ],
];
