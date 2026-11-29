<?php

declare(strict_types=1);

use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Подготовленные представления живут в `prc_document_representations`;
 * отдельного `prepared_storage_path` у версии нет. Адрес исходной версии хранит
 * обязательный `disk` и 32-byte SHA-256 и не зависит от конфига в момент чтения.
 * `parent_version_id` индексирован, `document_id` сохраняет `NO ACTION`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->foreignId('document_id')
                ->index()
                ->constrained(table: (new Document)->getTable())
                ->onDelete('NO ACTION');

            // every source revision has complete canonical metadata.
            $table->bigInteger('revision_no');
            $table->uuid('blob_id');
            $table->text('etag')->nullable();
            $table->timestampTz('last_modified', precision: 6)->nullable();
            $table->timestampTz('first_seen_at', precision: 6);
            $table->text('normalized_entry_path')->nullable();
            $table->bigInteger('child_ordinal')->nullable();

            $table->binary('content_hash')->comment('sha256 содержимого файла');
            $table->unsignedBigInteger('size_bytes');
            $table->text('filename');
            $table->text('extension');
            $table->text('mime');

            // Только ссылка на object storage, immutable — сам файл здесь не хранится.
            $table->text('storage_path');
            $table->text('disk');

            $table->timestampTz('downloaded_at');

            // Дочерние версии из архивов (ZIP/RAR) ссылаются на родителя.
            $table->foreignId('parent_version_id')
                ->nullable()
                ->index()
                ->constrained(table: $this->table())
                ->noActionOnDelete();

            $table->text('archive_entry_path')->nullable();
            $table->bigInteger('analysis_generation')->default(1);
            $table->uuid('current_analysis_run_id')->nullable();
            $table->uuid('published_analysis_run_id')->nullable();

            $table->timestamps();

            $table->unique(['document_id', 'revision_no']);
            $table->unique(['id', 'document_id']);
            $table->unique(['parent_version_id', 'normalized_entry_path']);
            $table->index('content_hash');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT prc_document_versions_analysis_generation_check CHECK (analysis_generation >= 1)");
        DB::statement(
            'CREATE UNIQUE INDEX prc_document_versions_parent_archive_entry_path_unique '
            .'ON prc_document_versions (parent_version_id, archive_entry_path) '
            .'WHERE parent_version_id IS NOT NULL AND archive_entry_path IS NOT NULL',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new DocumentVersion)->getTable();
    }
};
