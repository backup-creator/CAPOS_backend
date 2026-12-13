<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('tenants', 'owner_tenant_id')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->foreignId('owner_tenant_id')
                ->nullable()
                ->constrained('tenants')
                ->restrictOnDelete();
            $table->index(['owner_tenant_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('tenants', 'owner_tenant_id')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropIndex(['owner_tenant_id', 'id']);
            $table->dropConstrainedForeignId('owner_tenant_id');
        });
    }
};
