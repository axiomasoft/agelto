<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Procurement\Proxyma\NetworkAuthority;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class NetworkAuthoritySeeder extends Seeder
{
    public function run(): void
    {
        DB::table((new NetworkAuthority)->getTable())->insertOrIgnore([
            'id' => 'network',
            'authority' => 'legacy',
            'generation' => 1,
        ]);
    }
}
