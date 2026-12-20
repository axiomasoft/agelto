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
];
