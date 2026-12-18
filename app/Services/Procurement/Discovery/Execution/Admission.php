<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use DomainException;
use Illuminate\Support\Facades\DB;

final class Admission
{
    // Local fixture transport only. Actor comes from trusted operator configuration, never a CLI argument.
    public function actor(): int
    {
        $actor = filter_var(getenv('DOCUMENT_DISCOVERY_ACTOR_ID'), FILTER_VALIDATE_INT);
        if (! app()->environment('local', 'testing') || getenv('DOCUMENT_DISCOVERY_ENABLED') !== '1' || ! $actor || $actor < 1) {
            throw new DomainException('discovery_disabled');
        }
        if (DB::table('prc_control_scopes')->whereIn('scope_key', [
            'system', 'documents', 'documents:stage:screening', 'documents:stage:extraction',
        ])->where('desired_mode', 'enabled')->count() !== 4) {
            throw new DomainException('discovery_paused');
        }

        return $actor;
    }
}
