<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\StorageDomainKey;
use App\Services\Platforms\Eis\Documents\EisDocumentHosts;
use App\Services\Platforms\Eis\EisDefinition;

$retentionPlatforms = env('BLOB_RETENTION_PLATFORMS');
$documentsDisk = env('DOCUMENTS_DISK', 's3');

return [
    'format_tools' => [
        'ocr_seconds' => 150,
        'text_layer_probe_seconds' => 30,
        'tesseract_version_seconds' => 10,
        'pdf_page_count_seconds' => 10,
        'persistence_seconds' => 30,
        'pdf_slice_seconds' => 60,
    ],
    // Canonical storage addresses; immutable rows retain their recorded disk.
    'disk' => $documentsDisk,
    'backpressure' => [
        // Enable only after shadow comparison. Keep disk protection on during depth rollback.
        'require_consumers' => true,
        'shadow' => env('DOCUMENTS_SHADOW_ADMISSION', false),
        'classified' => env('DOCUMENTS_CLASSIFIED_DEPTH', false),
        'guard_disk' => env('DOCUMENTS_GUARD_DISK', false),
        'operator_count' => filter_var(env('DOCUMENTS_OPERATOR_LIMIT', 0), FILTER_VALIDATE_INT),
        'operator_bytes' => filter_var(env('DOCUMENTS_OPERATOR_BYTES', 0), FILTER_VALIDATE_INT),
        'awaiting_count' => filter_var(env('DOCUMENTS_AWAITING_LIMIT', 0), FILTER_VALIDATE_INT),
        'awaiting_bytes' => filter_var(env('DOCUMENTS_AWAITING_BYTES', 0), FILTER_VALIDATE_INT),
        // Local mount points measured by the worker, including the backing volume of remote disks.
        'volumes' => [
            'local' => env('DOCUMENTS_LOCAL_VOLUME', storage_path('app/private')),
            's3' => env('DOCUMENTS_S3_VOLUME'),
        ],
        'min_free_bytes' => filter_var(env('DOCUMENTS_MIN_FREE_BYTES', 0), FILTER_VALIDATE_INT),
        'min_free_inodes' => filter_var(env('DOCUMENTS_MIN_FREE_INODES', 0), FILTER_VALIDATE_INT),
        'min_free_percent' => filter_var(env('DOCUMENTS_MIN_FREE_PERCENT', 0), FILTER_VALIDATE_INT),
        'resume_bytes' => filter_var(env('DOCUMENTS_RESUME_BYTES', 0), FILTER_VALIDATE_INT),
        'resume_inodes' => filter_var(env('DOCUMENTS_RESUME_INODES', 0), FILTER_VALIDATE_INT),
        'reservation_inodes' => filter_var(env('DOCUMENTS_RESERVATION_INODES', 0), FILTER_VALIDATE_INT),
        'initial_source_buffer' => filter_var(env('DOCUMENTS_INITIAL_SOURCE_BUFFER', 0), FILTER_VALIDATE_INT),
        'max_downloaded' => filter_var(env('DOCUMENTS_MAX_DOWNLOADED', 64), FILTER_VALIDATE_INT),
        'max_prepared' => filter_var(env('DOCUMENTS_MAX_PENDING_PREPARED', 256), FILTER_VALIDATE_INT),
        'download_bytes' => filter_var(env('DOCUMENTS_DOWNLOAD_STOP_BYTES', 0), FILTER_VALIDATE_INT),
        'prepare_bytes' => filter_var(env('DOCUMENTS_PREPARE_STOP_BYTES', 0), FILTER_VALIDATE_INT),
        'quarantine_bytes' => filter_var(env('DOCUMENTS_QUARANTINE_STOP_BYTES', 0), FILTER_VALIDATE_INT),
    ],
    'retention' => [
        'platform' => EisDefinition::CODE,
        // Null preserves the single-source installation. Empty or malformed input must never opt in.
        'platforms' => $retentionPlatforms === null ? null : (is_string($retentionPlatforms)
            ? array_map(trim(...), explode(',', $retentionPlatforms)) : []),
        'enabled' => env('BLOB_RETENTION_ENABLED', false),
        'policy' => env('BLOB_RETENTION_POLICY', 'combined'),
        'after_analysis_hours' => filter_var(env('BLOB_RETENTION_AFTER_ANALYSIS_HOURS', 24), FILTER_VALIDATE_INT),
        'representations_enabled' => env('DOCUMENT_REPRESENTATION_GC_ENABLED', false),
        'representation_days' => filter_var(env('DOCUMENT_REPRESENTATION_TTL_DAYS', 7), FILTER_VALIDATE_INT),
    ],
    'fallback_disks' => [],
    'allowed_hosts' => EisDocumentHosts::ALLOWED,
    'signature_bytes' => 8192,
    'inspection_max_bytes' => 268435456,
    'temporary_stale_seconds' => 86400,
    'temporary_directory' => env('PIPELINE_TEMP_DIR', storage_path('app/private/pipeline-tmp')),

    'storage' => [
        StorageDomainKey::Originals->value => ['capacity_bytes' => 274877906944, 'high_watermark_bytes' => 219902325555],
        StorageDomainKey::Temporary->value => ['capacity_bytes' => 17179869184, 'high_watermark_bytes' => 13743895347],
    ],
    'prepare' => [
        'max_ocr_pages' => 300,
        'kill_grace_seconds' => 30,
        'measure' => env('DOCUMENTS_MEASURE_PREPARE', false),
        'raster_batch_bytes' => filter_var(env('DOCUMENTS_RASTER_BATCH_BYTES', 0), FILTER_VALIDATE_INT),
        'chain_seconds' => 200,
        'setup_seconds' => 30,
        'batch_seconds' => 150,
        'persistence_seconds' => 20,
        'reserve_seconds' => 30,
        'tmp_bytes' => 1073741824,
        'artifact_bytes' => 8388608,
        'quality_threshold' => 0.10,
        'allow_degraded_representation' => false,
        'languages' => 'rus+eng',
        'tesseract_timeout_seconds' => 60,
        'paddle_bundle' => env('DOCUMENTS_PADDLE_BUNDLE_SHA256'),
        'tools_version' => 'qpdf version 12.2.0 16.7.0+dfsg1 tesseract 5.5.0 pdftotext version 25.03.0 pdfinfo version 25.03.0',
        'durable_domain' => StorageDomainKey::Originals->value,
        'temporary_domain' => StorageDomainKey::Temporary->value,
        'disk' => $documentsDisk,
        'temporary_disk' => 'local',
    ],
    'download' => [
        'max_bytes' => 268435456,
        'revalidation_seconds' => 2592000,
        'durable_domain' => StorageDomainKey::Originals->value,
        'temporary_domain' => StorageDomainKey::Temporary->value,
        'disk' => $documentsDisk,
        'temporary_disk' => 'local',
    ],
];
