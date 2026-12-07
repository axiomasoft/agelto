<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prc_archive_entry_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('root_version_id')->constrained('prc_document_versions')->cascadeOnDelete();
            $table->foreignId('parent_version_id')->constrained('prc_document_versions')->cascadeOnDelete();
            $table->boolean('is_directory')->default(false);
            $table->text('member_key');
            $table->bigInteger('reserved_bytes')->default(0);
            $table->timestampTz('created_at', precision: 6)->useCurrent();

            $table->unique(['parent_version_id', 'is_directory', 'member_key'], 'prc_archive_entry_res_parent_dir_member_unique');
            $table->index('root_version_id', 'prc_archive_entry_res_root_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prc_archive_entry_reservations');
    }
};
