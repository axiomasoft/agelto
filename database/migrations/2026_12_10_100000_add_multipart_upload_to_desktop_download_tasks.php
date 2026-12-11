<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prc_desktop_download_tasks', static function (Blueprint $table): void {
            $table->jsonb('multipart_upload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prc_desktop_download_tasks', static function (Blueprint $table): void {
            $table->dropColumn('multipart_upload');
        });
    }
};
