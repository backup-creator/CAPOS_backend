<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('download_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('version', 60)->unique();
            $table->text('release_notes')->nullable();
            $table->string('apk_path')->nullable();
            $table->unsignedBigInteger('apk_size_bytes')->nullable();
            $table->char('apk_sha256', 64)->nullable();
            $table->string('zip_path')->nullable();
            $table->unsignedBigInteger('zip_size_bytes')->nullable();
            $table->char('zip_sha256', 64)->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_published', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_releases');
    }
};
