<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

final class FixtureSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $manifestPath = config('ai.fixtures.manifest_path');
        if (! is_string($manifestPath) || $manifestPath === '' || ! is_file($manifestPath)) {
            $this->command?->warn('FixtureSeeder: manifest.json не найден — импорт эталонов пропущен.');

            return;
        }

        Artisan::call('estimate:fixtures:import');
    }
}
