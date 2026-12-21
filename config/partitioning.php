<?php

declare(strict_types=1);

use App\Services\Storage\OutboxPartitionPreDropHook;
use App\Services\Storage\ProjectionReceiptsPreDropHook;
use App\Services\Storage\TransitionsPartitionPreDropHook;

return [
    /*
    |--------------------------------------------------------------------------
    | Партиционированные таблицы (RANGE by time: daily или monthly)
    |--------------------------------------------------------------------------
    |
    | Единый список для pg_partman part_config (миграция), команды `partitions:maintain`
    | и проверки готовности `/ready` (`ApplicationReadiness`).
    |
    | Поддерживаются два формата записей:
    | 1) Legacy string (100% обратная совместимость):
    |    'prc_events' => 'occurred_at'
    |    Использует глобальные `interval`, `premake` и `retention`.
    | 2) Per-table array:
    |    'example_daily_table' => [
    |        'column' => 'created_at',
    |        'interval' => 'daily',          // 'daily' | '1 day' | 'monthly' | '1 month'
    |        'premake' => 4,                 // для daily рекомендуется >= 4
    |        'retention_days' => 3,          // или 'retention_months' / 'retention_hours' / 'retention' => [...]
    |        'keep_table' => false,          // false = DETACH CONCURRENTLY + DROP; true = только хранение
    |        'pre_drop_hook' => null,        // class-string<PartitionPreDropHook> | PartitionPreDropHook | null
    |    ]
    |
    */
    'tables' => [
        'prc_events' => 'occurred_at',
        'prc_revisions' => 'detected_at',
        'prc_process_outbox' => [
            'column' => 'created_at',
            'interval' => 'daily',
            'premake' => 4,
            'retention_hours' => 72,
            'keep_table' => false,
            'pre_drop_hook' => OutboxPartitionPreDropHook::class,
        ],
        'prc_process_transitions' => [
            'column' => 'occurred_at',
            'interval' => 'monthly',
            'premake' => 3,
            'retention_days' => 90,
            'keep_table' => false,
            'pre_drop_hook' => TransitionsPartitionPreDropHook::class,
        ],
        'prc_process_projection_receipts' => [
            'column' => 'event_occurred_at',
            'interval' => 'daily',
            'premake' => 4,
            'retention_days' => 7,
            'keep_table' => false,
            'pre_drop_hook' => ProjectionReceiptsPreDropHook::class,
        ],
    ],

    'interval' => '1 month',

    'premake' => 3,

    /*
    |--------------------------------------------------------------------------
    | Retention — безопасное снятие (DETACH CONCURRENTLY + DROP) старых партиций
    |--------------------------------------------------------------------------
    |
    | DROP-retention для базовых доменных таблиц выключен: текущие таблицы хранят
    | доменную историю. Список `eternal` ниже запрещает применять к ним снятие/удаление.
    |
    | Формат правила:
    | - `months` / `days` / `hours` — окно хранения партиции;
    | - `keep_table` — `false` = DETACH CONCURRENTLY + DROP по истечении окна;
    |   `true` = не отцеплять и не удалять;
    | - `pre_drop_hook` (опционально) — реализация `App\Services\Storage\PartitionPreDropHook`.
    |
    | Provider financial facts are permanent and their pinned receipts are not blanket expired.
    |
    */
    'retention' => [],

    /*
    |--------------------------------------------------------------------------
    | «Хранится вечно» — НЕ ТРОГАТЬ retention'ом
    |--------------------------------------------------------------------------
    |
    | Информационный список для теста/аудита (PartitionRetentionTest) и жёсткий guard
    | в PartitionMaintenanceService: эти таблицы НИКОГДА не отцепляются и не удаляются.
    | `prc_estimates` — принятые сметы; `prc_ai_dataset_examples` — gold-эталоны;
    | `prc_revisions` — история редакций закупок (исключена из `retention`).
    |
    */
    'eternal' => [
        'prc_estimates',
        'prc_ai_dataset_examples',
        'prc_events',
        'prc_revisions',
    ],

    /*
    |--------------------------------------------------------------------------
    | MinIO ILM — lifecycle-правила для request/response-блобов LLM
    |--------------------------------------------------------------------------
    |
    | Cleanup of the retired raw prefix only. Canonical llm/receipts/ objects remain
    | protected by their financial and business provenance.
    |
    */
    'minio_lifecycle' => [
        'llm_call_blobs' => [
            'prefix' => 'ai/llm-calls/',
            'expire_days' => (int) env('AI_STORAGE_LLM_BLOBS_EXPIRE_DAYS', 90),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Холодный архив партиций (S3, COPY CSV + zstd + manifest SHA-256)
    |--------------------------------------------------------------------------
    */
    'cold_archive' => [
        'transitions' => [
            'disk' => (string) env('TRANSITIONS_ARCHIVE_DISK', 's3'),
            'prefix' => (string) env('TRANSITIONS_ARCHIVE_PREFIX', 'archive/prc_process_transitions'),
            'min_audit_retention_days' => 365,
        ],
    ],
];
