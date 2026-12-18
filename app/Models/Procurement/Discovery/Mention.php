<?php

declare(strict_types=1);

namespace App\Models\Procurement\Discovery;

use App\Services\Procurement\Discovery\Taxonomy\Novelty;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'discovery.mentions', keyType: 'string', incrementing: false, timestamps: false)]
final class Mention extends Model
{
    protected function casts(): array
    {
        return ['evidence' => 'array', 'novelty' => Novelty::class];
    }
}
