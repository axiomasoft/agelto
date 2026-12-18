<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.names', keyType: 'string', incrementing: false, timestamps: false)]
final class Name extends Model
{
    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }
}
