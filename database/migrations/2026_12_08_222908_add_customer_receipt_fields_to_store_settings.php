<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->text('receipt_header_note')->nullable();
            $table->text('receipt_address')->nullable();
            $table->string('receipt_contact', 50)->nullable();
            $table->string('receipt_tin', 50)->nullable();
            $table->string('receipt_footer_note', 500)->default('Thank you for supporting local!');
            $table->string('receipt_paper_width', 5)->default('58mm');
        });
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn([
                'receipt_header_note',
                'receipt_address',
                'receipt_contact',
                'receipt_tin',
                'receipt_footer_note',
                'receipt_paper_width',
            ]);
        });
    }
};
