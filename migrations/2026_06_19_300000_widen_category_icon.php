<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * convoro-downloads — widen dl_categories.icon so it can hold an uploaded image
 * URL (a custom icon), not just a short emoji.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dl_categories') && Schema::hasColumn('dl_categories', 'icon')) {
            Schema::table('dl_categories', function (Blueprint $t) {
                $t->string('icon', 2048)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dl_categories') && Schema::hasColumn('dl_categories', 'icon')) {
            Schema::table('dl_categories', function (Blueprint $t) {
                $t->string('icon', 16)->nullable()->change();
            });
        }
    }
};
