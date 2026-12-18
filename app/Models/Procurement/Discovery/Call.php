<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.calls', keyType: 'string', incrementing: false, timestamps: false)]
final class Call extends Model
{
    protected function casts(): array
    {
        return ['usage' => 'array', 'masked_response' => 'array'];
    }
}
