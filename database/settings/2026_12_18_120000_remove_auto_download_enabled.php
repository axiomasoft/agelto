<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->deleteIfExists('pipeline_concurrency.auto_download_enabled');
    }

    public function down(): void
    {
        $this->migrator->add('pipeline_concurrency.auto_download_enabled', true);
    }
};
