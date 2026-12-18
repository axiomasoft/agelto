<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.analyses', keyType: 'string', incrementing: false, timestamps: false)]
final class Analysis extends Model
{
    protected function casts(): array
    {
        return ['source_snapshot' => 'array', 'clean_result' => 'array', 'coverage' => 'array', 'accepted_at' => 'immutable_datetime', 'superseded_at' => 'immutable_datetime'];
    }
}
