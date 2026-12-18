<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\Support;

use App\Dto\Procurement\Process\Governance\OperatorCommandResult;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/**
 * Общая авторизация и уведомление об исходе operator-команд Process-ядра для Filament-таблиц.
 */
final class OperatorActionReporter
{
    public static function report(OperatorCommandResult $result, string $successTitle): void
    {
        $notification = Notification::make();
        if ($result->status->isSettled()) {
            $notification->title($successTitle)->success();
        } else {
            $notification->title('Команда не применена: '.$result->status->value)->warning();
        }
        $notification->send();
    }

    public static function canPerform(ProcessControlPermission $permission): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission($permission, panelId: 'admin');
    }

    public static function authorizeActor(ProcessControlPermission $permission): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->hasPermission($permission, panelId: 'admin'), 403);

        return $user;
    }
}
