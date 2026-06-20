<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * convoro-downloads — self-owned tables (created + dropped by this extension).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dl_categories')) {
            Schema::create('dl_categories', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->string('slug')->unique();
                $t->text('description')->nullable();
                $t->unsignedInteger('position')->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('dl_downloads')) {
            Schema::create('dl_downloads', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('category_id')->nullable()->index();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('title');
                $t->string('slug')->unique();
                $t->text('description')->nullable();
                $t->string('type')->default('file');      // file | link
                $t->string('repo')->nullable();            // owner/repo, when linked from GitHub
                $t->string('external_url', 1024)->nullable(); // resolved download URL (link type)
                $t->string('file_path')->nullable();       // stored path under storage/app (file type)
                $t->string('file_name')->nullable();       // original filename
                $t->unsignedBigInteger('file_size')->nullable();
                $t->string('version', 60)->nullable();
                $t->string('image')->nullable();           // optional cover image
                $t->unsignedInteger('download_count')->default(0);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dl_downloads');
        Schema::dropIfExists('dl_categories');
    }
};
