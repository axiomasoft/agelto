<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('pipeline_concurrency.extraction_max_parallel_documents', 32);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('pipeline_concurrency.extraction_max_parallel_documents');
    }
};
