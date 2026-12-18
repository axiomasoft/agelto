<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.decisions', keyType: 'string', incrementing: false, timestamps: false)]
final class Decision extends Model
{
    protected function casts(): array
    {
        return ['old_state' => 'array', 'new_state' => 'array'];
    }
}
