<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Platforms\Eis\EisCrawlerProfileSeeder;
use Database\Seeders\Platforms\Eis\EisPlatformSeeder;
use Database\Seeders\Procurement\Okpd2NodeSeeder;
use Illuminate\Database\Seeder;

final class BaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PlatformSeeder::class,
            LlmCatalogSeeder::class,
            PromptSeeder::class,
            ParsingDictionarySeeder::class,
            EisPlatformSeeder::class,
            StatusMappingSeeder::class,
            Okpd2NodeSeeder::class,
            EisCrawlerProfileSeeder::class,
            FixtureSeeder::class,
        ]);
    }
}
