<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.terms', keyType: 'string', incrementing: false, timestamps: false)]
final class Term extends Model
{
    protected function casts(): array
    {
        return ['first_seen_at' => 'immutable_datetime', 'last_seen_at' => 'immutable_datetime'];
    }
}
