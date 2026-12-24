<?php

declare(strict_types=1);

return [
    'raw_disk' => 's3',
    'raw_fallback_disks' => [],
    'raw_html_disk' => 's3',
    'raw_html_gzip' => true,
    'raw_html_retention_enabled' => env('ACQUISITION_RAW_HTML_RETENTION_ENABLED', false) === true,
];
