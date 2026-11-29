<?php

declare(strict_types=1);

use App\Models\Organization\Organization;
use App\Models\Organization\OrganizationIdentifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained(table: (new Organization)->getTable())->cascadeOnDelete();
            $table->string('platform_code', 64);
            $table->string('type', 64);
            $table->string('value');
            $table->unique(['platform_code', 'type', 'value'], 'org_identifier_identity_unique');
            $table->unique(['organization_id', 'platform_code', 'type'], 'org_identifier_owner_type_unique');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new OrganizationIdentifier)->getTable();
    }
};
