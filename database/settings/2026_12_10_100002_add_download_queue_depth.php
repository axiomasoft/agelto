<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('pipeline_concurrency.download_queue_depth', 0);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('pipeline_concurrency.download_queue_depth');
    }
};
