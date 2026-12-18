<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.purge_log', keyType: 'string', incrementing: false, timestamps: false)]
final class PurgeLog extends Model
{
    protected function casts(): array
    {
        return ['target_ids' => 'array'];
    }
}
