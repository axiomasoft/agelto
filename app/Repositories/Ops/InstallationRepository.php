<?php

declare(strict_types=1);

namespace App\Repositories\Ops;

use App\Settings\OpsSupervisorSettings;
use Illuminate\Support\Facades\DB;

final class InstallationRepository
{
    public function canDeliver(): bool
    {
        return DB::scalar("SELECT to_regclass('prc_ops_deliveries') IS NOT NULL") === true;
    }

    public function canSupervise(): bool
    {
        return DB::scalar("SELECT to_regclass('prc_ops_checks') IS NOT NULL AND to_regclass('prc_settings') IS NOT NULL") === true
            && DB::table('prc_settings')->where('group', OpsSupervisorSettings::group())->where('name', 'mode')->exists();
    }
}
