<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.jobs', keyType: 'string', incrementing: false, timestamps: false)]
final class Job extends Model
{
    protected function casts(): array
    {
        return ['scope' => 'array', 'checkpoint' => 'array', 'lease_until' => 'immutable_datetime', 'next_at' => 'immutable_datetime'];
    }
}
