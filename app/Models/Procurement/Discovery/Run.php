<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.runs', keyType: 'string', incrementing: false, timestamps: false)]
final class Run extends Model
{
    protected function casts(): array
    {
        return ['selection' => 'array', 'limits' => 'array', 'progress' => 'array', 'finished_at' => 'immutable_datetime'];
    }
}
