<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\Ops\Incident;
use App\Models\User;

enum OperatorAction: string
{
    case Ack = 'ack';
    case Resolve = 'resolve';

    public function allowed(User $actor): bool
    {
        return $actor->hasPermission(ProcessControlPermission::ViewAny, panelId: 'admin')
            && match ($this) {
                self::Ack => $actor->hasPermission(ProcessControlPermission::AcknowledgeIncident, panelId: 'admin'),
                self::Resolve => $actor->isSuperAdmin(),
            };
    }

    public function applicable(Incident $incident): bool
    {
        return in_array($incident->state, [State::Open, State::Recovering], true)
            && ($this === self::Resolve || $incident->acknowledged_at === null);
    }
}
