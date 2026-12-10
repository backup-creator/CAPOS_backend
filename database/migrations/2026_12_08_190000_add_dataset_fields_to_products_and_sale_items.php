<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('wholesale_price', 12, 2)->nullable();
            $table->text('notes')->nullable();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('batch_number')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('batch_number');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['wholesale_price', 'notes']);
        });
    }
};
