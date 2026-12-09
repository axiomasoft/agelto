<?php

declare(strict_types=1);

namespace App\Models\Procurement\Document;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Задача на скачивание (документа или CSV листинга) через desktop-worker (MV3 / chrome.downloads).
 *
 * @property string $id
 * @property string $work_id
 * @property string $task_kind
 * @property int|null $document_id
 * @property string|null $platform_code
 * @property array<string, mixed>|null $context_payload
 * @property string $source_url
 * @property string|null $referer_url
 * @property string|null $expected_filename
 * @property string $route_profile_key
 * @property int $max_bytes
 * @property string|null $assigned_workstation_id
 * @property string|null $assigned_profile_name
 * @property string $status
 * @property string|null $transport_tier
 * @property int $attempts
 * @property Carbon|null $lease_until
 * @property Carbon|null $last_heartbeat_at
 * @property int|null $bytes_transferred
 * @property string|null $uploaded_blob_id
 * @property string|null $uploaded_filename
 * @property string|null $uploaded_mime
 * @property int|null $uploaded_size_bytes
 * @property mixed $uploaded_sha256
 * @property string|null $error_code
 * @property string|null $error_detail
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'work_id',
    'task_kind',
    'document_id',
    'platform_code',
    'context_payload',
    'source_url',
    'referer_url',
    'expected_filename',
    'route_profile_key',
    'max_bytes',
    'assigned_workstation_id',
    'assigned_profile_name',
    'status',
    'transport_tier',
    'attempts',
    'lease_until',
    'last_heartbeat_at',
    'bytes_transferred',
    'uploaded_blob_id',
    'uploaded_filename',
    'uploaded_mime',
    'uploaded_size_bytes',
    'uploaded_sha256',
    'error_code',
    'error_detail',
])]
#[Table(name: 'prc_desktop_download_tasks')]
final class DesktopDownloadTask extends Model
{
    use HasUuids;

    public const string KIND_DOCUMENT = 'document';

    public const string KIND_LISTING_CSV = 'listing_csv';

    public const string KIND_DETAIL_PART = 'detail_part';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'context_payload' => 'array',
            'max_bytes' => 'integer',
            'attempts' => 'integer',
            'lease_until' => 'immutable_datetime',
            'last_heartbeat_at' => 'immutable_datetime',
            'bytes_transferred' => 'integer',
            'uploaded_size_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
