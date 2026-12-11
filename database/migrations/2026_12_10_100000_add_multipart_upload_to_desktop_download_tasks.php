<?php

declare(strict_types=1);

use App\Models\Procurement\Document\DesktopDownloadTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new DesktopDownloadTask)->getTable(), static function (Blueprint $table): void {
            $table->jsonb('multipart_upload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((new DesktopDownloadTask)->getTable(), static function (Blueprint $table): void {
            $table->dropColumn('multipart_upload');
        });
    }
};
