<?php

declare(strict_types=1);

namespace App\Models\Ops;

use App\Services\Ops\Data\Channel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $environment
 * @property Channel $channel
 * @property string $address
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Table(name: 'prc_ops_recipients', timestamps: false)]
final class Recipient extends Model
{
    use HasUuids;

    protected $hidden = ['address'];

    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'address' => 'encrypted',
            'verified_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
